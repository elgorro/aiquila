<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service;

use OCA\AIquila\Db\TaskDurationCounters;
use OCA\AIquila\Service\TaskDurationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TaskDurationServiceTest extends TestCase {
    /** @return array<string, array{int, int, int}> ended (started at 1000), bucket, seconds */
    public static function durations(): array {
        return [
            'instant' => [1000, 1, 0],
            'on a bound' => [1005, 5, 5],
            'just above a bound' => [1006, 10, 6],
            'a day' => [87400, 86400, 86400],
            'above every bound' => [87401, TaskDurationCounters::OVERFLOW, 86401],
            'clock set back' => [990, 1, 0],
        ];
    }

    #[DataProvider('durations')]
    public function testRecordPicksTheBucket(int $endedAt, int $bucket, int $seconds): void {
        $counters = $this->createMock(TaskDurationCounters::class);
        $counters->expects($this->once())->method('add')->with('core:text2text', 'success', $bucket, $seconds);

        (new TaskDurationService($counters, $this->createStub(LoggerInterface::class)))
            ->record('core:text2text', 'success', 1000, $endedAt);
    }

    public function testOnlyTasksThatStartedAndEndedByThemselvesCount(): void {
        $counters = $this->createMock(TaskDurationCounters::class);
        $counters->expects($this->never())->method('add');
        $service = new TaskDurationService($counters, $this->createStub(LoggerInterface::class));

        $service->record('t', 'cancelled', 1, 2);
        $service->record('t', 'error', null, 2);
        $service->record('t', 'success', 1, null);
    }

    public function testAFailedWriteIsLoggedNotThrown(): void {
        $counters = $this->createStub(TaskDurationCounters::class);
        $counters->method('add')->willThrowException(new \RuntimeException('db gone'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        (new TaskDurationService($counters, $logger))->record('t', 'success', 1, 2);
    }

    public function testSeriesAreCumulativeAndReadOnce(): void {
        $counters = $this->createMock(TaskDurationCounters::class);
        $counters->expects($this->once())->method('findAll')->willReturn([
            ['task_type' => 'a', 'status' => 'error', 'bucket' => 5, 'observations' => 1, 'sum_seconds' => 4],
            ['task_type' => 'a', 'status' => 'success', 'bucket' => TaskDurationCounters::OVERFLOW, 'observations' => 1, 'sum_seconds' => 90000],
            ['task_type' => 'a', 'status' => 'success', 'bucket' => 5, 'observations' => 3, 'sum_seconds' => 12],
            // A bound that is no longer in BOUNDS counts from the next one up.
            ['task_type' => 'a', 'status' => 'success', 'bucket' => 15, 'observations' => 2, 'sum_seconds' => 25],
        ]);
        $service = new TaskDurationService($counters, $this->createStub(LoggerInterface::class));

        $series = $service->series();
        $this->assertSame($series, $service->series());
        $this->assertCount(2, $series);
        $this->assertSame(['error', 'success'], array_column($series, 'status'));
        $this->assertSame([1, 6], array_column($series, 'count'));
        $this->assertSame([4, 90037], array_column($series, 'sum'));
        $this->assertSame(TaskDurationService::BOUNDS, array_keys($series[1]['buckets']));
        $this->assertSame(
            [1 => 0, 2 => 0, 5 => 3, 10 => 3, 20 => 5],
            array_slice($series[1]['buckets'], 0, 5, true),
        );
        $this->assertSame(5, $series[1]['buckets'][86400]);
    }
}
