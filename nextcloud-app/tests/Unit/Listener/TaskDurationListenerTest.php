<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Listener;

use OCA\AIquila\Db\Coworker;
use OCA\AIquila\Db\CoworkerRun;
use OCA\AIquila\Event\CoworkerRunFinishedEvent;
use OCA\AIquila\Listener\TaskDurationListener;
use OCA\AIquila\Service\TaskDurationService;
use OCP\EventDispatcher\Event;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;
use OCP\TaskProcessing\Task;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TaskDurationListenerTest extends TestCase {
    /** @var list<array{string, string, ?int, ?int}> */
    private array $recorded = [];

    private function handle(Event $event, string $providerId = 'aiquila:text2text'): void {
        $provider = $this->createStub(IProvider::class);
        $provider->method('getId')->willReturn($providerId);
        $manager = $this->createStub(IManager::class);
        $manager->method('getPreferredProvider')->willReturn($provider);
        $durations = $this->createStub(TaskDurationService::class);
        $durations->method('record')->willReturnCallback(function (string $type, string $status, ?int $from, ?int $to): void {
            $this->recorded[] = [$type, $status, $from, $to];
        });
        (new TaskDurationListener($manager, $durations, $this->createStub(LoggerInterface::class)))->handle($event);
    }

    private function task(): Task {
        // No user: background tasks count too.
        $task = new Task('core:text2text', ['input' => 'x'], 'assistant', null);
        $task->setStartedAt(100);
        $task->setEndedAt(107);
        return $task;
    }

    public function testRecordsTasksThatSucceededAndFailed(): void {
        $this->handle(new TaskSuccessfulEvent($this->task()));
        $this->handle(new TaskFailedEvent($this->task(), 'no'));

        $this->assertSame([
            ['core:text2text', 'success', 100, 107],
            ['core:text2text', 'error', 100, 107],
        ], $this->recorded);
    }

    public function testIgnoresTasksOfOtherProviders(): void {
        $this->handle(new TaskSuccessfulEvent($this->task()), 'llm2:text2text');
        $this->assertSame([], $this->recorded);
    }

    public function testRecordsCoworkerRuns(): void {
        $coworker = new Coworker();
        $coworker->setTaskType('docs:summarize');
        $run = new CoworkerRun();
        $run->setStatus(CoworkerRun::STATUS_ERROR);
        $run->setStartedAt(100);
        $run->setFinishedAt(400);

        $this->handle(new CoworkerRunFinishedEvent($coworker, $run));
        $this->assertSame([['docs:summarize', 'error', 100, 400]], $this->recorded);
    }

    public function testAThrowableDoesNotReachTheEventChain(): void {
        $manager = $this->createStub(IManager::class);
        $manager->method('getPreferredProvider')->willThrowException(new \RuntimeException('boom'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        (new TaskDurationListener($manager, $this->createStub(TaskDurationService::class), $logger))
            ->handle(new TaskSuccessfulEvent($this->task()));
    }
}
