<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service\Pricing;

use OCA\AIquila\Service\ClaudeModels;
use OCA\AIquila\Service\Pricing\ModelPricing;
use OCA\AIquila\Service\Pricing\ModelRate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The shipped table, the admin's overrides on top, and how a recorded model
 * id finds its price.
 */
class ModelPricingTest extends TestCase {
    use InMemorySettings;

    /** Rates from https://platform.claude.com/docs/en/about-claude/pricing (2026-12-03). */
    public function testShipsTheCacheTierRatesNotTheInputRate(): void {
        $opus = $this->pricing()->rateFor('claude-opus-5-5');
        $this->assertNotNull($opus);
        $this->assertSame([4.0, 20.0, 5.0, 0.2, 2.0], [$opus->input, $opus->output, $opus->cacheWrite, $opus->cacheRead, $opus->fastMultiplier]);

        $sonnet = $this->pricing()->rateFor('claude-sonnet-4-6');
        $this->assertNotNull($sonnet);
        $this->assertSame([3.75, 0.3], [$sonnet->cacheWrite, $sonnet->cacheRead]);
        $this->assertNull($sonnet->fastMultiplier);
    }

    /** Every model the app offers has a price, so a fresh install shows a cost. */
    public function testEveryOfferedClaudeModelIsPriced(): void {
        $pricing = $this->pricing();
        foreach (ClaudeModels::getAllModels() as $model) {
            $this->assertNotNull($pricing->rateFor($model), "$model has no price");
        }
    }

    /**
     * 5-minute cache writes are 1.25x input on every Anthropic model, and
     * cache reads never cost more than 0.1x: a typo in the JSON shows here.
     */
    public function testShippedRatesKeepTheCacheMultipliers(): void {
        foreach ($this->pricing()->table() as $id => ['rate' => $rate]) {
            $this->assertNotNull($rate);
            $this->assertEqualsWithDelta($rate->input * 1.25, $rate->cacheWrite, 1e-9, "$id cache write");
            $this->assertLessThanOrEqual($rate->input * 0.1 + 1e-9, $rate->cacheRead, "$id cache read");
            $this->assertEqualsWithDelta($rate->input * 5, $rate->output, 1e-9, "$id output");
        }
        $this->assertSame(0.5, $this->pricing()->batchMultiplier());
    }

    /** @return iterable<string, array{string, string}> */
    public static function platformSpellings(): iterable {
        yield 'bedrock' => ['anthropic.claude-opus-5-5', 'claude-opus-5-5'];
        yield 'bedrock profile' => ['global.anthropic.claude-sonnet-5', 'claude-sonnet-5'];
        yield 'vertex snapshot' => ['claude-haiku-4-5@20251001', 'claude-haiku-4-5-20251001'];
        yield 'undated alias' => ['claude-haiku-4-5', 'claude-haiku-4-5'];
    }

    #[DataProvider('platformSpellings')]
    public function testFindsAPlatformSpellingByItsFirstPartyId(string $recorded, string $firstParty): void {
        $pricing = $this->pricing();
        $this->assertEquals($pricing->rateFor($firstParty), $pricing->rateFor($recorded));
    }

    public function testUnknownModelIsUnpriced(): void {
        $this->assertNull($this->pricing()->rateFor('mistral-large-latest'));
        $this->assertNull($this->pricing()->rateFor(''));
    }

    public function testAnOverrideReplacesTheShippedRateAndPricesNewModels(): void {
        $pricing = $this->pricing();
        $pricing->setOverride('claude-opus-5-5', new ModelRate(3, 15, 3.75, 0.3));
        $pricing->setOverride('mistral-large-latest', ModelRate::fromArray(['input' => 2, 'output' => 6]));

        $fresh = $this->pricing();
        $this->assertSame(3.0, $fresh->rateFor('claude-opus-5-5')?->input);
        $mistral = $fresh->rateFor('mistral-large-latest');
        $this->assertNotNull($mistral);
        // No cache rates given: cached tokens bill as plain input.
        $this->assertSame([2.0, 2.0], [$mistral->cacheWrite, $mistral->cacheRead]);
    }

