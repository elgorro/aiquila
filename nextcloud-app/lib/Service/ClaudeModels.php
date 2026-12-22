<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\AIquila\Service;

/**
 * Claude model registry.
 *
 * Single source of truth for all Claude model IDs, their output token
 * ceilings, and the extra API parameters each model requires.
 * Add new models here; no other file needs to know about model quirks.
 */
class ClaudeModels {

    // ── Model ID constants ─────────────────────────────────────────────────

    /** Fable 5.2 – most capable widely released model; successor to Fable 5.1 (thinking always on, 128K output, 1M context, fast mode) */
    public const FABLE_5_2  = 'claude-fable-5-2';

    /**
     * Mythos 5.2 – Fable 5.2's capabilities for organisations verified through
     * Anthropic's verification programs. Not in getAllModels(): most API keys
     * cannot use it, but an admin who types it in gets the right limits.
     */
    public const MYTHOS_5_2 = 'claude-mythos-5-2';

    /** Mythos 5.1 – Fable 5.1's verified-organisation counterpart; like MYTHOS_5_2 not in getAllModels(). */
    public const MYTHOS_5_1 = 'claude-mythos-5-1';

    /** Mythos 5 – Fable 5's verified-organisation counterpart; like MYTHOS_5_2 not in getAllModels(). */
    public const MYTHOS_5   = 'claude-mythos-5';

    /** Fable 5.1 – previous Fable; successor to Fable 5 (thinking always on, 128K output, 1M context) */
    public const FABLE_5_1  = 'claude-fable-5-1';

    /** Fable 5 – new tier above Opus (thinking always on, 128K output, 1M context, xhigh effort) */
    public const FABLE_5    = 'claude-fable-5';

    /**
     * Opus 5.6 – successor to Opus 5.5 (thinking always on, 128K output, 1M context). Needs 30-day data
     * retention, and fast mode only on Google Cloud.
     */
    public const OPUS_5_6   = 'claude-opus-5-6';

    /** Opus 5.5 – successor to Opus 5 (thinking always on, 128K output, 1M context; API default effort is medium) */
    public const OPUS_5_5   = 'claude-opus-5-5';

    /** Opus 5 – for complex agentic coding and enterprise work (adaptive thinking, 128K output, 1M context, xhigh effort) */
    public const OPUS_5     = 'claude-opus-5';

    /** Sonnet 5.6 – successor to Sonnet 5.5 (thinking always on, 128K output, 1M context) */
    public const SONNET_5_6 = 'claude-sonnet-5-6';

    /** Sonnet 5.5 – successor to Sonnet 5 (thinking always on, lowest setting between_tools; 128K output, 1M context) */
    public const SONNET_5_5 = 'claude-sonnet-5-5';

    /** Haiku 5.5 – fastest, most economical current model (adaptive thinking, 128K output, 1M context) */
    public const HAIKU_5_5  = 'claude-haiku-5-5';

    /** Sonnet 5 – previous Sonnet (adaptive thinking, 128K output, 1M context) */
    public const SONNET_5   = 'claude-sonnet-5';

    /** Opus 4.8 – previous most capable Opus-tier model (adaptive thinking, 128K output, 1M context, xhigh effort) */
    public const OPUS_4_8   = 'claude-opus-4-8';

    /** Opus 4.7 – previous-generation Opus (adaptive thinking, 128K output, 1M context, xhigh effort) */
    public const OPUS_4_7   = 'claude-opus-4-7';

    /** Opus 4.6 – frontier model (adaptive thinking, 128K output) */
    public const OPUS_4_6   = 'claude-opus-4-6';

    /** Sonnet 4.6 – adaptive thinking, 64K output */
    public const SONNET_4_6 = 'claude-sonnet-4-6';

    /**
     * Sonnet 4.5 – retired November 30 2026 on the platforms Anthropic operates; resolveModel() maps it to
     * SONNET_5_6. Kept for its limits: Amazon Bedrock still serves it, under its own model IDs.
     */
    public const SONNET_4_5 = 'claude-sonnet-4-5-20250929';

