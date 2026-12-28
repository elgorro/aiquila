<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\SetupCheck;

use OCA\AIquila\Service\McpHealthService;
use OCA\AIquila\Service\McpServerState;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Psr\Log\LoggerInterface;

/**
 * Reports the state of the MCP servers that McpHealthJob keeps. Names the
 * servers that need attention, never their URL or the raw error: those are on
 * the settings page.
 */
class McpServerReachable implements ISetupCheck {
    public function __construct(
        private McpHealthService $health,
        private IL10N $l10n,
        private LoggerInterface $logger,
    ) {
    }

    public function getName(): string {
        return $this->l10n->t('AIquila MCP servers');
    }

    public function getCategory(): string {
        return 'network';
    }

    public function run(): SetupResult {
        try {
            $overview = $this->health->overview();
        } catch (\Throwable $e) {
            $this->logger->error('AIquila: the MCP servers could not be checked', ['exception' => $e]);
            return SetupResult::error($this->l10n->t('Could not check the MCP servers. The Nextcloud log has the error.'));
        }

        if ($overview['state'] === McpServerState::NOT_CONFIGURED) {
            return SetupResult::info(
                $this->l10n->t('No MCP server is set up or enabled, so the assistant works without tools. The tools need a separate MCP server, which the app does not include.'),
                McpServerState::DOCS_URL,
            );
        }
        if ($overview['state'] === McpServerState::OK) {
            return SetupResult::success($this->l10n->t('Every enabled MCP server answers and offers tools.'));
        }

        $problems = [];
        foreach ($overview['servers'] as ['name' => $name, 'state' => $state]) {
            if ($state !== McpServerState::OK) {
                $problems[] = $this->l10n->t('%1$s: %2$s', [$name, $this->explain($state)]);
            }
        }
        $description = implode(' ', $problems);

        return in_array($overview['state'], [McpServerState::NOT_RUNNING, McpServerState::UNREACHABLE], true)
            ? SetupResult::error($description, McpServerState::DOCS_URL)
            : SetupResult::warning($description, McpServerState::DOCS_URL);
    }

    private function explain(string $state): string {
        return match ($state) {
            McpServerState::AUTH_REQUIRED => $this->l10n->t('sign-in or a new token is needed.'),
            McpServerState::NOT_RUNNING => $this->l10n->t('the host answers, but the MCP server is not running.'),
            McpServerState::UNREACHABLE => $this->l10n->t('cannot be reached. The address may be wrong, or its container is stopped.'),
            default => $this->l10n->t('answers, but with an error or without tools.'),
        };
    }
}
