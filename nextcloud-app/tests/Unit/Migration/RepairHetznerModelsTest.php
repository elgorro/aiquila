<?php

namespace OCA\AIquila\Tests\Unit\Migration;

use OCA\AIquila\Migration\RepairHetznerModels;
use OCP\Config\IUserConfig;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RepairHetznerModelsTest extends TestCase {
    /** @param array<string, string> $userValues */
    private function run_(?string $appValue, array $userValues, bool $expectAppDelete, array $expectUserDeletes): void {
        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('hasKey')->willReturn($appValue !== null);
        $appConfig->method('getValueString')->willReturn($appValue ?? '');
        $appConfig->expects($expectAppDelete ? $this->once() : $this->never())
            ->method('deleteKey')->with('aiquila', 'model_hetzner');

        $userConfig = $this->createMock(IUserConfig::class);
        $userConfig->expects($this->once())->method('getValuesByUsers')->with('aiquila', 'user_model_hetzner')->willReturn($userValues);
        $deleted = [];
        $userConfig->method('deleteUserConfig')->willReturnCallback(function (string $user) use (&$deleted) {
            $deleted[] = $user;
        });

        (new RepairHetznerModels($appConfig, $userConfig, $this->createStub(LoggerInterface::class)))
            ->run($this->createStub(IOutput::class));

        $this->assertSame($expectUserDeletes, $deleted);
    }

    public function testRemovesExperimentModelsForInstanceAndUsers(): void {
        $this->run_('Qwen/Qwen3.6-35B-A3B-FP8', [
            'alice' => 'Qwen3.8-27B',
            'bob' => 'zai-org/GLM-5.3-Flash',
            'carol' => 'Qwen/Qwen3.8-27B',
        ], true, ['alice', 'carol']);
    }

    public function testLeavesOfficialAndCustomModelsAlone(): void {
        $this->run_('Aleph-Alpha/Kolibri-1', ['bob' => 'vendor/new-model'], false, []);
    }

    public function testDoesNothingWhenNothingIsStored(): void {
        $this->run_(null, [], false, []);
    }
}