    /** Haiku 4.5 – fastest, most economical */
    public const HAIKU_4_5  = 'claude-haiku-4-5-20251001';

    /** Opus 4.5 – deprecated, retires 2027-01-22 (replacement OPUS_5_6 or OPUS_5_5); known but not offered. */
    public const OPUS_4_5   = 'claude-opus-4-5-20251101';

    /** Sonnet 4 — retired June 15 2026; resolveModel() transparently maps this to SONNET_4_6. */
    public const SONNET_4   = 'claude-sonnet-4-20250514';

    /** Opus 4 — retired June 15 2026; resolveModel() transparently maps this to OPUS_4_8. */
    public const OPUS_4     = 'claude-opus-4-20250514';

    // ── Deprecated-model migration map ────────────────────────────────────

    private const DEPRECATED_MAP = [
        self::SONNET_4      => self::SONNET_4_6,
        self::OPUS_4        => self::OPUS_4_8,
        self::SONNET_4_5    => self::SONNET_5_6,
        'claude-sonnet-4-5' => self::SONNET_5_6,
    ];

    /**
     * Return the active replacement for a deprecated model ID, or the model
     * itself if it is already active. Call this whenever a model ID is read
     * from stored user/admin config before it is used in an API request.
     */
    public static function resolveModel(string $model): string {
        return self::DEPRECATED_MAP[$model] ?? $model;
    }

    // ── Cloud-platform model IDs ───────────────────────────────────────────

    /** @var array<string, string> */
    private static array $canonicalCache = [];

    /**
     * Map a cloud platform's spelling of a model ID back to the first-party ID
     * the capability tables below are keyed on. Identity for first-party IDs.
     *
     *   anthropic.claude-opus-5-5                         (Bedrock)
     *   global.anthropic.claude-sonnet-5                  (Bedrock inference profile)
     *   anthropic.claude-haiku-4-5-20251001-v1:0          (Bedrock InvokeModel)
     *   arn:aws:bedrock:…:inference-profile/eu.anthropic.claude-sonnet-5
     *   claude-haiku-4-5@20251001                         (Vertex snapshot)
     *   claude-haiku-4-5                                  (undated alias of a dated table key)
     *
     * Every lookup in this class goes through it, so a cloud provider gets the
     * right token ceiling, thinking policy and effort table without each call
     * site knowing which platform it is on. Unknown IDs come back normalised
     * but otherwise unchanged, and then hit the conservative defaults.
     */
    public static function canonicalId(string $model): string {
        if (isset(self::$canonicalCache[$model])) {
            return self::$canonicalCache[$model];
        }

        $id = $model;
        if (str_starts_with($id, 'arn:')) {
            $slash = strrpos($id, '/');
            $id = $slash === false ? $id : substr($id, $slash + 1);
        }
        $id = (string)preg_replace('/^(?:[a-z]{2,6}(?:-[a-z]+)?\.)?anthropic\./', '', $id);
        $id = (string)preg_replace('/-v\d+(?::\d+)?$/', '', $id);
        $id = (string)preg_replace('/@(\d{8})$/', '-$1', $id);

        if (!in_array($id, self::knownModels(), true)) {
            foreach (self::knownModels() as $known) {
                if (preg_match('/^' . preg_quote($id, '/') . '-\d{8}$/', $known) === 1) {
                    $id = $known;
                    break;
                }
            }
        }

        return self::$canonicalCache[$model] = $id;
    }

    // ── Application defaults ───────────────────────────────────────────────

    public const DEFAULT_MODEL      = self::SONNET_5;
    public const DEFAULT_MAX_TOKENS = 16384;

    // ── Per-model output token ceilings ────────────────────────────────────

    private const MAX_TOKENS_CEILING = [
        self::FABLE_5_2  => 128000,
        self::MYTHOS_5_2 => 128000,
        self::MYTHOS_5_1 => 128000,
        self::MYTHOS_5   => 128000,
        self::FABLE_5_1  => 128000,
        self::FABLE_5    => 128000,
        self::OPUS_5_6   => 128000,
        self::OPUS_5_5   => 128000,
        self::OPUS_5     => 128000,
        self::SONNET_5_6 => 128000,
        self::SONNET_5_5 => 128000,
        self::HAIKU_5_5  => 128000,
        self::SONNET_5   => 128000,
        self::OPUS_4_8   => 128000,
        self::OPUS_4_7   => 128000,
        self::OPUS_4_6   => 128000,
        self::SONNET_4_6 => 64000,
    ];

