<?php

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Controller;

use OCA\AIquila\Controller\HealthController;
use OCA\AIquila\Service\HealthCheckService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HealthControllerTest extends TestCase {
    #[DataProvider('statuses')]
    public function testHealthyUnlessACheckWarnsOrFails(string $status, bool $healthy): void {
        $checks = [
            ['id' => 'php_extensions', 'status' => 'success', 'message' => 'OK'],
            ['id' => 'provider_reachable', 'status' => $status, 'message' => 'x'],
        ];
        $health = $this->createStub(HealthCheckService::class);
        $health->method('run')->willReturn($checks);

        $response = (new HealthController('aiquila', $this->createStub(IRequest::class), $health))->index();

        $this->assertSame(200, $response->getStatus());
        $this->assertSame(['healthy' => $healthy, 'checks' => $checks], $response->getData());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function statuses(): iterable {
        yield 'success' => ['success', true];
        yield 'info' => ['info', true];
        yield 'warning' => ['warning', false];
        yield 'error' => ['error', false];
    }

    public function testOnlyAdminsCanCallIt(): void {
        $method = new \ReflectionMethod(HealthController::class, 'index');
        foreach ([NoAdminRequired::class, PublicPage::class, NoCSRFRequired::class] as $attribute) {
            $this->assertSame([], $method->getAttributes($attribute), $attribute);
        }
    }
}
