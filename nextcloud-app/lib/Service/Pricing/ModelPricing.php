<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Pricing;

use OCA\AIquila\AppInfo\Application;
use OCA\AIquila\Service\AppSettings;
use OCA\AIquila\Service\ClaudeModels;
use Psr\Log\LoggerInterface;

/**
 * The model pricing table: the rates shipped in
 * `lib/Resources/model-pricing.json`, with the admin's overrides on top.
 *
 * Overrides live in the app config key `model_pricing` as a JSON object keyed
 * by model id. An entry replaces the shipped rates for that model; a `null`
 * entry marks the model as unpriced, so its tokens show without a cost.
 * `occ aiquila:pricing` edits them, so a price change needs no release.
 *
 * Each entry carries its own currency (the shipped ones are USD, as Anthropic
 * bills); nothing is converted.
 *
 * A model is looked up by its exact id first, then by the first-party id
 * ClaudeModels::canonicalId() maps it to. A Bedrock or Vertex spelling
 * therefore gets the Anthropic rates unless an override names that exact id.
 */
class ModelPricing {
    public const FILE = __DIR__ . '/../../Resources/model-pricing.json';
    public const CONFIG_KEY = 'model_pricing';

    /** @var array{rates: array<string, ModelRate>, batch: float}|null */
    private ?array $shipped = null;

    /** Parsed overrides, read once per request; writes clear it. @var array<string, ?ModelRate>|null */
    private ?array $overrides = null;

    public function __construct(
        private AppSettings $settings,
        private LoggerInterface $logger,
    ) {
    }

    /** Rates for $model, or null when the model is unpriced. */
    public function rateFor(string $model): ?ModelRate {
        if ($model === '') {
            return null;
        }
        $overrides = $this->overrides();
        foreach (array_unique([$model, ClaudeModels::canonicalId($model)]) as $id) {
            if (array_key_exists($id, $overrides)) {
                return $overrides[$id];
            }
            $shipped = $this->shipped()['rates'][$id] ?? null;
            if ($shipped !== null) {
                return $shipped;
            }
        }
        return null;
    }

    /** What a Batch API request costs relative to the standard rates. */
    public function batchMultiplier(): float {
        return $this->shipped()['batch'];
    }

    /**
     * Every priced model, overrides applied, sorted by id. Each row says
     * whether its rates come from the shipped table or an override.
     *
     * @return array<string, array{rate: ?ModelRate, source: 'shipped'|'override'}>
     */
    public function table(): array {
        $table = [];
        foreach ($this->shipped()['rates'] as $id => $rate) {
            $table[$id] = ['rate' => $rate, 'source' => 'shipped'];
        }
        foreach ($this->overrides() as $id => $rate) {
            $table[$id] = ['rate' => $rate, 'source' => 'override'];
        }
        ksort($table);
        return $table;
    }

    /**
     * The table as plain data, for `occ aiquila:pricing --json` and the API.
     * An unpriced model (an override of null) has `priced: false` and null rates.
     *
     * @return array{unit: 'per million tokens', batch_multiplier: float, models: list<array{model: string, source: 'shipped'|'override', priced: bool, currency: ?string, input: ?float, output: ?float, cache_write: ?float, cache_read: ?float, fast_multiplier: ?float}>}
     */
    public function describe(): array {
        $models = [];
        foreach ($this->table() as $id => ['rate' => $rate, 'source' => $source]) {
            $models[] = [
                'model' => (string)$id,
                'source' => $source,
                'priced' => $rate !== null,
                'currency' => $rate?->currency,
                'input' => $rate?->input,
                'output' => $rate?->output,
                'cache_write' => $rate?->cacheWrite,
                'cache_read' => $rate?->cacheRead,
                'fast_multiplier' => $rate?->fastMultiplier,
            ];
        }
        return [
            'unit' => 'per million tokens',
            'batch_multiplier' => $this->batchMultiplier(),
            'models' => $models,
        ];
    }

