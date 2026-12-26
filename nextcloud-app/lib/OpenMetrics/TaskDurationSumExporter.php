<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\OpenMetrics;

use Generator;
use OCP\OpenMetrics\Metric;
use Override;

/** The `_sum` series of the task duration histogram; see TaskDurationExporter. */
class TaskDurationSumExporter extends TaskDurationExporter {
    #[Override]
    public function name(): string {
        return 'aiquila_task_duration_seconds_sum';
    }

    #[Override]
    public function help(): string {
        return 'Total duration of AIquila tasks in seconds, by task type and status.';
    }

    #[Override]
    public function metrics(): Generator {
        foreach ($this->durations->series() as $series) {
            $labels = ['task_type' => $series['task_type'], 'status' => $series['status']];
            yield new Metric($series['sum'], $labels);
        }
    }
}
