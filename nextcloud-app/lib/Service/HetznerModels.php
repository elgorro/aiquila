<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

/**
 * Hetzner Inference model registry.
 *
 * `GET /v1/models` answers with ids only: no modalities, no task, no context
 * length, no retirement date. Everything the app needs to know about a model
 * beyond its id therefore lives here, from Hetzner's "Models and licences"
 * page (https://docs.hetzner.com/ai/inference-api/models/models-and-licences/):
 * which ids chat and which only embed, which accept images, which
 * `reasoning_effort` values each accepts, the output-token ceilings used to
 * clamp max_tokens, display labels naming the developer, and the ids Hetzner
 * no longer serves.
 *
 * The live listing still decides what is offered: a model Hetzner adds after
 * this release appears in the picker as "not verified", and a model it shuts
 * down disappears from it (Hetzner announces shutdowns about two months ahead
 * and then answers the id with 401).
 */
class HetznerModels {

    // ── Model ID constants (Hugging Face ids, as Hetzner recommends) ───────

    /** Aleph Alpha Kolibri 1, German and English focus, 262,144-token context. */
    public const KOLIBRI_1 = 'Aleph-Alpha/Kolibri-1';

    /** Z.ai GLM 5.3, text, 1,048,576-token context. */
    public const GLM_5_3 = 'zai-org/GLM-5.3';

    /** Z.ai GLM 5.3 Flash, the only vision model, 1,048,576-token context. */
    public const GLM_5_3_FLASH = 'zai-org/GLM-5.3-Flash';

    /** BAAI BGE M3, embeddings only: chat requests to it return 404. */
    public const BGE_M3 = 'BAAI/bge-m3';

    // ── Application defaults ────────────────────────────────────────────────

    /**
     * Kolibri 1: developed in Germany by Aleph Alpha, focused on German and
     * English, Apache 2.0. Image input needs GLM 5.3 Flash instead.
     */
    public const DEFAULT_MODEL      = self::KOLIBRI_1;
    public const DEFAULT_MAX_TOKENS = 16384;

    /**
     * Reasoning effort used when neither the conversation, the user nor the
     * admin picked one. Every official chat model reasons by default (GLM at
     * `max`, Kolibri at `high`), and reasoning tokens count against max_tokens
     * and are billed as output, so the API defaults can use up the whole
     * output budget and return an empty answer. `low` is accepted by all three.
     */
    public const DEFAULT_EFFORT = 'low';

    /** Every `reasoning_effort` value any Hetzner model accepts, mildest first. */
    public const ALL_EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    // ── Registry ────────────────────────────────────────────────────────────

    /**
     * Second ids `GET /v1/models` lists for the same model. Folded onto the
     * Hugging Face id so the picker shows each model once and a saved alias
     * is still recognised.
     */
    private const ALIASES = [
        'z-ai/glm-5.3'       => self::GLM_5_3,
        'z-ai/glm-5.3-flash' => self::GLM_5_3_FLASH,
        'baai/bge-m3'        => self::BGE_M3,
    ];

    /**
     * Display labels: model name and developer with its home country. Hetzner
     * processes every request in its own EU datacenters whatever the model's
     * origin; the country says who built it.
     */
    private const LABELS = [
        self::KOLIBRI_1     => 'Kolibri 1 · Aleph Alpha, Germany',
        self::GLM_5_3       => 'GLM 5.3 · Z.ai, China',
        self::GLM_5_3_FLASH => 'GLM 5.3 Flash · Z.ai, China',
        self::BGE_M3        => 'BGE M3 · BAAI, China',
    ];

    /** Chat models, in picker order. */
    private const CHAT_MODELS = [self::KOLIBRI_1, self::GLM_5_3, self::GLM_5_3_FLASH];

    /** Models that only create embeddings (`/v1/embeddings`). */
    private const EMBEDDING_MODELS = [self::BGE_M3];

