<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Listener;

use OCA\AIquila\Db\CoworkerRun;
use OCA\AIquila\Event\CoworkerRunFinishedEvent;
use OCA\AIquila\Service\TaskDurationService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\TaskProcessing\Events\TaskFailedEvent;
use OCP\TaskProcessing\Events\TaskSuccessfulEvent;
use OCP\TaskProcessing\IManager as ITaskProcessingManager;
use OCP\TaskProcessing\Task;
use Psr\Log\LoggerInterface;

/**
 * Feeds the task duration histogram from finished TaskProcessing tasks and
 * coworker runs. Manual batch runs raise no event; BatchRunService records them.
 *
 * @implements IEventListener<TaskSuccessfulEvent|TaskFailedEvent|CoworkerRunFinishedEvent>
 */
class TaskDurationListener implements IEventListener {
    use AiquilaTaskTrait;

    public const EVENTS = [
        TaskSuccessfulEvent::class,
        TaskFailedEvent::class,
        CoworkerRunFinishedEvent::class,
    ];

    public function __construct(
        private ITaskProcessingManager $taskProcessingManager,
        private TaskDurationService $durations,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(Event $event): void {
        // Same reasoning as TaskSuccessfulListener: a throwable here would
        // abort the event chain for the listeners after this one.
        try {
            if ($event instanceof CoworkerRunFinishedEvent) {
                $run = $event->getRun();
                $this->durations->record($event->getCoworker()->getTaskType(), $run->getStatus(), $run->getStartedAt(), $run->getFinishedAt());
            } elseif ($event instanceof TaskSuccessfulEvent) {
                $this->recordTask($event->getTask(), CoworkerRun::STATUS_SUCCESS);
            } elseif ($event instanceof TaskFailedEvent) {
                $this->recordTask($event->getTask(), CoworkerRun::STATUS_ERROR);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila: could not record a task duration', ['exception' => $e]);
        }
    }

    private function recordTask(Task $task, string $status): void {
        if ($this->isAiquilaTask($task)) {
            $this->durations->record($task->getTaskTypeId(), $status, $task->getStartedAt(), $task->getEndedAt());
        }
    }
}