    /**
     * Set the override for $model: rates, or null to mark it unpriced.
     *
     * @throws \InvalidArgumentException when $model is empty
     */
    public function setOverride(string $model, ?ModelRate $rate): void {
        if (trim($model) === '') {
            throw new \InvalidArgumentException('model id must not be empty');
        }
        $raw = $this->rawOverrides();
        $raw[$model] = $rate?->toArray();
        $this->store($raw);
    }

    /** Drop the override for $model, so the shipped rates (if any) apply again. */
    public function removeOverride(string $model): bool {
        $raw = $this->rawOverrides();
        if (!array_key_exists($model, $raw)) {
            return false;
        }
        unset($raw[$model]);
        $this->store($raw);
        return true;
    }

    /** Drop every override. */
    public function resetOverrides(): void {
        $this->settings->deleteAppValue(Application::APP_ID, self::CONFIG_KEY);
        $this->overrides = null;
    }

    /**
     * The admin's overrides, parsed. An entry that does not parse is logged and
     * skipped rather than failing every cost calculation.
     *
     * @return array<string, ?ModelRate>
     */
    public function overrides(): array {
        if ($this->overrides !== null) {
            return $this->overrides;
        }
        $out = [];
        foreach ($this->rawOverrides() as $id => $entry) {
            if ($entry === null) {
                $out[$id] = null;
                continue;
            }
            try {
                $out[$id] = ModelRate::fromArray($entry);
            } catch (\InvalidArgumentException $e) {
                $this->logger->warning('AIquila: ignoring the model pricing override for {model}: {error}', [
                    'model' => $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        return $this->overrides = $out;
    }

    /** @return array<string, mixed> */
    private function rawOverrides(): array {
        $json = $this->settings->getAppValue(Application::APP_ID, self::CONFIG_KEY, '');
        if ($json === '') {
            return [];
        }
        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->warning('AIquila: the model_pricing app setting is not valid JSON; ignoring it', ['exception' => $e]);
            return [];
        }
        if (!is_array($data) || (array_is_list($data) && $data !== [])) {
            $this->logger->warning('AIquila: the model_pricing app setting must be a JSON object keyed by model id; ignoring it');
            return [];
        }
        $out = [];
        foreach ($data as $id => $entry) {
            $out[(string)$id] = $entry;
        }
        return $out;
    }

    /** @param array<string, mixed> $raw */
    private function store(array $raw): void {
        if ($raw === []) {
            $this->resetOverrides();
            return;
        }
        ksort($raw);
        $this->settings->setAppValue(Application::APP_ID, self::CONFIG_KEY, json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
        $this->overrides = null;
    }

    /** @return array{rates: array<string, ModelRate>, batch: float} */
    private function shipped(): array {
        if ($this->shipped !== null) {
            return $this->shipped;
        }
        $rates = [];
        $batch = 1.0;
        try {
            $contents = file_get_contents(self::FILE);
            $data = json_decode($contents === false ? '' : $contents, true, 16, JSON_THROW_ON_ERROR);
            if (is_array($data)) {
                $batch = is_int($data['batch_multiplier'] ?? null) || is_float($data['batch_multiplier'] ?? null)
                    ? (float)$data['batch_multiplier']
                    : 1.0;
                $currency = is_string($data['currency'] ?? null) ? $data['currency'] : ModelRate::DEFAULT_CURRENCY;
                foreach (is_array($data['models'] ?? null) ? $data['models'] : [] as $id => $entry) {
                    $rates[(string)$id] = ModelRate::fromArray($entry, $currency);
                }
            }
        } catch (\JsonException|\InvalidArgumentException $e) {
            $this->logger->error('AIquila: the shipped model pricing table could not be read', ['exception' => $e]);
        }
        return $this->shipped = ['rates' => $rates, 'batch' => $batch];
    }
}
