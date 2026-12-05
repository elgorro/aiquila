<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Pricing;

/**
 * Estimates what recorded token usage cost, from the model pricing table.
 *
 * Each model is priced in its entry's currency. Totals are kept per currency
 * and never converted.
 *
 * Each of the four token kinds is billed at its own rate. `input_tokens` is
 * the uncached input only: Anthropic reports cache writes and cache reads
 * outside it, and the OpenAI-compatible providers report no cache tokens at
 * all, so nothing is counted twice.
 *
 * A request served by the Batch API (`service_tier` 'batch') costs the
 * table's batch multiplier times the standard rates; one served in fast mode
 * (`speed` 'fast') costs the model's fast-mode multiplier times them. Both
 * apply to cache tokens too. Priority Tier is priced at the standard rates,
 * since its price is set per contract.
 *
 * A model with no rates contributes its tokens and no cost: the estimate says
 * how many tokens went unpriced rather than guessing a price for them.
 */
class UsageCost {
    private const PER = 1_000_000;

    public function __construct(
        private ModelPricing $pricing,
    ) {
    }

    /**
     * @param iterable<array{model: string, service_tier?: ?string, speed?: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens?: ?int, cache_read_tokens?: ?int, ...}> $rows
     */
    public function estimate(iterable $rows): CostEstimate {
        /** @var array<string, float> $costs */
        $costs = [];
        $priced = 0;
        $unpriced = 0;
        $unpricedModels = [];

        foreach ($rows as $row) {
            $tokens = $row['input_tokens'] + $row['output_tokens']
                + ($row['cache_creation_tokens'] ?? 0) + ($row['cache_read_tokens'] ?? 0);
            if ($tokens === 0) {
                continue;
            }
            $rowCost = $this->rowCost($row);
            if ($rowCost === null) {
                $unpriced += $tokens;
                $unpricedModels[$row['model']] = true;
                continue;
            }
            $costs[$rowCost['currency']] = ($costs[$rowCost['currency']] ?? 0.0) + $rowCost['amount'];
            $priced += $tokens;
        }

        ksort($costs);
        $models = array_map('strval', array_keys($unpricedModels));
        sort($models);
        return new CostEstimate($costs, $priced, $unpriced, $models);
    }

    /**
     * The cost of one row in its model's currency, or null when the model is unpriced.
     *
     * @param array{model: string, service_tier?: ?string, speed?: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens?: ?int, cache_read_tokens?: ?int, ...} $row
     * @return array{currency: string, amount: float}|null
     */
    public function rowCost(array $row): ?array {
        $kinds = $this->rowCostByKind($row);
        if ($kinds === null) {
            return null;
        }
        return [
            'currency' => $kinds['currency'],
            'amount' => $kinds['input'] + $kinds['output'] + $kinds['cache_write'] + $kinds['cache_read'],
        ];
    }

    /**
     * The cost of one row split by token kind, in its model's currency, or
     * null when the model is unpriced. The batch and fast-mode multipliers
     * apply to every kind.
     *
     * @param array{model: string, service_tier?: ?string, speed?: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens?: ?int, cache_read_tokens?: ?int, ...} $row
     * @return array{currency: string, input: float, output: float, cache_write: float, cache_read: float}|null
     */
    public function rowCostByKind(array $row): ?array {
        $rate = $this->pricing->rateFor($row['model']);
        if ($rate === null) {
            return null;
        }
        $factor = 1.0 / (float)self::PER;
        if (($row['speed'] ?? null) === 'fast' && $rate->fastMultiplier !== null) {
            $factor *= $rate->fastMultiplier;
        }
        if (($row['service_tier'] ?? null) === 'batch') {
            $factor *= $this->pricing->batchMultiplier();
        }
        return [
            'currency' => $rate->currency,
            'input' => (float)$row['input_tokens'] * $rate->input * $factor,
            'output' => (float)$row['output_tokens'] * $rate->output * $factor,
            'cache_write' => (float)($row['cache_creation_tokens'] ?? 0) * $rate->cacheWrite * $factor,
            'cache_read' => (float)($row['cache_read_tokens'] ?? 0) * $rate->cacheRead * $factor,
        ];
    }

    /**
     * What one row would have cost without the prompt cache: every cache
     * write and cache read billed as plain input. Null when the model is unpriced.
     *
     * @param array{model: string, service_tier?: ?string, speed?: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens?: ?int, cache_read_tokens?: ?int, ...} $row
     * @return array{currency: string, amount: float}|null
     */
    public function rowCostWithoutCache(array $row): ?array {
        return $this->rowCost([
            'model' => $row['model'],
            'service_tier' => $row['service_tier'] ?? null,
            'speed' => $row['speed'] ?? null,
            'input_tokens' => $row['input_tokens'] + ($row['cache_creation_tokens'] ?? 0) + ($row['cache_read_tokens'] ?? 0),
            'output_tokens' => $row['output_tokens'],
            'cache_creation_tokens' => 0,
            'cache_read_tokens' => 0,
        ]);
    }
}
