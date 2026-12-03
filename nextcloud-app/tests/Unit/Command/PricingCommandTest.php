<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Command;

use OCA\AIquila\Command\PricingCommand;
use OCA\AIquila\Service\Pricing\ModelPricing;
use OCA\AIquila\Tests\Unit\Service\Pricing\InMemorySettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * occ aiquila:pricing: list the table, and set, unprice, unset or reset overrides.
 */
class PricingCommandTest extends TestCase {
    use InMemorySettings;

    private ModelPricing $modelPricing;

    private function tester(): CommandTester {
        $this->modelPricing = $this->pricing();
        return new CommandTester(new PricingCommand($this->modelPricing));
    }

    public function testListsTheTable(): void {
        $tester = $this->tester();
        $this->assertSame(0, $tester->execute([]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('claude-opus-5-5', $display);
        $this->assertStringContainsString('shipped', $display);
        $this->assertStringContainsString('Batch API requests cost 0.5×', $display);
        $this->assertStringContainsString('USD', $display);
    }

    public function testListsAsJson(): void {
        $tester = $this->tester();
        $tester->execute(['--json' => true]);
        $data = json_decode($tester->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        $this->assertContains('claude-haiku-5-5', array_column($data['models'], 'model'));
    }

    public function testSetsAnOverride(): void {
        $tester = $this->tester();
        $this->assertSame(0, $tester->execute([
            'action' => 'set', 'model' => 'mistral-large-latest',
            '--input-rate' => '2', '--output-rate' => '6', '--cache-read-rate' => '0.2',
        ]));
        $rate = $this->modelPricing->rateFor('mistral-large-latest');
        $this->assertNotNull($rate);
        $this->assertSame([2.0, 6.0, 2.0, 0.2], [$rate->input, $rate->output, $rate->cacheWrite, $rate->cacheRead]);
        $this->assertSame('USD', $rate->currency);

        $tester->execute(['action' => 'set', 'model' => 'mistral-large-latest', '--input-rate' => '2', '--output-rate' => '6', '--currency' => 'eur']);
        $this->assertSame('EUR', $this->modelPricing->rateFor('mistral-large-latest')?->currency);
        $this->assertSame(2, $tester->execute(['action' => 'set', 'model' => 'm', '--input-rate' => '1', '--output-rate' => '1', '--currency' => 'Euro']));
    }

    public function testRejectsBadRates(): void {
        $tester = $this->tester();
        $this->assertSame(2, $tester->execute(['action' => 'set', 'model' => 'm', '--input-rate' => 'cheap', '--output-rate' => '1']));
        $this->assertSame(2, $tester->execute(['action' => 'set', 'model' => 'm', '--input-rate' => '1']));
        $this->assertSame(2, $tester->execute(['action' => 'set']));
        $this->assertSame(2, $tester->execute(['action' => 'frobnicate']));
        $this->assertSame([], $this->modelPricing->overrides());
    }

    public function testUnpricedUnsetAndReset(): void {
        $tester = $this->tester();
        $tester->execute(['action' => 'unpriced', 'model' => 'claude-opus-5-5']);
        $this->assertNull($this->modelPricing->rateFor('claude-opus-5-5'));

        $tester->execute(['action' => 'unset', 'model' => 'claude-opus-5-5']);
        $this->assertNotNull($this->modelPricing->rateFor('claude-opus-5-5'));
        $tester->execute(['action' => 'unset', 'model' => 'claude-opus-5-5']);
        $this->assertStringContainsString('has no override', $tester->getDisplay());

        $tester->execute(['action' => 'unpriced', 'model' => 'x']);
        $tester->execute(['action' => 'reset']);
        $this->assertSame([], $this->modelPricing->overrides());
    }
}
