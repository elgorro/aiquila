<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Command;

use OCA\AIquila\Command\DoctorCommand;
use OCA\AIquila\Service\Provider\Cloud\CloudSdk;
use OCA\AIquila\Service\Provider\LLMProviderFactory;
use OCA\AIquila\Service\Provider\LLMProviderInterface;
use OCA\AIquila\Service\TaskTypeRegistration;
use OCA\AIquila\SetupCheck\McpServerReachable;
use OCA\AIquila\SetupCheck\ProviderConfigured;
use OCA\AIquila\SetupCheck\ProviderReachable;
use OCA\AIquila\SetupCheck\TextAssistantAvailable;
use OCP\App\IAppManager;
use OCP\IL10N;
use OCP\SetupCheck\SetupResult;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Issue #1214: `aiquila:doctor` reports the instance's default provider, through
 * the same setup checks as Administration → Overview, not the Anthropic key.
 */
class DoctorCommandTest extends TestCase {
    private function provider(string $id, string $label, bool $configured): LLMProviderInterface {
        $provider = $this->createStub(LLMProviderInterface::class);
        $provider->method('getId')->willReturn($id);
        $provider->method('getLabel')->willReturn($label);
        $provider->method('isConfigured')->willReturn($configured);
        return $provider;
    }

    private function doctor(LLMProviderInterface $default, SetupResult $reachable, ?SetupResult $mcp = null): CommandTester {
        $l10n = $this->createStub(IL10N::class);
        $l10n->method('t')->willReturnCallback(
            fn(string $text, array $params = []) => $params ? vsprintf($text, $params) : $text
        );
        $factory = $this->createStub(LLMProviderFactory::class);
        $factory->method('getProvider')->willReturn($default);

        $taskProvider = $this->createStub(IProvider::class);
        $taskProvider->method('getId')->willReturn('aiquila:text2text');
        $taskProvider->method('getTaskTypeId')->willReturn('core:text2text');
        $taskManager = $this->createStub(IManager::class);
        $taskManager->method('getProviders')->willReturn([$taskProvider]);
        $taskManager->method('getAvailableTaskTypes')->willReturn(['core:text2text' => []]);

        $appManager = $this->createStub(IAppManager::class);
        $appManager->method('isEnabledForUser')->willReturn(true);
        $appManager->method('isEnabledForAnyone')->willReturn(true);

        $textCheck = $this->createStub(TextAssistantAvailable::class);
        $textCheck->method('run')->willReturn(SetupResult::success('Text ok'));
        $reachableCheck = $this->createStub(ProviderReachable::class);
        $reachableCheck->method('run')->willReturn($reachable);

        $mcpCheck = $this->createStub(McpServerReachable::class);
        $mcpCheck->method('run')->willReturn($mcp ?? SetupResult::success('MCP ok'));

        $tester = new CommandTester(new DoctorCommand(
            new TaskTypeRegistration($taskManager),
            $appManager,
            $textCheck,
            new ProviderConfigured($factory, $l10n),
            $reachableCheck,
            $factory,
            $this->createStub(CloudSdk::class),
            $mcpCheck,
        ));
        $tester->execute([]);
        return $tester;
    }

    public function testNonAnthropicDefaultWithoutAnthropicKeyIsReportedConfigured(): void {
        $tester = $this->doctor(
            $this->provider('local', 'Local model', true),
            SetupResult::success('Local model is reachable and offers the configured model.'),
        );
        $display = $tester->getDisplay();

        $this->assertSame(0, $tester->getStatusCode(), $display);
        $this->assertStringContainsString('5. Default provider', $display);
        $this->assertStringContainsString('✓ The default provider, Local model, is configured.', $display);
        $this->assertStringContainsString('✓ Local model is reachable', $display);
        $this->assertStringNotContainsString('Anthropic', $display);
        $this->assertStringNotContainsString('sk-ant-', $display);
    }

    public function testUnconfiguredDefaultIsFlaggedWithItsOwnFields(): void {
        $tester = $this->doctor(
            $this->provider('deepseek', 'DeepSeek', false),
            SetupResult::info('Skipped: the default provider, DeepSeek, is not configured yet.'),
        );
        $display = $tester->getDisplay();

        $this->assertStringContainsString('✗ The default provider, DeepSeek, is not configured.', $display);
        $this->assertStringContainsString('occ aiquila:configure --show --target-provider=deepseek', $display);
        $this->assertStringContainsString('· Skipped: the default provider, DeepSeek', $display);
        $this->assertStringNotContainsString('sk-ant-', $display);
        // Advisory, as the key check was: a fresh install has no provider yet.
        $this->assertSame(0, $tester->getStatusCode(), $display);
    }

    public function testUnreachableDefaultIsAnError(): void {
        $tester = $this->doctor(
            $this->provider('mistral', 'Mistral', true),
            SetupResult::error('Mistral: Unauthorized'),
        );

        $this->assertStringContainsString('✗ Mistral: Unauthorized', $tester->getDisplay());
        $this->assertStringNotContainsString('--target-provider', $tester->getDisplay());
    }

    /** The app works without MCP servers, so a failing one is shown but does not fail the command. */
    public function testAnMcpServerThatIsDownIsReportedWithItsDocsLink(): void {
        $tester = $this->doctor(
            $this->provider('local', 'Local model', true),
            SetupResult::success('ok'),
            SetupResult::error('Tools: cannot be reached.', 'https://docs.example/states'),
        );

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString("7. MCP servers\n  ✗ Tools: cannot be reached.\n    see: https://docs.example/states", $tester->getDisplay());
    }
}
