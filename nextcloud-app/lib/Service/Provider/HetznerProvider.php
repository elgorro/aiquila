<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Provider;

use OCA\AIquila\Service\HetznerModels;

/**
 * Hetzner Inference provider (https://inference.hetzner.com/v1).
 *
 * Hetzner serves open-weight models over an OpenAI-compatible REST API from
 * its own datacenters in the EU, with zero data retention and no SLA
 * (https://docs.hetzner.com/ai/inference-api/). All wire-format handling comes
 * from AbstractOpenAiCompatibleProvider. Specifics:
 *   - Bearer Inference Token from Hetzner Console (project → Inference).
 *     Billing is usage-based, with a monthly consumption cap per token.
 *   - `GET /v1/models` lists ids only, so capabilities come from HetznerModels;
 *     the live listing decides what is offered.
 *   - Only GLM 5.3 Flash accepts images, so image input is decided per model.
 *   - Every chat model reasons by default and the reasoning counts against
 *     max_tokens, so `reasoning_effort` is always sent (see resolveEffort()).
 *   - Limits: 100 requests per minute per model and token, 32 MiB and
 *     300 seconds per request. An unknown or retired model answers 401, not
 *     404. See errorMessage() for the status mapping and sendWithRetry() for
 *     what is retried.
 *
 * The base URL is overridable through the app config key `hetzner_base_url`
 * in case Hetzner moves the service. It is admin-scope only and never
 * user-settable: the server makes outbound requests to whatever is
 * configured, so letting users set it would be an SSRF vector.
 */
class HetznerProvider extends AbstractOpenAiCompatibleProvider implements ModelCatalogInterface {
    private const PROVIDER_ID = 'hetzner';

    /** Default endpoint; overridable via the `hetzner_base_url` app config key. */
    public const DEFAULT_API_BASE = 'https://inference.hetzner.com/v1';

    /** Where an Inference Token is created. */
    public const TOKEN_HINT = 'Create one in Hetzner Console under your project → Inference.';

    /** Attempts per request, the first included, for retryable failures. */
    private const MAX_ATTEMPTS = 3;

    /**
     * Longest Retry-After honoured, in seconds. The request holds a PHP worker
     * while it waits, so a longer wait is reported rather than slept through.
     */
    private const MAX_RETRY_AFTER = 10;

    /**
     * Model and user of the request in flight, so errorMessage() can tell a
     * rejected token from an unknown model on 401. Cleared once used.
     */
    private ?string $lastRequestModel = null;
    private ?string $lastRequestUser = null;

    public function getId(): string {
        return self::PROVIDER_ID;
    }

    public function getLabel(): string {
        return 'Hetzner Inference (EU)';
    }

    protected function apiBase(): string {
        $configured = self::normalizeBaseUrl($this->config->getAppValue(self::APP_NAME, 'hetzner_base_url', ''));
        return $configured !== '' ? $configured : self::DEFAULT_API_BASE;
    }

    /**
     * Normalize an admin-entered endpoint: trim, drop the trailing slash and
     * require an http(s) URL with a host. Non-http(s) input yields '' so the
     * default endpoint is used. Unlike the local provider no `/v1` segment is
     * appended: an override names the full base URL, version segment included.
     */
    public static function normalizeBaseUrl(string $raw): string {
        $url = rtrim(trim($raw), '/');
        if ($url === '') {
            return '';
        }
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
        if (parse_url($url, PHP_URL_HOST) === null) {
            return '';
        }
        return $url;
    }

    /**
     * The configured model, or the default in place of an id the official
     * product no longer serves. RepairHetznerModels rewrites those once on
     * upgrade; this catches one set again afterwards (an old `occ` script, a
     * restored backup) before Hetzner answers it with a misleading 401.
     */
    public function getModel(?string $userId = null): string {
        $model = '';
        if ($userId) {
            $model = $this->config->getUserValue($userId, self::APP_NAME, 'user_model_hetzner', '');
        }
        if ($model === '') {
            $model = $this->config->getAppValue(self::APP_NAME, 'model_hetzner', HetznerModels::DEFAULT_MODEL);
        }
        if (HetznerModels::isRetired($model)) {
            $this->logger->info('AIquila Hetzner: stored model is no longer served, using the default', [
                'model' => $model,
                'default' => HetznerModels::DEFAULT_MODEL,
            ]);
            return HetznerModels::DEFAULT_MODEL;
        }
        return $model;
    }

    public function getMaxTokens(?string $userId = null): int {
        $stored = (int)$this->config->getAppValue(self::APP_NAME, 'max_tokens_hetzner', (string)HetznerModels::DEFAULT_MAX_TOKENS);
        return min($stored, HetznerModels::getMaxTokenCeiling($this->getModel($userId)));
    }

