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
     * @param iterable<array{model: string, service_tier?: ?string, speed?: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens?: ?int, cache_read_tokens?: ?int}> $rows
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
     * @param array{model: string, service_tier?: ?string, speed?: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens?: ?int, cache_read_tokens?: ?int} $row
     * @return array{currency: string, amount: float}|null
     */
    public function rowCost(array $row): ?array {
        $rate = $this->pricing->rateFor($row['model']);
        if ($rate === null) {
            return null;
        }
        $cost = ((float)$row['input_tokens'] * $rate->input
            + (float)$row['output_tokens'] * $rate->output
            + (float)($row['cache_creation_tokens'] ?? 0) * $rate->cacheWrite
            + (float)($row['cache_read_tokens'] ?? 0) * $rate->cacheRead) / (float)self::PER;

        if (($row['speed'] ?? null) === 'fast' && $rate->fastMultiplier !== null) {
            $cost *= $rate->fastMultiplier;
        }
        if (($row['service_tier'] ?? null) === 'batch') {
            $cost *= $this->pricing->batchMultiplier();
        }
        return ['currency' => $rate->currency, 'amount' => $cost];
    }
}