    // ── Per-model context windows (input side) ─────────────────────────────

    /** Default context window for models not listed in CONTEXT_WINDOW. */
    public const DEFAULT_CONTEXT_WINDOW = 200000;

    private const CONTEXT_WINDOW = [
        self::FABLE_5_2  => 1000000,
        self::MYTHOS_5_2 => 1000000,
        self::MYTHOS_5_1 => 1000000,
        self::MYTHOS_5   => 1000000,
        self::FABLE_5_1  => 1000000,
        self::FABLE_5    => 1000000,
        self::OPUS_5_6   => 1000000,
        self::OPUS_5_5   => 1000000,
        self::OPUS_5     => 1000000,
        self::SONNET_5_6 => 1000000,
        self::SONNET_5_5 => 1000000,
        self::HAIKU_5_5  => 1000000,
        self::SONNET_5   => 1000000,
        self::OPUS_4_8   => 1000000,
        self::OPUS_4_7   => 1000000,
        self::OPUS_4_6   => 1000000,
        self::SONNET_4_6 => 1000000,
    ];

    // ── Capability flags ───────────────────────────────────────────────────

    private const SUPPORTS_THINKING = [
        self::FABLE_5_2  => true,
        self::MYTHOS_5_2 => true,
        self::MYTHOS_5_1 => true,
        self::MYTHOS_5   => true,
        self::FABLE_5_1  => true,
        self::FABLE_5    => true,
        self::OPUS_5_6   => true,
        self::OPUS_5_5   => true,
        self::OPUS_5     => true,
        self::SONNET_5_6 => true,
        self::SONNET_5_5 => true,
        self::HAIKU_5_5  => true,
        self::SONNET_5   => true,
        self::OPUS_4_8   => true,
        self::OPUS_4_7   => true,
        self::OPUS_4_6   => true,
        self::SONNET_4_6 => true,
    ];

    private const SUPPORTS_EFFORT = [
        self::FABLE_5_2  => true,
        self::MYTHOS_5_2 => true,
        self::MYTHOS_5_1 => true,
        self::MYTHOS_5   => true,
        self::FABLE_5_1  => true,
        self::FABLE_5    => true,
        self::OPUS_5_6   => true,
        self::OPUS_5_5   => true,
        self::OPUS_5     => true,
        self::SONNET_5_6 => true,
        self::SONNET_5_5 => true,
        self::HAIKU_5_5  => true,
        self::SONNET_5   => true,
        self::OPUS_4_8   => true,
        self::OPUS_4_7   => true,
        self::OPUS_4_6   => true,
        self::SONNET_4_6 => true,
    ];

    // ── Public API ─────────────────────────────────────────────────────────

    /**
     * Maximum output token ceiling for a model.
     * Use to clamp the user-configured max_tokens value.
     */
    public static function getMaxTokenCeiling(string $model): int {
        return self::MAX_TOKENS_CEILING[self::canonicalId($model)] ?? self::DEFAULT_MAX_TOKENS;
    }

    /**
     * Context window (max input tokens) for a model. The window is enforced
     * API-side; this value is informational (UI, capability reporting).
     */
    public static function getContextWindow(string $model): int {
        return self::CONTEXT_WINDOW[self::canonicalId($model)] ?? self::DEFAULT_CONTEXT_WINDOW;
    }

    public static function supportsThinking(string $model): bool {
        return self::SUPPORTS_THINKING[self::canonicalId($model)] ?? false;
    }

    public static function supportsEffort(string $model): bool {
        return self::SUPPORTS_EFFORT[self::canonicalId($model)] ?? false;
    }

