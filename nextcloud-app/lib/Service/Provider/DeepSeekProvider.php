<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Provider;

use OCA\AIquila\Service\AppSettings;
use OCA\AIquila\Service\CredentialService;
use OCA\AIquila\Service\DeepSeekModels;
use OCA\AIquila\Service\ThinkingPolicy;
use OCP\Http\Client\IClientService;
use OCP\ICache;
use OCP\ICacheFactory;
use Psr\Log\LoggerInterface;

/**
 * DeepSeek provider (https://api.deepseek.com/v1, OpenAI-compatible).
 *
 * All wire-format handling lives in AbstractOpenAiCompatibleProvider; this class
 * supplies identity, the base URL, the model registry and the model catalog.
 * DeepSeek specifics:
 *   - Image input where the model takes it (deepseek-flash), per the registry.
 *   - No native MCP connector path (supportsNativeMcp() === false, the default).
 *   - Its /models entries carry name, modalities, limits and effort levels,
 *     so it has its own catalog; the generic OpenAI-compatible listing stays
 *     ids only.
 *   - Thinking and effort, per https://api-docs.deepseek.com/guides/thinking_mode
 *     and the chat-completions reference: `thinking: {type: enabled|disabled}`
 *     switches the mode and takes precedence over `reasoning_effort`; with
 *     neither, the request thinks at the model's default level. The effort
 *     choices are the listing's `effort.supported_levels`, so a level DeepSeek
 *     adds or drops needs no code change.
 *   - A thinking request with tools must carry each earlier assistant turn's
 *     `reasoning_content`, even a turn without a tool call, or DeepSeek
 *     answers 400. The tool loop passes it back (passesBackReasoning()),
 *     and conversations store it with each answer and its tool trace. A
 *     history with an assistant turn that has none (another provider,
 *     thinking off at the time, an older message, the Assistant's
 *     chat-with-tools history) is sent with thinking off instead.
 *   - Sampling params go out only with thinking off: in thinking mode
 *     temperature is ignored and top_p is fixed or clamped per model.
 */
class DeepSeekProvider extends AbstractOpenAiCompatibleProvider implements ModelCatalogInterface, ThinkingProfileInterface {
    private const PROVIDER_ID = 'deepseek';
    private const API_BASE = 'https://api.deepseek.com/v1';

    /** Effort levels per model from the listing, shared by every credential. */
    private const EFFORT_CACHE_KEY = 'efforts';
    private const EFFORT_CACHE_TTL = 3600;

    /**
     * Effort levels per model for this PHP request: null until read, [] when
     * neither the cache nor the listing had them (so a dead endpoint is asked
     * once per request, not once per message).
     *
     * @var array<string, array{levels: list<string>, default: string|null}>|null
     */
    private ?array $efforts = null;

    public function __construct(
        IClientService $clientService,
        AppSettings $config,
        CredentialService $credentials,
        LoggerInterface $logger,
        private readonly ?ICacheFactory $cacheFactory = null,
    ) {
        parent::__construct($clientService, $config, $credentials, $logger);
    }

    public function getId(): string {
        return self::PROVIDER_ID;
    }

    public function getLabel(): string {
        return 'DeepSeek';
    }

    protected function apiBase(): string {
        return self::API_BASE;
    }

    public function getModel(?string $userId = null): string {
        if ($userId) {
            $userModel = $this->config->getUserValue($userId, self::APP_NAME, 'user_model_deepseek', '');
            if ($userModel !== '') {
                return DeepSeekModels::resolveModel($userModel);
            }
        }
        return DeepSeekModels::resolveModel($this->config->getAppValue(self::APP_NAME, 'model_deepseek', DeepSeekModels::DEFAULT_MODEL));
    }

