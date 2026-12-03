<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Controller;

use OCA\AIquila\Controller\UsageCostController;
use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\Pricing\ModelPricing;
use OCA\AIquila\Service\Pricing\UsageCost;
use OCA\AIquila\Tests\Unit\Service\Pricing\InMemorySettings;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Whose cost each route reports, and the admin pricing routes.
 */
class UsageCostControllerTest extends TestCase {
    use InMemorySettings;

    /** @var list<array{?string, ?int, ?int}> */
    private array $queried = [];
    private ModelPricing $modelPricing;

    private function controller(): UsageCostController {
        $mapper = $this->createStub(UsageStatMapper::class);
        $mapper->method('sumForCost')->willReturnCallback(function (?string $user, ?int $from = null, ?int $to = null): array {
            $this->queried[] = [$user, $from, $to];
            return [
                ['model' => 'claude-opus-5-5', 'service_tier' => 'batch', 'speed' => null, 'input_tokens' => 1_000_000,
                    'output_tokens' => 0, 'cache_creation_tokens' => 0, 'cache_read_tokens' => 1_000_000],
                ['model' => 'local-model', 'service_tier' => null, 'speed' => null, 'input_tokens' => 7,
                    'output_tokens' => 3, 'cache_creation_tokens' => 0, 'cache_read_tokens' => 0],
            ];
        });
        $this->modelPricing = $this->pricing();
        return new UsageCostController(
            'aiquila',
            $this->createStub(IRequest::class),
            $mapper,
            new UsageCost($this->modelPricing),
            $this->modelPricing,
            'alice',
            $this->createStub(LoggerInterface::class),
        );
    }

    public function testCostIsTheCallersOwnUsage(): void {
        $response = $this->controller()->cost('2026-11-01', '2026-11-30');

        $this->assertSame(200, $response->getStatus());
        $this->assertSame([['alice', 1793491200, 1796083200]], $this->queried);
        $data = $response->getData();
        // Batch: ($4 input + $0.20 cache reads) / 2.
        $this->assertSame('USD', $data['costs'][0]['currency']);
        $this->assertEqualsWithDelta(2.1, $data['costs'][0]['amount'], 1e-9);
        $this->assertSame(2_000_000, $data['priced_tokens']);
        $this->assertSame(10, $data['unpriced_tokens']);
        $this->assertSame(['local-model'], $data['unpriced_models']);
        $this->assertSame('USD', $data['groups'][0]['currency']);
        $this->assertNull($data['groups'][1]['cost']);
        $this->assertNull($data['groups'][1]['currency']);
    }

    public function testCostRejectsABadDate(): void {
        $response = $this->controller()->cost('yesterday-ish');
        $this->assertSame(400, $response->getStatus());
        $this->assertSame([], $this->queried);
    }

    public function testAdminCostCoversEveryoneOrOneUser(): void {
        $controller = $this->controller();
        $controller->adminCost();
        $controller->adminCost(null, null, 'bob');
        $controller->adminCost(null, null, '');

        $this->assertSame([[null, null, null], ['bob', null, null], [null, null, null]], $this->queried);
    }

    public function testOnlyThePersonalCostIsOpenToNonAdmins(): void {
        $class = new \ReflectionClass(UsageCostController::class);
        $this->assertNotEmpty($class->getMethod('cost')->getAttributes(NoAdminRequired::class));
        foreach (['adminCost', 'pricing', 'setPricing', 'deletePricing'] as $method) {
            $this->assertEmpty($class->getMethod($method)->getAttributes(NoAdminRequired::class), $method);
            $openApi = $class->getMethod($method)->getAttributes(OpenAPI::class)[0]->getArguments();
            $this->assertSame(OpenAPI::SCOPE_ADMINISTRATION, $openApi['scope'] ?? null, $method);
        }
    }

    public function testSetPricingOverridesAndReturnsTheTable(): void {
        $controller = $this->controller();
        $response = $controller->setPricing('local-model', input: 0.5, output: 1.5);

        $this->assertSame(200, $response->getStatus());
        $row = $this->find($response->getData()['models'], 'local-model');
        $this->assertSame(['override', true, 0.5, 1.5, 0.5, 0.5], [$row['source'], $row['priced'], $row['input'], $row['output'], $row['cache_write'], $row['cache_read']]);
        $this->assertSame(0.5, $this->modelPricing->rateFor('local-model')?->input);
        $this->assertSame('USD', $row['currency']);
    }

    public function testSetPricingInAnotherCurrency(): void {
        $controller = $this->controller();
        $controller->setPricing('local-model', input: 1, output: 1, currency: 'eur');
        $this->assertSame('EUR', $this->modelPricing->rateFor('local-model')?->currency);
        $this->assertSame(400, $controller->setPricing('local-model', input: 1, output: 1, currency: 'Euro')->getStatus());

        $data = $controller->cost()->getData();
        $this->assertSame(['EUR', 'USD'], array_column($data['costs'], 'currency'));
    }

    public function testSetPricingCanMarkAModelUnpriced(): void {
        $controller = $this->controller();
        $controller->setPricing('claude-opus-5-5', priced: false);
        $this->assertNull($this->modelPricing->rateFor('claude-opus-5-5'));
    }

    public function testSetPricingValidates(): void {
        $controller = $this->controller();
        $this->assertSame(400, $controller->setPricing(' ', input: 1, output: 1)->getStatus());
        $this->assertSame(400, $controller->setPricing(str_repeat('m', 101), input: 1, output: 1)->getStatus());
        $this->assertSame(400, $controller->setPricing('m', input: 1)->getStatus());
        $this->assertSame(400, $controller->setPricing('m', input: -1, output: 1)->getStatus());
        $this->assertSame([], $this->modelPricing->overrides());
    }

    public function testDeletePricing(): void {
        $controller = $this->controller();
        $this->assertSame(404, $controller->deletePricing('claude-opus-5-5')->getStatus());

        $controller->setPricing('claude-opus-5-5', input: 1, output: 1);
        $response = $controller->deletePricing('claude-opus-5-5');
        $this->assertSame(200, $response->getStatus());
        $this->assertSame('shipped', $this->find($response->getData()['models'], 'claude-opus-5-5')['source']);
    }

    /**
     * @param list<array<string, mixed>> $models
     * @return array<string, mixed>
     */
    private function find(array $models, string $id): array {
        foreach ($models as $row) {
            if ($row['model'] === $id) {
                return $row;
            }
        }
        $this->fail("$id not in the table");
    }
}