    protected function defaultModel(): string {
        return HetznerModels::DEFAULT_MODEL;
    }

    protected function defaultMaxTokens(): int {
        return HetznerModels::DEFAULT_MAX_TOKENS;
    }

    /**
     * Adds the reasoning effort and the endpoint override. The override is
     * admin-scope only: a user-settable endpoint would be an SSRF vector — see
     * the class docblock.
     */
    public function getSettingsSchema(): array {
        $fields = [];
        foreach (parent::getSettingsSchema() as $field) {
            if ($field['id'] === 'api_key') {
                $field['description'] = 'An Inference Token from Hetzner Console (project → Inference → Create Inference Token). '
                    . 'Hetzner shows it only once. Billing is usage-based, and each token has a monthly consumption cap (€10 unless you change it). '
                    . 'Stored encrypted in Nextcloud\'s credential manager; a personal token overrides the instance token.';
            }
            $fields[] = $field;
            if ($field['id'] === 'model') {
                $fields[] = ProviderSettingsSchema::select(
                    'effort',
                    'effort_hetzner',
                    'Default reasoning effort',
                    'Every Hetzner chat model reasons before it answers, and the reasoning counts against max tokens and is billed as output. '
                        . 'Blank uses "' . HetznerModels::DEFAULT_EFFORT . '". GLM 5.3 and GLM 5.3 Flash accept low, high and max; '
                        . 'Kolibri 1 accepts all values, and "none" turns its reasoning off. A value the model does not accept is replaced by "'
                        . HetznerModels::DEFAULT_EFFORT . '". Overridable per conversation with /effort.',
                    array_merge([''], HetznerModels::ALL_EFFORTS),
                    group: ProviderSettingsSchema::GROUP_BASIC,
                    scope: ProviderSettingsSchema::SCOPE_BOTH,
                    userKey: 'user_effort_hetzner',
                );
            }
        }
        $fields[] = ProviderSettingsSchema::baseUrl(
            'hetzner_base_url',
            'API endpoint',
            'Leave blank to use ' . self::DEFAULT_API_BASE . '. Override only if Hetzner moves the service.',
            self::DEFAULT_API_BASE,
        );
        return $fields;
    }

    public function getCapabilities(): array {
        return ['effort' => true] + parent::getCapabilities();
    }

    /** @return list<string> */
    public function getAllowedEfforts(string $model): array {
        return HetznerModels::getAllowedEfforts($model);
    }

    /**
     * Resolve `reasoning_effort`: conversation override → user setting →
     * admin setting → HetznerModels::DEFAULT_EFFORT. A value the model does
     * not accept falls through to the next level. Null (no parameter) only
     * for a model the registry does not know.
     */
    private function resolveEffort(string $model, mixed $override, ?string $userId): ?string {
        $candidates = [$override];
        if ($userId !== null && $userId !== '') {
            $candidates[] = $this->config->getUserValue($userId, self::APP_NAME, 'user_effort_hetzner', '');
        }
        $candidates[] = $this->config->getAppValue(self::APP_NAME, 'effort_hetzner', '');
        $candidates[] = HetznerModels::DEFAULT_EFFORT;

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '' && HetznerModels::isAllowedEffort($model, $candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /** Image input depends on the selected model; unknown ids are assumed capable. */
    protected function supportsVisionInput(?string $userId = null): bool {
        return HetznerModels::supportsVision($this->getModel($userId));
    }

    // ── Requests ────────────────────────────────────────────────────────────

    protected function buildBody(array $messages, ?string $system, ?string $userId, array $options, bool $stream = false): array {
        // A conversation pinned to a model the experiment served would 401.
        if (is_string($options['model'] ?? null) && HetznerModels::isRetired($options['model'])) {
            unset($options['model']);
        }
        $body = parent::buildBody($messages, $system, $userId, $options, $stream);
        $model = (string)$body['model'];
        $effort = $this->resolveEffort($model, $options['effort'] ?? null, $userId);
        if ($effort !== null) {
            $body['reasoning_effort'] = $effort;
        }
        $this->lastRequestModel = $model;
        $this->lastRequestUser = $userId;
        return $body;
    }

    protected function requestJson(array $body, ?string $userId): array {
        return $this->sendWithRetry(fn() => parent::requestJson($body, $userId));
    }

    protected function openStream(array $body, ?string $userId) {
        return $this->sendWithRetry(fn() => parent::openStream($body, $userId));
    }

    /**
     * Run $send, retrying what Hetzner documents as transient
     * (https://docs.hetzner.com/ai/inference-api/api-usage/production-best-practices/):
     * a rate-limit 429 after its Retry-After, and 500/502/503 with exponential
     * backoff and jitter, MAX_ATTEMPTS in all. Never retried: 400, 401, 404,
     * 413, the consumption-cap 429 (it fails until the cap is raised) and 504
     * (the request already ran 300 seconds).
     *
     * @template T
     * @param callable(): T $send
     * @return T
     */
    private function sendWithRetry(callable $send): mixed {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $send();
            } catch (\Throwable $e) {
                $delay = $attempt < self::MAX_ATTEMPTS ? $this->retryDelay($e, $attempt) : null;
                if ($delay === null) {
                    throw $e;
                }
                $this->logger->info('AIquila Hetzner: retrying after a transient error', [
                    'status' => self::httpStatus($e),
                    'attempt' => $attempt,
                    'delay' => $delay,
                ]);
                $this->pause($delay);
            }
        }
    }

