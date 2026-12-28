<?php

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service;

use OCA\AIquila\Service\AppSettings;
use OCA\AIquila\Service\HealthCheckService;
use OCA\AIquila\Service\TaskTypeRegistration;
use OCA\AIquila\SetupCheck\HetznerModelServed;
use OCA\AIquila\SetupCheck\McpServerReachable;
use OCA\AIquila\SetupCheck\PhpExtensions;
use OCA\AIquila\SetupCheck\ProviderConfigured;
use OCA\AIquila\SetupCheck\ProviderReachable;
use OCA\AIquila\SetupCheck\StreamingNotBuffered;
use OCA\AIquila\SetupCheck\TextAssistantAvailable;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\SetupCheck\SetupResult;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HealthCheckServiceTest extends TestCase {
    /** Stands for anything a check may write into its own description. */
    private const SECRET = 'sk-secret at https://llm.internal.example:8000';

    private int $now = 1_800_000_000;

    /** @var array<string, string> */
    private array $config = [];

    private int $probes = 0;

    /**
     * @param list<string> $providerIds
     * @param array<string, array<mixed>> $availableTypes
     */
    private function service(
        SetupResult|\Throwable|null $reachable = null,
        ?SetupResult $other = null,
        array $providerIds = ['aiquila:text2text'],
        array $availableTypes = ['core:text2text' => []],
    ): HealthCheckService {
        $reachable ??= SetupResult::success(self::SECRET);
        $other ??= SetupResult::success(self::SECRET);

        $reachableCheck = $this->createStub(ProviderReachable::class);
        $reachableCheck->method('run')->willReturnCallback(function () use ($reachable): SetupResult {
            $this->probes++;
            return $reachable instanceof \Throwable ? throw $reachable : $reachable;
        });
        $stub = function (string $class) use ($other) {
            $check = $this->createStub($class);
            $check->method('run')->willReturn($other);
            return $check;
        };

        $manager = $this->createStub(IManager::class);
        $manager->method('getProviders')->willReturn(array_map(function (string $id): IProvider {
            $provider = $this->createStub(IProvider::class);
            $provider->method('getId')->willReturn($id);
            $provider->method('getTaskTypeId')->willReturn('core:text2text');
            return $provider;
        }, $providerIds));
        $manager->method('getAvailableTaskTypes')->willReturn($availableTypes);

        $settings = $this->createStub(AppSettings::class);
        $settings->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->config[$key] ?? $default);
        $settings->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
            $this->config[$key] = $value;
        });
        $time = $this->createStub(ITimeFactory::class);
        $time->method('getTime')->willReturnCallback(fn (): int => $this->now);

        return new HealthCheckService(
            $stub(ProviderConfigured::class),
            $reachableCheck,
            $stub(HetznerModelServed::class),
            $stub(PhpExtensions::class),
            $stub(StreamingNotBuffered::class),
            $stub(TextAssistantAvailable::class),
            $stub(McpServerReachable::class),
            new TaskTypeRegistration($manager),
            $settings,
            $time,
            $this->createStub(LoggerInterface::class),
        );
    }

    /** @return array<string, string> status by check id */
    private static function statuses(HealthCheckService $service): array {
        return array_column($service->run(), 'status', 'id');
    }

    public function testReportsEveryCheck(): void {
        $this->assertSame([
            'provider_configured' => 'success',
            'provider_reachable' => 'success',
            'hetzner_model_served' => 'success',
            'php_extensions' => 'success',
            'streaming_not_buffered' => 'success',
            'text_assistant' => 'success',
            'mcp_servers' => 'success',
            'task_providers' => 'success',
            'task_types' => 'success',
        ], self::statuses($this->service()));
    }

    /** @return iterable<string, array{SetupResult|\Throwable, string}> */
    public static function results(): iterable {
        yield 'success' => [SetupResult::success(self::SECRET), 'success'];
        yield 'info' => [SetupResult::info(self::SECRET), 'info'];
        yield 'warning' => [SetupResult::warning(self::SECRET), 'warning'];
        yield 'error' => [SetupResult::error(self::SECRET), 'error'];
        yield 'exception' => [new \RuntimeException(self::SECRET), 'error'];
    }

    #[DataProvider('results')]
    public function testPassesOnTheSeverityButNeverTheDescription(SetupResult|\Throwable $result, string $status): void {
        $service = $this->service($result, $result instanceof SetupResult ? $result : null);

        $this->assertSame($status, self::statuses($service)['provider_reachable']);
        $json = json_encode($service->run(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('sk-secret', $json);
        $this->assertStringNotContainsString('internal.example', $json);
    }

    public function testMissingTaskProvidersAndDisabledTaskTypesAreErrors(): void {
        $none = self::statuses($this->service(providerIds: ['other:text2text']));
        $this->assertSame('error', $none['task_providers']);
        $this->assertSame('error', $none['task_types']);

        $disabled = self::statuses($this->service(availableTypes: ['core:audio2text' => []]));
        $this->assertSame('success', $disabled['task_providers']);
        $this->assertSame('error', $disabled['task_types']);
    }

    public function testNothingIsProbedUntilSomethingScrapes(): void {
        $service = $this->service(SetupResult::warning('x'), SetupResult::info('x'));

        $service->refresh();
        $this->assertSame(0, $this->probes);

        $this->assertSame([], $service->forScrape());
        $this->assertSame(0, $this->probes, 'a scrape must not wait for the checks');

        $service->refresh();
        $this->assertSame(1, $this->probes);
        $passing = $service->forScrape();
        $this->assertFalse($passing['provider_reachable']);
        $this->assertTrue($passing['provider_configured'], 'info passes');
        $this->assertCount(9, $passing);

        $this->now += HealthCheckService::SCRAPE_WINDOW + 1;
        $service->refresh();
        $this->assertSame(1, $this->probes, 'nobody scraped for an hour');
    }

    public function testAnOldResultIsNotReported(): void {
        $service = $this->service();
        $service->forScrape();
        $service->refresh();

        $this->now += HealthCheckService::MAX_AGE;
        $this->assertNotSame([], $service->forScrape());
        $this->now++;
        $this->assertSame([], $service->forScrape());
    }

    public function testAnUnreadableOrOutdatedResultIsDropped(): void {
        $this->config['health_result'] = 'not json';
        $this->assertSame([], $this->service()->forScrape());

        $this->config['health_result'] = json_encode(['checkedAt' => $this->now, 'passing' => ['removed_check' => false, 'php_extensions' => true]], JSON_THROW_ON_ERROR);
        $this->assertSame(['php_extensions' => true], $this->service()->forScrape());
    }
}
