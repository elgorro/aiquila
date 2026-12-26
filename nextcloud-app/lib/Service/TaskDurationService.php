<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCA\AIquila\Db\CoworkerRun;
use OCA\AIquila\Db\TaskDurationCounters;
use Psr\Log\LoggerInterface;

/**
 * Records how long tasks took, and reads it back as a cumulative histogram.
 *
 * Only tasks that ended by themselves count: a cancelled one says when the
 * user gave up, not how long the work takes.
 *
 * @psalm-type TaskDurationSeries = array{task_type: string, status: string, buckets: array<int, int>, count: int, sum: int}
 */
class TaskDurationService {
    /**
     * Bucket upper bounds in seconds. A single model call takes seconds to
     * minutes; the last ones are for coworker runs, which can wait up to a day
     * for a provider's batch API.
     *
     * Changing them is safe for stored counters: a counter belongs to every
     * bucket whose bound is at least its own.
     */
    public const BOUNDS = [1, 2, 5, 10, 20, 30, 60, 120, 300, 600, 1800, 3600, 21600, 86400];

    /** @var list<TaskDurationSeries>|null */
    private ?array $series = null;

    public function __construct(
        private readonly TaskDurationCounters $counters,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Count a finished task. Never throws: a metric must not fail the task.
     *
     * @param int|null $startedAt null when the task never started
     */
    public function record(string $taskType, string $status, ?int $startedAt, ?int $endedAt): void {
        if ($startedAt === null || $endedAt === null
            || !in_array($status, [CoworkerRun::STATUS_SUCCESS, CoworkerRun::STATUS_ERROR], true)) {
            return;
        }
        // The clock can be set back while a task runs.
        $seconds = max(0, $endedAt - $startedAt);
        $this->series = null;
        try {
            $this->counters->add($taskType, $status, self::bucketFor($seconds), $seconds);
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila: could not record a task duration', [
                'taskType' => $taskType,
                'exception' => $e,
            ]);
        }
    }

    private static function bucketFor(int $seconds): int {
        foreach (self::BOUNDS as $bound) {
            if ($seconds <= $bound) {
                return $bound;
            }
        }
        return TaskDurationCounters::OVERFLOW;
    }

    /**
     * One entry per task type and status, with cumulative bucket counts keyed
     * by upper bound. `count` is the +Inf bucket.
     *
     * Kept for the rest of the request: three exporters read it in one scrape,
     * and `_count` has to equal the +Inf bucket.
     *
     * @return list<TaskDurationSeries>
     */
    public function series(): array {
        if ($this->series !== null) {
            return $this->series;
        }
        /** @var array<string, TaskDurationSeries> $series */
        $series = [];
        foreach ($this->counters->findAll() as $row) {
            $key = $row['task_type'] . "\n" . $row['status'];
            $entry = $series[$key] ?? [
                'task_type' => $row['task_type'],
                'status' => $row['status'],
                'buckets' => array_fill_keys(self::BOUNDS, 0),
                'count' => 0,
                'sum' => 0,
            ];
            if ($row['bucket'] !== TaskDurationCounters::OVERFLOW) {
                foreach (self::BOUNDS as $bound) {
                    if ($row['bucket'] <= $bound) {
                        $entry['buckets'][$bound] = ($entry['buckets'][$bound] ?? 0) + $row['observations'];
                    }
                }
            }
            $entry['count'] += $row['observations'];
            $entry['sum'] += $row['sum_seconds'];
            $series[$key] = $entry;
        }
        return $this->series = array_values($series);
    }
}
