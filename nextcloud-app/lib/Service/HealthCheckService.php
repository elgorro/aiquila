<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCA\AIquila\ResponseDefinitions;
use OCA\AIquila\SetupCheck\HetznerModelServed;
use OCA\AIquila\SetupCheck\McpServerReachable;
use OCA\AIquila\SetupCheck\PhpExtensions;
use OCA\AIquila\SetupCheck\ProviderConfigured;
use OCA\AIquila\SetupCheck\ProviderReachable;
use OCA\AIquila\SetupCheck\StreamingNotBuffered;
use OCA\AIquila\SetupCheck\TextAssistantAvailable;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\SetupCheck\SetupResult;
use Psr\Log\LoggerInterface;

/**
 * The setup checks and the required steps of `occ aiquila:doctor` in a form
 * a monitor can read.
 *
 * A check's own description may name a host, a model, a provider or an
 * exception. None of that leaves here: only the severity is used, and the
 * message comes from the fixed texts in MESSAGES.
 *
 * Two checks wait on the network for longer than a Prometheus scrape may take,
 * so `/metrics` reads the result HealthCheckJob stored. The job only works
 * while something scrapes; an instance nobody monitors is not probed.
 *
 * @psalm-import-type AIquilaHealthCheck from ResponseDefinitions
 */
class HealthCheckService {
    /** A stored result older than this says nothing about now. */
    public const MAX_AGE = 1800;

    /** How long after the last scrape the job keeps running the checks. */
    public const SCRAPE_WINDOW = 3600;

    /** The time of a scrape is written at most this often. */
    private const SCRAPE_WRITE_INTERVAL = 900;

    private const KEY_RESULT = 'health_result';
    private const KEY_SCRAPED = 'health_scraped_at';

    private const MESSAGE_OK = 'OK';
    private const MESSAGE_FAILED = 'The check could not be run. The Nextcloud log has the error.';

    /** Fixed texts by check id and severity. Never put a runtime value in one. */
    private const MESSAGES = [
        'provider_configured' => [
            SetupResult::ERROR => 'The default provider is not configured.',
        ],
        'provider_reachable' => [
            SetupResult::INFO => 'Skipped: the default provider is not configured.',
            SetupResult::WARNING => 'The default provider answers, but does not offer the configured model or is rate limiting.',
            SetupResult::ERROR => 'The default provider cannot be reached or rejects the credentials.',
        ],
        'hetzner_model_served' => [
            SetupResult::WARNING => 'Hetzner Inference cannot be reached, rejects the token, or does not serve the configured model.',
        ],
        'php_extensions' => [
            SetupResult::ERROR => 'A PHP extension that AIquila requires is missing.',
        ],
        'streaming_not_buffered' => [
            SetupResult::INFO => 'Streaming could not be tested: the instance cannot reach itself.',
            SetupResult::WARNING => 'Streaming responses are buffered or compressed on the way to the client.',
        ],
        'text_assistant' => [
            SetupResult::INFO => 'The Assistant app is not enabled, so AIquila serves the AI actions in the Text editor.',
        ],
        'mcp_servers' => [
            SetupResult::INFO => 'No MCP server is set up or enabled, so the assistant works without tools.',
            SetupResult::WARNING => 'An MCP server needs a sign-in or a new token, or answers with an error or without tools.',
            SetupResult::ERROR => 'An MCP server is not running or cannot be reached.',
        ],
        'task_providers' => [
            SetupResult::ERROR => 'No AIquila provider is registered with Nextcloud task processing.',
        ],
        'task_types' => [
            SetupResult::ERROR => 'Nextcloud offers none of the task types AIquila provides.',
        ],
    ];