    /**
     * Ordered model list for the admin UI datalist (most capable first): the
     * fallback when the Models API listing is unavailable. Deprecated models
     * (OPUS_4_5) are omitted, since the API closes them to new adopters, as
     * are the retired SONNET_4_5 / SONNET_4 / OPUS_4 and the Mythos models, which need a
     * verified organisation.
     *
     * @return list<string>
     */
    public static function getAllModels(): array {
        return [
            self::FABLE_5_2,
            self::FABLE_5_1,
            self::FABLE_5,
            self::OPUS_5_6,
            self::OPUS_5_5,
            self::OPUS_5,
            self::SONNET_5_6,
            self::SONNET_5_5,
            self::SONNET_5,
            self::HAIKU_5_5,
            self::OPUS_4_8,
            self::OPUS_4_7,
            self::OPUS_4_6,
            self::SONNET_4_6,
            self::HAIKU_4_5,
        ];
    }

    /**
     * Whether the capability tables know a model, in any platform's spelling.
     * Wider than getAllModels(): it includes the verification-gated Mythos
     * models and those a platform still serves after Anthropic deprecated
     * them, which are known but not offered.
     */
    public static function isKnown(string $model): bool {
        return in_array(self::canonicalId($model), self::knownModels(), true);
    }

    /** @return list<string> */
    private static function knownModels(): array {
        return [
            ...self::getAllModels(),
            self::MYTHOS_5_2,
            self::MYTHOS_5_1,
            self::MYTHOS_5,
            self::OPUS_4_5,
            self::SONNET_4_5,
        ];
    }

    // ── Per-model effort level (app-level policy) ────────────────────────

    public const EFFORT_LEVEL = [
        self::FABLE_5_2  => 'xhigh',
        self::MYTHOS_5_2 => 'xhigh',
        self::MYTHOS_5_1 => 'xhigh',
        self::MYTHOS_5   => 'xhigh',
        self::FABLE_5_1  => 'xhigh',
        self::FABLE_5    => 'xhigh',
        self::OPUS_5_6   => 'medium',
        self::OPUS_5_5   => 'xhigh',
        self::OPUS_5     => 'xhigh',
        self::SONNET_5_6 => 'medium',
        self::SONNET_5_5 => 'medium',
        self::HAIKU_5_5  => 'medium',
        self::SONNET_5   => 'medium',
        self::OPUS_4_8   => 'xhigh',
        self::OPUS_4_7   => 'xhigh',
        self::OPUS_4_6   => 'high',
        self::SONNET_4_6 => 'medium',
    ];

    /**
     * Default effort level for a model (app-level policy, not SDK data).
     */
    public static function getEffortLevel(string $model): string {
        return self::EFFORT_LEVEL[self::canonicalId($model)] ?? 'medium';
    }

    // ── Allowed effort values per model (API-enforced) ───────────────────

    /** Every effort value any model accepts; used for settings validation. */
    public const ALL_EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max'];

    /** `xhigh` requires the Fable 5, Opus 5 and Sonnet 5 families or Opus 4.7+; older models reject it with a 400. */
    private const ALLOWED_EFFORTS = [
        self::FABLE_5_2  => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::MYTHOS_5_2 => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::MYTHOS_5_1 => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::MYTHOS_5   => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::FABLE_5_1  => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::FABLE_5    => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::OPUS_5_6   => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::OPUS_5_5   => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::OPUS_5     => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::SONNET_5_6 => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::SONNET_5_5 => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::HAIKU_5_5  => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::SONNET_5   => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::OPUS_4_8   => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::OPUS_4_7   => ['low', 'medium', 'high', 'xhigh', 'max'],
        self::OPUS_4_6   => ['low', 'medium', 'high', 'max'],
        self::SONNET_4_6 => ['low', 'medium', 'high', 'max'],
    ];

    /**
     * Effort values the API accepts for a model; empty if effort is unsupported.
     *
     * @return list<string>
     */
    public static function getAllowedEfforts(string $model): array {
        return self::ALLOWED_EFFORTS[self::canonicalId($model)] ?? [];
    }

