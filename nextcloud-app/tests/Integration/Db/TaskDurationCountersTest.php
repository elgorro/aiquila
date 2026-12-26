<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Db;

use OCA\AIquila\Db\TaskDurationCounters;
use OCA\AIquila\Tests\Integration\IntegrationTestCase;

final class TaskDurationCountersTest extends IntegrationTestCase {
    public function testAddCreatesARowAndThenCounts(): void {
        $counters = $this->service(TaskDurationCounters::class);
        $counters->add($this->user, 'success', 5, 4);
        $counters->add($this->user, 'success', 5, 3);
        $counters->add($this->user, 'success', TaskDurationCounters::OVERFLOW, 90000);
        $counters->add($this->user, 'error', 5, 5);

        $rows = array_values(array_filter($counters->findAll(), fn (array $r): bool => $r['task_type'] === $this->user));
        $this->assertSame([
            ['task_type' => $this->user, 'status' => 'error', 'bucket' => 5, 'observations' => 1, 'sum_seconds' => 5],
            ['task_type' => $this->user, 'status' => 'success', 'bucket' => 0, 'observations' => 1, 'sum_seconds' => 90000],
            ['task_type' => $this->user, 'status' => 'success', 'bucket' => 5, 'observations' => 2, 'sum_seconds' => 7],
        ], $rows);
    }
}
