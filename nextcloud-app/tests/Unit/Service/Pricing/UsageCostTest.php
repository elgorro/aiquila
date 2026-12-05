<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service\Pricing;

use OCA\AIquila\Service\Pricing\ModelRate;
use OCA\AIquila\Service\Pricing\UsageCost;
use PHPUnit\Framework\TestCase;

/**
 * Cost from recorded token sums: each token kind at its own rate, batch and
 * fast mode on top, and unpriced models counted but not costed.
 */
class UsageCostTest extends TestCase {
    use InMemorySettings;

    private function cost(): UsageCost {
        return new UsageCost($this->pricing());
    }

    /** @param array<string, mixed> $row */
    private function amount(array $row): ?float {
        return $this->cost()->rowCost($row)['amount'] ?? null;
    }

    /** @return array{model: string, service_tier: ?string, speed: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens: int, cache_read_tokens: int} */
    private static function row(string $model, int $in = 0, int $out = 0, int $write = 0, int $read = 0, ?string $tier = null, ?string $speed = null): array {
        return ['model' => $model, 'service_tier' => $tier, 'speed' => $speed, 'input_tokens' => $in,
            'output_tokens' => $out, 'cache_creation_tokens' => $write, 'cache_read_tokens' => $read];
    }

    /**
     * The worked example on Anthropic's pricing page: Opus 5.5, 10k uncached
     * input, 40k cache reads, 15k output = $0.04 + $0.008 + $0.30.
     */
    public function testCacheReadsAreBilledAtTheCacheRate(): void {
        $cost = $this->amount(self::row('claude-opus-5-5', in: 10_000, out: 15_000, read: 40_000));
        $this->assertEqualsWithDelta(0.348, $cost, 1e-9);

        // Read as plain input, the same tokens would cost $0.50 — the overstatement this avoids.
        $naive = $this->amount(self::row('claude-opus-5-5', in: 50_000, out: 15_000));
        $this->assertEqualsWithDelta(0.5, $naive, 1e-9);
    }

    public function testCostByKindSplitsTheSameTotal(): void {
        $row = self::row('claude-opus-5-5', in: 10_000, out: 15_000, write: 2_000, read: 40_000);
        $kinds = $this->cost()->rowCostByKind($row);

        $this->assertNotNull($kinds);
        $this->assertSame('USD', $kinds['currency']);
        $this->assertEqualsWithDelta(0.04, $kinds['input'], 1e-9);
        $this->assertEqualsWithDelta(0.3, $kinds['output'], 1e-9);
        $this->assertEqualsWithDelta(0.01, $kinds['cache_write'], 1e-9);
        $this->assertEqualsWithDelta(0.008, $kinds['cache_read'], 1e-9);
        $this->assertEqualsWithDelta(
            $kinds['input'] + $kinds['output'] + $kinds['cache_write'] + $kinds['cache_read'],
            $this->amount($row),
            1e-12,
        );
    }

    public function testCostByKindAppliesBatchAndFastToEveryKind(): void {
        $kinds = $this->cost()->rowCostByKind(self::row('claude-opus-5-5', in: 1_000_000, out: 1_000_000, write: 1_000_000, read: 1_000_000, tier: 'batch', speed: 'fast'));

        // Fast doubles, batch halves.
        $this->assertNotNull($kinds);
        $this->assertEqualsWithDelta(4.0, $kinds['input'], 1e-9);
        $this->assertEqualsWithDelta(20.0, $kinds['output'], 1e-9);
        $this->assertEqualsWithDelta(5.0, $kinds['cache_write'], 1e-9);
        $this->assertEqualsWithDelta(0.2, $kinds['cache_read'], 1e-9);
    }

    public function testCostWithoutCacheBillsCacheTokensAsInput(): void {
        $cost = $this->cost()->rowCostWithoutCache(self::row('claude-opus-5-5', in: 10_000, out: 15_000, write: 2_000, read: 40_000));

        // 52k input at $4 + 15k output at $20.
        $this->assertSame('USD', $cost['currency'] ?? null);
        $this->assertEqualsWithDelta(0.208 + 0.3, $cost['amount'] ?? null, 1e-9);
    }

    public function testCostByKindAndWithoutCacheAreNullForUnpricedModels(): void {
        $this->assertNull($this->cost()->rowCostByKind(self::row('local-model', in: 5)));
        $this->assertNull($this->cost()->rowCostWithoutCache(self::row('local-model', in: 5)));
    }