    protected function supportsVisionInput(?string $userId = null): bool {
        return DeepSeekModels::supportsVision($this->getModel($userId));
    }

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
            return ModelCatalog::failed($this->getLabel(), 'No DeepSeek API key configured.');
        }
        try {
            $items = $this->fetchModelItems($userId);
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila DeepSeek: Could not list models', ['error' => $e->getMessage()]);
            return ModelCatalog::failed($this->getLabel(), $this->errorMessage($e));
        }
        $this->efforts = self::effortLevels($items);
        $this->effortCache()?->set(self::EFFORT_CACHE_KEY, $this->efforts, self::EFFORT_CACHE_TTL);
        return self::deepSeekCatalog($items, $this->getLabel());
    }

    public function assessUnlistedModel(string $model): ?ModelCompatibility {
        return null;
    }

    /**
     * Verdicts from DeepSeek's list-models entries
     * (https://api-docs.deepseek.com/api/list-models): `name` labels it,
     * `output_modalities` without `text` cannot chat, `input_modalities`
     * decides image input. Every field but `id` may be omitted, so an entry
     * with no metadata falls back to the registry, or is "not verified" when
     * the registry does not know it either. Tool calling has no flag; the
     * documented models all support it.
     *
     * The discontinued names are kept findable, so a conversation pinned to
     * one says what happened rather than "not in the list".
     *
     * @param list<array<array-key, mixed>> $items
     */
    public static function deepSeekCatalog(array $items, string $providerLabel): ModelCatalog {
        $models = [];
        foreach ($items as $item) {
            $id = is_string($item['id'] ?? null) ? $item['id'] : '';
            if ($id === '') {
                continue;
            }
            $label = is_string($item['name'] ?? null) ? $item['name'] : '';
            $inputs = is_array($item['input_modalities'] ?? null) ? $item['input_modalities'] : null;
            $outputs = is_array($item['output_modalities'] ?? null) ? $item['output_modalities'] : null;
            if ($outputs !== null && !in_array('text', $outputs, true)) {
                $models[] = ModelCompatibility::cannotChat($id, $label, '', DeepSeekModels::DEFAULT_MODEL);
            } elseif ($inputs !== null) {
                $models[] = ModelCompatibility::chat($id, $label, null, in_array('image', $inputs, true));
            } elseif (in_array($id, DeepSeekModels::getAllModels(), true)) {
                $models[] = ModelCompatibility::chat($id, $label, null, DeepSeekModels::supportsVision($id));
            } else {
                $models[] = ModelCompatibility::unverified($id, $label, 'DeepSeek listed it without its modalities, and AIquila does not know it.');
            }
        }
        $listed = array_map(static fn(ModelCompatibility $m) => $m->id, $models);
        $hidden = [];
        foreach ([DeepSeekModels::LEGACY_CHAT, DeepSeekModels::LEGACY_REASONER] as $legacy) {
            if (!in_array($legacy, $listed, true)) {
                $hidden[] = ModelCompatibility::retired($legacy, '', '2026-07-24', DeepSeekModels::resolveModel($legacy));
            }
        }
        return ModelCatalog::listed($models, 'deepseek-models', $providerLabel, '', $hidden);
    }

    public function getMaxTokens(?string $userId = null): int {
        $stored = (int)$this->config->getAppValue(self::APP_NAME, 'max_tokens_deepseek', (string)DeepSeekModels::DEFAULT_MAX_TOKENS);
        return min($stored, DeepSeekModels::getMaxTokenCeiling($this->getModel($userId)));
    }

    protected function defaultModel(): string {
        return DeepSeekModels::DEFAULT_MODEL;
    }

    protected function defaultMaxTokens(): int {
        return DeepSeekModels::DEFAULT_MAX_TOKENS;
    }

    /**
     * The `effort` object of each listed model
     * (https://api-docs.deepseek.com/api/list-models): `supported_levels` in
     * display order, without `none`, and `default_level` when the server
     * defines one. A model listed without it is left out, so the registry
     * fallback applies to it.
     *
     * @param list<array<array-key, mixed>> $items
     * @return array<string, array{levels: list<string>, default: string|null}>
     */
    public static function effortLevels(array $items): array {
        $map = [];
        foreach ($items as $item) {
            $id = is_string($item['id'] ?? null) ? $item['id'] : '';
            $effort = $item['effort'] ?? null;
            if ($id === '' || !is_array($effort) || !is_array($effort['supported_levels'] ?? null)) {
                continue;
            }
            $levels = array_values(array_unique(array_filter(
                $effort['supported_levels'],
                static fn($level) => is_string($level) && $level !== '' && $level !== 'none',
            )));
            $default = $effort['default_level'] ?? null;
            $map[$id] = [
                'levels' => $levels,
                'default' => is_string($default) && in_array($default, $levels, true) ? $default : null,
            ];
        }
        return $map;
    }

    // ── Thinking and effort ─────────────────────────────────────────────────

    public function passesBackReasoning(): bool {
        return true;
    }

    public function getCapabilities(): array {
        // `thinking` stays false: it stands for a thinking budget, which
        // DeepSeek does not take. The on/off switch comes with the profile.
        return ['effort' => true] + parent::getCapabilities();
    }

    /** @return list<string> */
    public function getAllowedEfforts(string $model): array {
        return $this->effortsFor($model, null)['levels'];
    }

    public function getThinkingProfile(string $model): array {
        $model = DeepSeekModels::resolveModel($model);
        $efforts = $this->effortsFor($model, null);
        return [
            'model' => $model,
            // A request without `thinking` or `reasoning_effort` thinks; every
            // model turns it off with `thinking: {type: disabled}`.
            'thinking' => self::THINKING_ADAPTIVE_BY_DEFAULT,
            'can_disable' => true,
            'off_max_effort' => null,
            'efforts' => $efforts['levels'],
            'default_effort' => $efforts['default'],
        ];
    }

    public function describeThinking(?string $userId, array $options = []): array {
        $model = $this->requestModel($userId, $options);
        $plan = $this->thinkingPlan($model, $userId, $options);
        return [
            'model' => $model,
            'mode' => $plan['mode'],
            'state' => $plan['thinking'] ? 'on' : ThinkingPolicy::STATE_OFF,
            'always_on' => false,
            // What the server runs at: the chosen level, else its default.
            'effort' => $plan['thinking'] ? ($plan['effort'] ?? $plan['default_effort']) : null,
            'budget' => null,
            'adjustments' => [],
        ];
    }

    /**
     * Adds the thinking switch and the effort level after the model picker.
     * The effort choices are every level the listing reports for any model;
     * the card warns when the selected model does not take the chosen one.
     */
    public function getSettingsSchema(): array {
        $fields = [];
        foreach (parent::getSettingsSchema() as $field) {
            $fields[] = $field;
            if ($field['id'] !== 'model') {
                continue;
            }
            $fields[] = ProviderSettingsSchema::select(
                'thinking',
                'thinking_deepseek',
                'Thinking',
                'Blank follows DeepSeek: its models think unless told not to. "off" answers without thinking, '
                    . 'which is faster and cheaper. Overridable per conversation with /thinking.',
                ['', ThinkingPolicy::MODE_ON, ThinkingPolicy::MODE_OFF],
                group: ProviderSettingsSchema::GROUP_BASIC,
                scope: ProviderSettingsSchema::SCOPE_BOTH,
                userKey: 'user_thinking_deepseek',
            );
            $fields[] = ProviderSettingsSchema::select(
                'effort',
                'effort_deepseek',
                'Effort',
                'How long DeepSeek thinks before it answers. The levels are the ones DeepSeek lists for its models; '
                    . 'blank uses the model\'s default. A level the selected model does not take falls back to the '
                    . 'next setting, then to that default. Ignored with thinking off. Overridable per conversation with /effort.',
                array_merge([''], $this->listedEfforts()),
                group: ProviderSettingsSchema::GROUP_BASIC,
                scope: ProviderSettingsSchema::SCOPE_BOTH,
                userKey: 'user_effort_deepseek',
            );
        }
        return $fields;
    }

    /**
     * Thinking and effort, and with thinking off the sampling params. Auto
     * sends no `thinking`, so DeepSeek's default applies; an explicit setting
     * is sent as `thinking.type`, which wins over `reasoning_effort`.
     *
     * With tools, a thinking request must carry every earlier assistant
     * turn's `reasoning_content`; when one has none to send, the request goes
     * out with thinking off rather than fail with 400.
     */
    protected function buildBody(array $messages, ?string $system, ?string $userId, array $options, bool $stream = false): array {
        $body = parent::buildBody($messages, $system, $userId, $options, $stream);
        $plan = $this->thinkingPlan(DeepSeekModels::resolveModel((string)$body['model']), $userId, $options);
        if ($plan['thinking'] && isset($body['tools']) && self::hasTurnWithoutReasoning($messages)) {
            $this->logger->debug('AIquila DeepSeek: thinking off for this request, an earlier assistant turn has no reasoning_content to send back');
            $plan = ['mode' => ThinkingPolicy::MODE_OFF, 'thinking' => false, 'effort' => null] + $plan;
        }
        if ($plan['mode'] !== ThinkingPolicy::MODE_AUTO) {
            $body['thinking'] = ['type' => $plan['thinking'] ? 'enabled' : 'disabled'];
        }
        if ($plan['thinking']) {
            if ($plan['effort'] !== null) {
                $body['reasoning_effort'] = $plan['effort'];
            }
            unset($body['temperature'], $body['top_p']);
        }
        return $body;
    }

    /**
     * Whether an assistant turn in the app-format $messages lacks the
     * `reasoning_content` DeepSeek wants back.
     *
     * @param array<array-key, mixed> $messages
     */
    public static function hasTurnWithoutReasoning(array $messages): bool {
        foreach ($messages as $message) {
            if (!is_array($message) || ($message['role'] ?? null) !== 'assistant') {
                continue;
            }
            $reasoning = $message['reasoning_content'] ?? null;
            if (!is_string($reasoning) || $reasoning === '') {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{mode: string, thinking: bool, effort: string|null, default_effort: string|null}
     */
    private function thinkingPlan(string $model, ?string $userId, array $options): array {
        $mode = $this->resolveThinkingMode($userId, $options);
        $efforts = $this->effortsFor($model, $userId);
        $thinking = $mode !== ThinkingPolicy::MODE_OFF;
        return [
            'mode' => $mode,
            'thinking' => $thinking,
            'effort' => $thinking ? $this->resolveEffort($efforts['levels'], $userId, $options) : null,
            'default_effort' => $efforts['default'],
        ];
    }

    /**
     * auto / on / off: conversation override (a bool from /thinking) → user
     * setting → admin setting → auto.
     */
    private function resolveThinkingMode(?string $userId, array $options): string {
        $override = $options['thinking'] ?? null;
        if (is_bool($override)) {
            return $override ? ThinkingPolicy::MODE_ON : ThinkingPolicy::MODE_OFF;
        }
        if (is_string($override) && in_array($override, ThinkingPolicy::MODES, true)) {
            return $override;
        }
        $sources = [];
        if ($userId !== null && $userId !== '') {
            $sources[] = $this->config->getUserValue($userId, self::APP_NAME, 'user_thinking_deepseek', '');
        }
        $sources[] = $this->config->getAppValue(self::APP_NAME, 'thinking_deepseek', '');
        foreach ($sources as $raw) {
            if ($raw !== '') {
                return ThinkingPolicy::normalizeMode($raw);
            }
        }
        return ThinkingPolicy::MODE_AUTO;
    }

    /**
     * Conversation override → user setting → admin setting. A level the
     * model does not list falls through to the next; null leaves the
     * server's default in charge.
     *
     * @param list<string> $levels
     */
    private function resolveEffort(array $levels, ?string $userId, array $options): ?string {
        $candidates = [$options['effort'] ?? null];
        if ($userId !== null && $userId !== '') {
            $candidates[] = $this->config->getUserValue($userId, self::APP_NAME, 'user_effort_deepseek', '');
        }
        $candidates[] = $this->config->getAppValue(self::APP_NAME, 'effort_deepseek', '');
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && in_array($candidate, $levels, true)) {
                return $candidate;
            }
        }
        return null;
    }

    private function requestModel(?string $userId, array $options): string {
        $model = is_string($options['model'] ?? null) && $options['model'] !== '' ? $options['model'] : $this->getModel($userId);
        return DeepSeekModels::resolveModel($model);
    }

    /**
     * The listing's levels for $model; for a documented model the listing
     * does not describe (or could not be fetched), the registry's. Unknown
     * models get none, so no `reasoning_effort` is sent for them.
     *
     * @return array{levels: list<string>, default: string|null}
     */
    private function effortsFor(string $model, ?string $userId): array {
        $model = DeepSeekModels::resolveModel($model);
        $listed = $this->effortMap($userId)[$model] ?? null;
        if ($listed !== null) {
            return $listed;
        }
        if (in_array($model, DeepSeekModels::getAllModels(), true)) {
            return ['levels' => DeepSeekModels::FALLBACK_EFFORTS, 'default' => DeepSeekModels::FALLBACK_DEFAULT_EFFORT];
        }
        return ['levels' => [], 'default' => null];
    }

    /**
     * Every level any model offers, in listing order, for the settings select.
     *
     * @return list<string>
     */
    private function listedEfforts(): array {
        $levels = [];
        foreach ($this->effortMap(null) as $entry) {
            $levels = array_merge($levels, $entry['levels']);
        }
        $levels = array_values(array_unique($levels));
        return $levels !== [] ? $levels : DeepSeekModels::FALLBACK_EFFORTS;
    }

    /**
     * @return array<string, array{levels: list<string>, default: string|null}>
     */
    private function effortMap(?string $userId): array {
        if ($this->efforts !== null) {
            return $this->efforts;
        }
        $cached = $this->effortCache()?->get(self::EFFORT_CACHE_KEY);
        if (is_array($cached)) {
            /** @var array<string, array{levels: list<string>, default: string|null}> $cached */
            return $this->efforts = $cached;
        }
        if ($this->isConfigured($userId)) {
            // Fills $this->efforts and the cache on success.
            $this->fetchModelCatalog($userId);
        }
        return $this->efforts ??= [];
    }

    private function effortCache(): ?ICache {
        return $this->cacheFactory?->createDistributed('aiquila-deepseek');
    }
}