    /** Chat models that accept no image input. Only GLM 5.3 Flash does. */
    private const TEXT_ONLY = [self::KOLIBRI_1, self::GLM_5_3];

    /**
     * Output-token ceilings. Hetzner documents no output limit of its own:
     * input and output share the context window, and a max_tokens above it
     * returns 400. The ceilings leave most of the window for the input.
     */
    private const MAX_TOKENS_CEILING = [
        self::KOLIBRI_1     => 65536,
        self::GLM_5_3       => 131072,
        self::GLM_5_3_FLASH => 131072,
    ];

    /** `reasoning_effort` values per model. GLM maps anything else to `max`. */
    private const ALLOWED_EFFORTS = [
        self::KOLIBRI_1     => ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'],
        self::GLM_5_3       => ['low', 'high', 'max'],
        self::GLM_5_3_FLASH => ['low', 'high', 'max'],
    ];

    /**
     * Ids the Inference experiment served that the official product does not.
     * Requests to them return 401, so a stored one is replaced: once by the
     * repair step, and at request time should one be set again afterwards.
     */
    private const RETIRED = [
        'Qwen/Qwen3.6-35B-A3B-FP8',
        'Qwen/Qwen3.6-35B-A3B',
        'Qwen3.8-27B',
        'Qwen/Qwen3.8-27B',
    ];

    // ── Lookups ─────────────────────────────────────────────────────────────

    /** The Hugging Face id for an alias; any other id unchanged. */
    public static function canonical(string $model): string {
        return self::ALIASES[$model] ?? self::ALIASES[strtolower($model)] ?? $model;
    }

    /** Display label ("Kolibri 1 · Aleph Alpha, Germany"), '' for an unknown id. */
    public static function label(string $model): string {
        return self::LABELS[self::canonical($model)] ?? '';
    }

    public static function isChatModel(string $model): bool {
        return in_array(self::canonical($model), self::CHAT_MODELS, true);
    }

    public static function isEmbeddingModel(string $model): bool {
        return in_array(self::canonical($model), self::EMBEDDING_MODELS, true);
    }

    /** An id from the Inference experiment that the official product no longer serves. */
    public static function isRetired(string $model): bool {
        return in_array($model, self::RETIRED, true);
    }

    /** @return list<string> */
    public static function retiredModels(): array {
        return self::RETIRED;
    }

    /** @return array<string, string> alias => Hugging Face id */
    public static function aliases(): array {
        return self::ALIASES;
    }

    /**
     * Maximum output token ceiling for a model; used to clamp the configured
     * max_tokens value. Unknown IDs get the app default.
     */
    public static function getMaxTokenCeiling(string $model): int {
        return self::MAX_TOKENS_CEILING[self::canonical($model)] ?? self::DEFAULT_MAX_TOKENS;
    }

    /**
     * Whether a model accepts image input. Unknown IDs default to true: a
     * model added after this release should not be crippled by a registry
     * that has not caught up with it, and the API rejects an unsupported
     * modality on its own.
     */
    public static function supportsVision(string $model): bool {
        $id = self::canonical($model);
        return !in_array($id, self::TEXT_ONLY, true) && !in_array($id, self::EMBEDDING_MODELS, true);
    }

    /**
     * `reasoning_effort` values a model accepts; empty for a model the
     * registry does not know, which then gets no parameter at all.
     *
     * @return list<string>
     */
    public static function getAllowedEfforts(string $model): array {
        return self::ALLOWED_EFFORTS[self::canonical($model)] ?? [];
    }

    public static function isAllowedEffort(string $model, string $effort): bool {
        return in_array($effort, self::getAllowedEfforts($model), true);
    }

    /**
     * Ordered fallback model list for the settings UI, used only when the live
     * /models call fails. The field also accepts a free-typed model id.
     *
     * @return list<string>
     */
    public static function getAllModels(): array {
        return self::CHAT_MODELS;
    }
}