    /** Seconds to wait before the next attempt, or null when $e is not retryable. */
    private function retryDelay(\Throwable $e, int $attempt): ?float {
        $status = self::httpStatus($e);
        if ($status === 429) {
            if (self::isConsumptionCap($e)) {
                return null;
            }
            $retryAfter = self::retryAfter($e);
            if ($retryAfter === null) {
                return (float)$attempt;
            }
            return $retryAfter <= self::MAX_RETRY_AFTER ? (float)$retryAfter : null;
        }
        if (in_array($status, [500, 502, 503], true)) {
            return 0.5 * (float)(2 ** ($attempt - 1)) + (float)mt_rand(0, 250) / 1000.0;
        }
        return null;
    }

    /** Wait between attempts. Overridden in tests. */
    protected function pause(float $seconds): void {
        usleep((int)round($seconds * 1_000_000.0));
    }

    protected function outputBudgetExhaustedMessage(): string {
        return 'Hetzner Inference used the whole max tokens budget on reasoning and returned no answer. '
            . 'Lower the reasoning effort, or raise max tokens in the AIquila settings.';
    }

    // ── Models ──────────────────────────────────────────────────────────────

    public function listModels(?string $userId = null): ?array {
        if (!$this->isConfigured($userId)) {
            return null;
        }
        $catalog = $this->fetchModelCatalog($userId);
        $ids = $catalog->isFailure() ? [] : $catalog->ids();
        return $ids !== [] ? $ids : null;
    }

    public function fetchModelCatalog(?string $userId = null): ModelCatalog {
        if (!$this->isConfigured($userId)) {
            return ModelCatalog::failed($this->getLabel(), $this->notConfiguredMessage());
        }
        try {
            $ids = $this->fetchModelIds($userId);
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila Hetzner: Could not list models', ['error' => $e->getMessage()]);
            return ModelCatalog::failed($this->getLabel(), $this->errorMessage($e));
        }
        return self::hetznerCatalog($ids, $this->getLabel());
    }

    public function assessUnlistedModel(string $model): ?ModelCompatibility {
        return null;
    }

    /**
     * `GET /models` answers with ids only (no modalities, task or context
     * length), so the only capability source is HetznerModels. A second id
     * the listing gives for a listed model (`z-ai/glm-5.3`) is kept out of
     * the picker but still resolves; the experiment's ids, when no longer
     * listed, explain why a saved one stopped working.
     *
     * @param list<string> $ids
     */
    public static function hetznerCatalog(array $ids, string $providerLabel): ModelCatalog {
        $models = [];
        $hidden = [];
        foreach ($ids as $id) {
            $canonical = HetznerModels::canonical($id);
            if ($canonical !== $id && in_array($canonical, $ids, true)) {
                $hidden[] = self::verdict($id);
                continue;
            }
            $models[] = self::verdict($id);
        }
        $default = HetznerModels::label(HetznerModels::DEFAULT_MODEL) . ' (' . HetznerModels::DEFAULT_MODEL . ')';
        foreach (HetznerModels::retiredModels() as $id) {
            if (!in_array($id, $ids, true)) {
                $hidden[] = ModelCompatibility::retired($id, '', '', $default);
            }
        }
        return ModelCatalog::listed(
            $models,
            'hetzner-models',
            $providerLabel,
            'Hetzner announces model shutdowns about two months ahead and then rejects the model, so it is probably no longer offered. Pick another model.',
            $hidden,
        );
    }

    private static function verdict(string $id): ModelCompatibility {
        $label = HetznerModels::label($id);
        if (HetznerModels::isEmbeddingModel($id)) {
            return ModelCompatibility::embedding($id, $label, HetznerModels::label(HetznerModels::DEFAULT_MODEL));
        }
        if (HetznerModels::isChatModel($id)) {
            return ModelCompatibility::chat($id, $label, true, HetznerModels::supportsVision($id));
        }
        return ModelCompatibility::unverified($id, '', 'Hetzner Inference reports model IDs only, and AIquila does not know this one, so it cannot check that it chats or calls tools.');
    }

