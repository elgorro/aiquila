<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service\Pricing;

/**
 * The result of UsageCost::estimate(): what the priced tokens cost, one total
 * per currency, and how many tokens (of which models) had no price.
 *
 * Totals in different currencies are never added together or converted.
 */
final class CostEstimate {
    /**
     * @param array<string, float> $costs Currency code → total, sorted by code
     * @param list<string> $unpricedModels
     */
    public function __construct(
        public readonly array $costs,
        public readonly int $pricedTokens,
        public readonly int $unpricedTokens,
        public readonly array $unpricedModels,
    ) {
    }

    /** Whether any token had a price, i.e. whether there is a cost to show. */
    public function hasCost(): bool {
        return $this->pricedTokens > 0;
    }

    /** Whether some tokens are missing from the cost. */
    public function isPartial(): bool {
        return $this->unpricedTokens > 0;
    }

    /** @return list<array{currency: string, amount: float}> */
    public function costList(): array {
        $out = [];
        foreach ($this->costs as $currency => $amount) {
            $out[] = ['currency' => (string)$currency, 'amount' => $amount];
        }
        return $out;
    }
}