    public static function isAllowedEffort(string $model, string $effort): bool {
        return in_array($effort, self::getAllowedEfforts($model), true);
    }

    // ── Thinking policy (API-enforced) ────────────────────────────────────

    /** Omitting `thinking` runs adaptive thinking. */
    public const THINKING_DEFAULT_ADAPTIVE = 'adaptive';
    /** Omitting `thinking` runs without thinking. */
    public const THINKING_DEFAULT_OFF = 'off';

    /** Thinking cannot be turned off: `{type: disabled}` is a 400 at every effort. */
    public const THINKING_OFF_NEVER = 'never';
    /** Turning thinking off means sending `{type: disabled}`. */
    public const THINKING_OFF_DISABLED = 'disabled';
    /** Turning thinking off means omitting the parameter. */
    public const THINKING_OFF_OMIT = 'omit';

    /**
     * What each thinking-capable model does when `thinking` is omitted, and
     * how (or whether) it can be turned off. On the 5-series omitting the
     * parameter no longer means "off", so "off" has to be expressed per model.
     *
     * `off_max_effort` is the highest effort the API accepts together with
     * `{type: disabled}`: Opus 5 rejects the pair at `xhigh` and `max`.
     *
     * @var array<string, array{default: string, off: string, off_max_effort?: string}>
     */
    private const THINKING_POLICY = [
        self::FABLE_5_2  => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::MYTHOS_5_2 => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::MYTHOS_5_1 => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::MYTHOS_5   => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::FABLE_5_1  => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::FABLE_5    => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::OPUS_5_6   => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::OPUS_5_5   => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::OPUS_5     => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_DISABLED, 'off_max_effort' => 'high'],
        self::SONNET_5_6 => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        // Sonnet 5.5 rejects {type: disabled} at every effort; Haiku 5.5 takes it up to high.
        self::SONNET_5_5 => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_NEVER],
        self::HAIKU_5_5  => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_DISABLED, 'off_max_effort' => 'high'],
        self::SONNET_5   => ['default' => self::THINKING_DEFAULT_ADAPTIVE, 'off' => self::THINKING_OFF_DISABLED],
        self::OPUS_4_8   => ['default' => self::THINKING_DEFAULT_OFF, 'off' => self::THINKING_OFF_OMIT],
        self::OPUS_4_7   => ['default' => self::THINKING_DEFAULT_OFF, 'off' => self::THINKING_OFF_OMIT],
        self::OPUS_4_6   => ['default' => self::THINKING_DEFAULT_OFF, 'off' => self::THINKING_OFF_OMIT],
        self::SONNET_4_6 => ['default' => self::THINKING_DEFAULT_OFF, 'off' => self::THINKING_OFF_OMIT],
    ];

    /**
     * What the model does when `thinking` is omitted. Models without a policy
     * entry (no thinking support, or unknown) are treated as off.
     */
    public static function thinkingDefault(string $model): string {
        return self::THINKING_POLICY[self::canonicalId($model)]['default'] ?? self::THINKING_DEFAULT_OFF;
    }

    /**
     * How "thinking off" is expressed for a model: THINKING_OFF_NEVER,
     * THINKING_OFF_DISABLED or THINKING_OFF_OMIT. Unknown models omit.
     */
    public static function thinkingOffMode(string $model): string {
        return self::THINKING_POLICY[self::canonicalId($model)]['off'] ?? self::THINKING_OFF_OMIT;
    }

    public static function canDisableThinking(string $model): bool {
        return self::thinkingOffMode($model) !== self::THINKING_OFF_NEVER;
    }

    /**
     * Highest effort the API accepts with `{type: disabled}`, or null when any
     * allowed effort is fine.
     */
    public static function maxEffortWithThinkingDisabled(string $model): ?string {
        $policy = self::THINKING_POLICY[self::canonicalId($model)] ?? [];
        return $policy['off_max_effort'] ?? null;
    }

    /**
     * Models whose thinking `display` defaults to `omitted` (empty thinking
     * text), so a readable summary has to be requested with
     * `display: summarized`. Opus 4.6 and Sonnet 4.6 still summarise by
     * default and are left alone.
     */
    private const THINKING_SUMMARY_OPT_IN = [
        self::FABLE_5_2  => true,
        self::MYTHOS_5_2 => true,
        self::MYTHOS_5_1 => true,
        self::MYTHOS_5   => true,
        self::FABLE_5_1  => true,
        self::FABLE_5    => true,
        self::OPUS_5_6   => true,
        self::OPUS_5_5   => true,
        self::OPUS_5     => true,
        self::SONNET_5_6 => true,
        self::SONNET_5_5 => true,
        self::HAIKU_5_5  => true,
        self::SONNET_5   => true,
        self::OPUS_4_8   => true,
        self::OPUS_4_7   => true,
    ];

    public static function thinkingSummaryNeedsOptIn(string $model): bool {
        return self::THINKING_SUMMARY_OPT_IN[self::canonicalId($model)] ?? false;
    }

    // ── Service tier ──────────────────────────────────────────────────────

    /**
     * Every `service_tier` value the Messages API accepts; used for settings
     * validation. Mirrors Anthropic\Messages\MessageCreateParams\ServiceTier.
     *
     * There is deliberately no per-model table here. `standard_only` is valid
     * everywhere, and `auto` degrades to standard capacity rather than failing
     * when the model or the organisation has no priority capacity — so a static
     * list would only go stale without ever preventing an error.
     */
    public const ALL_SERVICE_TIERS = ['auto', 'standard_only'];

    public static function isAllowedServiceTier(string $tier): bool {
        return in_array($tier, self::ALL_SERVICE_TIERS, true);
    }

    // ── Fast mode (speed) ─────────────────────────────────────────────────

    /**
     * Models that accept `speed: fast` on the Claude API. Unlike thinking and
     * effort, the Models API exposes no capability flag for this, so the table
     * is hand-maintained; an unsupported combination is rejected by the API at
     * create time. Other platforms offer it on other models (Opus 5.6 only on
     * Google Cloud), so ask ClaudeSDKService::supportsFastMode() for a request.
     * https://platform.claude.com/docs/en/build-with-claude/fast-mode#feature-availability
     */
    private const SUPPORTS_FAST_MODE = [
        self::FABLE_5_2  => true,
        self::MYTHOS_5_2 => true,
        self::OPUS_5_5   => true,
        self::OPUS_5     => true,
    ];

    /**
     * Whether a model accepts fast mode (`speed: fast`, beta
     * fast-mode-2026-02-01) on the Claude API — roughly 2.5x the output token
     * rate at premium pricing. Not available on the Batch API.
     */
    public static function supportsFastMode(string $model): bool {
        return self::SUPPORTS_FAST_MODE[self::canonicalId($model)] ?? false;
    }

    // ── Mid-conversation system messages ──────────────────────────────────

    /**
     * Models that accept `role: "system"` entries inside `messages`. GA, no
     * beta header. Not Sonnet 5, and not the 4.x line before Opus 4.8; the
     * Models API has no flag for it, so the table is hand-maintained.
     */
    private const SUPPORTS_MID_CONVERSATION_SYSTEM = [
        self::FABLE_5_2  => true,
        self::MYTHOS_5_2 => true,
        self::MYTHOS_5_1 => true,
        self::MYTHOS_5   => true,
        self::FABLE_5_1  => true,
        self::FABLE_5    => true,
        self::OPUS_5_6   => true,
        self::OPUS_5_5   => true,
        self::OPUS_5     => true,
        self::SONNET_5_6 => true,
        self::SONNET_5_5 => true,
        self::HAIKU_5_5  => true,
        self::OPUS_4_8   => true,
    ];

    /**
     * Whether a model accepts mid-conversation system messages. Elsewhere they
     * are folded into the user turn (see Provider\SystemMessages).
     */
    public static function supportsMidConversationSystem(string $model): bool {
        return self::SUPPORTS_MID_CONVERSATION_SYSTEM[self::canonicalId($model)] ?? false;
    }

    // ── Extended output on the Batch API ──────────────────────────────────

    /** Output ceiling with the extended-output beta, where the model supports it. */
    public const EXTENDED_MAX_TOKENS = 300000;

    /**
     * Models that accept the extended-output beta
     * (`output-300k-2026-03-24`), which raises the output ceiling on
     * *batch* requests from 128,000 to 300,000 tokens. The synchronous
     * Messages API keeps the 128,000 ceiling on every model.
     *
     * Hand-maintained for the same reason as SUPPORTS_FAST_MODE: the Models
     * API reports no capability flag for it. Sending the header on a model
     * that does not support it risks a 400 on the whole batch, so the table
     * is deliberately conservative — the Fable family, the 5.6 models
     * and everything below Sonnet 4.6 are absent.
     */
    private const SUPPORTS_EXTENDED_OUTPUT = [
        self::OPUS_5_5   => true,
        self::OPUS_5     => true,
        self::OPUS_4_8   => true,
        self::OPUS_4_7   => true,
        self::OPUS_4_6   => true,
        self::SONNET_5   => true,
        self::SONNET_5_5 => true,
        self::HAIKU_5_5  => true,
        self::SONNET_4_6 => true,
    ];

    /**
     * Models that accept a task budget (`output_config.task_budget`, beta
     * task-budgets-2026-03-13). Not Sonnet 5, and nothing before Opus 4.7;
     * hand-maintained, as the Models API reports no flag for it.
     */
    private const SUPPORTS_TASK_BUDGET = [
        self::FABLE_5_2    => true,
        self::MYTHOS_5_2   => true,
        self::FABLE_5_1    => true,
        self::FABLE_5      => true,
        self::OPUS_5_6     => true,
        self::OPUS_5_5     => true,
        self::OPUS_5       => true,
        self::MYTHOS_5_1   => true,
        self::MYTHOS_5     => true,
        self::SONNET_5_6   => true,
        self::SONNET_5_5   => true,
        self::HAIKU_5_5    => true,
        self::OPUS_4_8     => true,
        self::OPUS_4_7     => true,
    ];

    public static function supportsTaskBudget(string $model): bool {
        return self::SUPPORTS_TASK_BUDGET[self::canonicalId($model)] ?? false;
    }

    /**
     * Models documented to take JSON outputs (`output_config.format`), per
     * the structured outputs guide
     * (https://platform.claude.com/docs/en/build-with-claude/structured-outputs).
     * Sonnet 4.5 is not listed there, so it gets a prompted answer that is
     * checked in code like every other one.
     */
    private const SUPPORTS_STRUCTURED_OUTPUTS = [
        self::FABLE_5_2  => true,
        self::FABLE_5_1  => true,
        self::FABLE_5    => true,
        self::MYTHOS_5_2 => true,
        self::MYTHOS_5_1 => true,
        self::MYTHOS_5   => true,
        self::OPUS_5_6   => true,
        self::OPUS_5_5   => true,
        self::OPUS_5     => true,
        self::OPUS_4_8   => true,
        self::OPUS_4_7   => true,
        self::OPUS_4_6   => true,
        self::SONNET_5_6 => true,
        self::SONNET_5_5 => true,
        self::SONNET_5   => true,
        self::SONNET_4_6 => true,
        self::HAIKU_5_5  => true,
        self::HAIKU_4_5  => true,
        self::OPUS_4_5   => true,
    ];

    public static function supportsStructuredOutputs(string $model): bool {
        return self::SUPPORTS_STRUCTURED_OUTPUTS[self::canonicalId($model)] ?? false;
    }

    public static function supportsExtendedOutput(string $model): bool {
        return self::SUPPORTS_EXTENDED_OUTPUT[self::canonicalId($model)] ?? false;
    }

    /**
     * Output ceiling for a batch request sent with the extended-output beta.
     * Falls back to the ordinary ceiling for models that do not support it,
     * so callers can use it unconditionally.
     */
    public static function getExtendedMaxTokenCeiling(string $model): int {
        return self::supportsExtendedOutput($model)
            ? self::EXTENDED_MAX_TOKENS
            : self::getMaxTokenCeiling($model);
    }
}