    // ── Errors ──────────────────────────────────────────────────────────────

    protected function notConfiguredMessage(): string {
        return 'No Hetzner Inference token configured. ' . self::TOKEN_HINT;
    }

    /**
     * Map a failure by HTTP status, as Hetzner asks
     * (https://docs.hetzner.com/ai/inference-api/troubleshooting/error-codes/).
     * The body text is only consulted to split the two 429s, which share a
     * status but need opposite handling.
     */
    protected function errorMessage(\Throwable $e): string {
        $model = $this->lastRequestModel;
        $userId = $this->lastRequestUser;
        $this->lastRequestModel = null;
        $this->lastRequestUser = null;

        $status = self::httpStatus($e);
        switch (true) {
            case $status === 401 || $status === 403:
                return $this->unauthorizedMessage($model, $userId);
            case $status === 404 || $status === 410:
                return 'Hetzner Inference: endpoint not found. Check the API endpoint override in the AIquila settings, '
                    . 'and that the model is a chat model (BGE M3 only creates embeddings).';
            case $status === 413:
                return 'The request is too large for Hetzner Inference (over 32 MiB). Send fewer or smaller images or attachments.';
            case $status === 429 && self::isConsumptionCap($e):
                return 'This Hetzner Inference token used up its monthly spending quota (consumption cap). '
                    . 'Raise the cap for the token in Hetzner Console (project → Inference), or wait for next month.';
            case $status === 429:
                return 'Hetzner Inference rate limit reached (100 requests per minute per model and token). Please try again shortly.';
            case $status === 504:
                return 'Hetzner Inference timed out: it cancels a request after 300 seconds. Shorten the request or lower the reasoning effort.';
            case $status !== null && $status >= 500:
                return sprintf('Hetzner Inference is currently unavailable (HTTP %d). Check https://status.hetzner.com and try again later.', $status);
        }
        return 'Hetzner Inference error: ' . $e->getMessage();
    }

    /**
     * Hetzner answers both a bad token and an unknown model with 401. The
     * model listing tells them apart: if it works, the token is fine and the
     * model is the problem.
     */
    private function unauthorizedMessage(?string $model, ?string $userId): string {
        $tokenRejected = 'Hetzner Inference rejected the token. Check it in the AIquila settings. ' . self::TOKEN_HINT;
        if ($model === null || $model === '') {
            return $tokenRejected;
        }
        if (!HetznerModels::isRetired($model)) {
            try {
                $listed = array_map(HetznerModels::canonical(...), $this->fetchModelIds($userId));
            } catch (\Throwable) {
                return $tokenRejected;
            }
            if (in_array(HetznerModels::canonical($model), $listed, true)) {
                return $tokenRejected;
            }
        }
        return sprintf(
            '%s is not served by Hetzner Inference (unknown model, or no longer offered). Pick another model in the AIquila settings, for example %s.',
            $model,
            HetznerModels::DEFAULT_MODEL,
        );
    }

    /**
     * The HTTP status of a failed request: Guzzle's BadResponseException
     * carries it as its code, and every wording we see names it as well.
     */
    private static function httpStatus(\Throwable $e): ?int {
        $code = $e->getCode();
        if (is_int($code) && $code >= 400 && $code < 600) {
            return $code;
        }
        if (preg_match('/(?:resulted in a `|\bHTTP\s?)([45]\d\d)\b/', $e->getMessage(), $m) === 1) {
            return (int)$m[1];
        }
        return null;
    }

    /** The consumption-cap 429 ("token limit exceeded"), as opposed to the rate limit. */
    private static function isConsumptionCap(\Throwable $e): bool {
        $text = $e->getMessage() . ' ' . self::responseBody($e);
        return stripos($text, 'token limit exceeded') !== false;
    }

    /** The response body of a failed request, '' when there is none. */
    private static function responseBody(\Throwable $e): string {
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
        if (!$response instanceof \Psr\Http\Message\ResponseInterface) {
            return '';
        }
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        return substr((string)$body, 0, 1024);
    }

    /** Retry-After in seconds (RFC 9110 §10.2.3, delay-seconds form), null when absent. */
    private static function retryAfter(\Throwable $e): ?int {
        $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
        if (!$response instanceof \Psr\Http\Message\ResponseInterface) {
            return null;
        }
        $value = trim($response->getHeaderLine('Retry-After'));
        if (ctype_digit($value)) {
            return (int)$value;
        }
        $date = $value !== '' ? strtotime($value) : false;
        return $date !== false ? max(0, $date - time()) : null;
    }
}