    public function testCacheWritesAreBilledAtTheWriteRate(): void {
        // Sonnet 4.6: 1M writes at $3.75.
        $this->assertEqualsWithDelta(3.75, $this->amount(self::row('claude-sonnet-4-6', write: 1_000_000)), 1e-9);
    }

    public function testBatchHalvesEveryTokenKind(): void {
        $row = self::row('claude-sonnet-4-6', in: 1_000_000, out: 1_000_000, write: 1_000_000, read: 1_000_000);
        $standard = $this->amount($row);
        $batch = $this->amount(['service_tier' => 'batch'] + $row);
        $this->assertEqualsWithDelta(3 + 15 + 3.75 + 0.3, $standard, 1e-9);
        $this->assertEqualsWithDelta($standard / 2, $batch, 1e-9);
    }

    public function testFastModeUsesTheModelsMultiplier(): void {
        // Opus 5.5 fast: $8 / $40.
        $this->assertEqualsWithDelta(48.0, $this->amount(self::row('claude-opus-5-5', in: 1_000_000, out: 1_000_000, speed: 'fast')), 1e-9);
        // A model without fast-mode pricing keeps its standard rates.
        $this->assertEqualsWithDelta(18.0, $this->amount(self::row('claude-sonnet-4-6', in: 1_000_000, out: 1_000_000, speed: 'fast')), 1e-9);
    }

    public function testPriorityTierIsPricedAtStandardRates(): void {
        $row = self::row('claude-haiku-4-5-20251001', in: 1_000_000);
        $this->assertSame($this->amount($row), $this->amount(['service_tier' => 'priority'] + $row));
    }

    public function testUnpricedModelsCountTokensWithoutCost(): void {
        $estimate = $this->cost()->estimate([
            self::row('claude-haiku-4-5', in: 1_000_000),
            self::row('mistral-large-latest', in: 300, out: 200),
            self::row('local-model', out: 5),
            self::row('empty-model'),
        ]);

        $this->assertEqualsWithDelta(1.0, $estimate->costs['USD'], 1e-9);
        $this->assertSame(1_000_000, $estimate->pricedTokens);
        $this->assertSame(505, $estimate->unpricedTokens);
        $this->assertSame(['local-model', 'mistral-large-latest'], $estimate->unpricedModels);
        $this->assertTrue($estimate->hasCost());
        $this->assertTrue($estimate->isPartial());
    }

    public function testOnlyUnpricedUsageHasNoCost(): void {
        $estimate = $this->cost()->estimate([self::row('mistral-large-latest', in: 10)]);
        $this->assertFalse($estimate->hasCost());
        $this->assertNull($this->amount(self::row('mistral-large-latest', in: 10)));
    }

    /** Rows from before cache tokens were recorded carry null. */
    public function testNullCacheColumnsCountAsZero(): void {
        $row = ['model' => 'claude-haiku-4-5', 'input_tokens' => 1_000_000, 'output_tokens' => 0,
            'cache_creation_tokens' => null, 'cache_read_tokens' => null];
        $this->assertEqualsWithDelta(1.0, $this->amount($row), 1e-9);
    }

    /** Each price keeps its currency; totals are per currency and never converted. */
    public function testCostsInDifferentCurrenciesStaySeparate(): void {
        $pricing = $this->pricing();
        $pricing->setOverride('mistral-large-latest', ModelRate::fromArray(['input' => 2, 'output' => 6, 'currency' => 'EUR']));
        $cost = new UsageCost($pricing);

        $this->assertSame(['currency' => 'EUR', 'amount' => 8.0], $cost->rowCost(self::row('mistral-large-latest', in: 1_000_000, out: 1_000_000)));
        $estimate = $cost->estimate([
            self::row('mistral-large-latest', in: 1_000_000),
            self::row('claude-haiku-4-5', in: 1_000_000),
            self::row('mistral-large-latest', out: 1_000_000),
        ]);
        $this->assertSame(['EUR' => 8.0, 'USD' => 1.0], $estimate->costs);
        $this->assertSame([['currency' => 'EUR', 'amount' => 8.0], ['currency' => 'USD', 'amount' => 1.0]], $estimate->costList());
    }
}