    public function __construct(
        private ProviderConfigured $providerConfigured,
        private ProviderReachable $providerReachable,
        private HetznerModelServed $hetznerModelServed,
        private PhpExtensions $phpExtensions,
        private StreamingNotBuffered $streamingNotBuffered,
        private TextAssistantAvailable $textAssistant,
        private McpServerReachable $mcpServers,
        private TaskTypeRegistration $taskTypes,
        private AppSettings $settings,
        private ITimeFactory $time,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Run every check now. Can take several seconds.
     *
     * @return list<AIquilaHealthCheck>
     */
    public function run(): array {
        return [
            $this->check('provider_configured', fn (): string => $this->providerConfigured->run()->getSeverity()),
            $this->check('provider_reachable', fn (): string => $this->providerReachable->run()->getSeverity()),
            $this->check('hetzner_model_served', fn (): string => $this->hetznerModelServed->run()->getSeverity()),
            $this->check('php_extensions', fn (): string => $this->phpExtensions->run()->getSeverity()),
            $this->check('streaming_not_buffered', fn (): string => $this->streamingNotBuffered->run()->getSeverity()),
            $this->check('text_assistant', fn (): string => $this->textAssistant->run()->getSeverity()),
            $this->check('mcp_servers', fn (): string => $this->mcpServers->run()->getSeverity()),
            $this->check('task_providers', fn (): string => $this->taskTypes->providers() === [] ? SetupResult::ERROR : SetupResult::SUCCESS),
            $this->check('task_types', fn (): string => $this->taskTypes->exposedTypes($this->taskTypes->providers()) === [] ? SetupResult::ERROR : SetupResult::SUCCESS),
        ];
    }

    /** True for a status that needs nobody's attention: `success` and `info`. */
    public static function isPassing(string $status): bool {
        return $status === SetupResult::SUCCESS || $status === SetupResult::INFO;
    }

    /** Run the checks and store the result for `/metrics`, if anything reads it. */
    public function refresh(): void {
        $scrapedAt = (int)$this->settings->getAppValue('aiquila', self::KEY_SCRAPED, '0');
        if ($scrapedAt < $this->time->getTime() - self::SCRAPE_WINDOW) {
            return;
        }

        $passing = [];
        foreach ($this->run() as $check) {
            $passing[$check['id']] = self::isPassing($check['status']);
        }
        $this->settings->setAppValue('aiquila', self::KEY_RESULT, json_encode([
            'checkedAt' => $this->time->getTime(),
            'passing' => $passing,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The stored result, by check id. Empty when there is none, or when it is
     * too old because background jobs stopped or nothing scraped for a while.
     *
     * @return array<string, bool>
     */
    public function forScrape(): array {
        $now = $this->time->getTime();
        if ((int)$this->settings->getAppValue('aiquila', self::KEY_SCRAPED, '0') < $now - self::SCRAPE_WRITE_INTERVAL) {
            $this->settings->setAppValue('aiquila', self::KEY_SCRAPED, (string)$now);
        }

        $stored = json_decode($this->settings->getAppValue('aiquila', self::KEY_RESULT), true);
        if (!is_array($stored) || !is_array($stored['passing'] ?? null)
            || (int)($stored['checkedAt'] ?? 0) < $now - self::MAX_AGE) {
            return [];
        }

        $passing = [];
        foreach ($stored['passing'] as $id => $ok) {
            // A check an update removed must not linger until the next run.
            if (is_string($id) && isset(self::MESSAGES[$id])) {
                $passing[$id] = $ok === true;
            }
        }
        return $passing;
    }

    /**
     * @param key-of<self::MESSAGES> $id
     * @param \Closure(): string $severity
     * @return AIquilaHealthCheck
     */
    private function check(string $id, \Closure $severity): array {
        try {
            $status = match ($severity()) {
                SetupResult::SUCCESS => 'success',
                SetupResult::INFO => 'info',
                SetupResult::WARNING => 'warning',
                default => 'error',
            };
        } catch (\Throwable $e) {
            $this->logger->error('AIquila: health check {check} could not be run', ['check' => $id, 'exception' => $e]);
            return ['id' => $id, 'status' => 'error', 'message' => self::MESSAGE_FAILED];
        }

        $messages = self::MESSAGES[$id];
        return ['id' => $id, 'status' => $status, 'message' => $messages[$status] ?? self::MESSAGE_OK];
    }
}