    /** An override on the exact platform id beats the first-party price. */
    public function testAnOverrideKeepsItsCurrency(): void {
        $pricing = $this->pricing();
        $pricing->setOverride('mistral-large-latest', ModelRate::fromArray(['input' => 2, 'output' => 6, 'currency' => 'EUR']));

        $this->assertSame('EUR', $this->pricing()->rateFor('mistral-large-latest')?->currency);
        $this->assertSame('USD', $this->pricing()->rateFor('claude-opus-5-5')?->currency);
    }

    public function testAnOverrideOnThePlatformIdWins(): void {
        $pricing = $this->pricing();
        $pricing->setOverride('anthropic.claude-opus-5-5', new ModelRate(4.4, 22, 5.5, 0.22));

        $this->assertSame(4.4, $pricing->rateFor('anthropic.claude-opus-5-5')?->input);
        $this->assertSame(4.0, $pricing->rateFor('claude-opus-5-5')?->input);
    }

    public function testANullOverrideMakesTheModelUnpriced(): void {
        $pricing = $this->pricing();
        $pricing->setOverride('claude-opus-5-5', null);

        $this->assertNull($pricing->rateFor('claude-opus-5-5'));
        $row = array_values(array_filter($pricing->describe()['models'], static fn (array $m): bool => $m['model'] === 'claude-opus-5-5'))[0];
        $this->assertFalse($row['priced']);
        $this->assertSame('override', $row['source']);
        $this->assertNull($row['input']);
    }

    public function testRemovingAndResettingOverrides(): void {
        $pricing = $this->pricing();
        $pricing->setOverride('a', new ModelRate(1, 2, 1, 1));
        $pricing->setOverride('b', new ModelRate(1, 2, 1, 1));

        $this->assertTrue($pricing->removeOverride('a'));
        $this->assertFalse($pricing->removeOverride('a'));
        $this->assertSame(['b'], array_keys($pricing->overrides()));

        $pricing->resetOverrides();
        $this->assertArrayNotHasKey(ModelPricing::CONFIG_KEY, $this->appConfig);
    }

    /** A broken override is skipped and logged, never fatal to the widget. */
    public function testABrokenOverrideIsIgnored(): void {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $this->appConfig[ModelPricing::CONFIG_KEY] = json_encode([
            'claude-opus-5-5' => ['input' => -1, 'output' => 2],
            'good-model' => ['input' => 1, 'output' => 2],
        ]);

        $pricing = $this->pricing($logger);
        $this->assertSame(4.0, $pricing->rateFor('claude-opus-5-5')?->input);
        $this->assertSame(1.0, $pricing->rateFor('good-model')?->input);
    }

    public function testInvalidJsonIsIgnored(): void {
        $this->appConfig[ModelPricing::CONFIG_KEY] = '{not json';
        $this->assertSame(4.0, $this->pricing()->rateFor('claude-opus-5-5')?->input);

        $this->appConfig[ModelPricing::CONFIG_KEY] = '[1, 2]';
        $this->assertSame([], $this->pricing()->overrides());
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidEntries(): iterable {
        yield 'not an object' => ['3', 'must be an object'];
        yield 'missing output' => [['input' => 1], 'input and output'];
        yield 'negative' => [['input' => 1, 'output' => -2], 'non-negative'];
        yield 'string' => [['input' => '1', 'output' => 2], 'must be a number'];
        yield 'unknown field' => [['input' => 1, 'output' => 2, 'cache' => 1], 'unknown pricing field'];
        yield 'zero fast' => [['input' => 1, 'output' => 2, 'fast_multiplier' => 0], 'greater than 0'];
        yield 'bad currency' => [['input' => 1, 'output' => 2, 'currency' => 'euro'], 'ISO 4217'];
    }

    #[DataProvider('invalidEntries')]
    public function testRejectsInvalidEntries(mixed $entry, string $message): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);
        ModelRate::fromArray($entry);
    }

    public function testDescribeListsShippedAndOverriddenModels(): void {
        $pricing = $this->pricing();
        $pricing->setOverride('local-llama', new ModelRate(0, 0, 0, 0));
        $table = $pricing->describe();

        $this->assertSame(0.5, $table['batch_multiplier']);
        $this->assertSame(['USD'], array_values(array_unique(array_filter(array_column($table['models'], 'currency')))));
        $ids = array_column($table['models'], 'model');
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
        $this->assertContains('local-llama', $ids);
        $this->assertContains('claude-fable-5-2', $ids);
    }
}
