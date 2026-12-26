<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\OpenMetrics;

use Generator;
use OCP\OpenMetrics\Metric;
use Override;

/** The `_bucket` series of the task duration histogram; see TaskDurationExporter. */
class TaskDurationBucketExporter extends TaskDurationExporter {
    #[Override]
    public function name(): string {
        return 'aiquila_task_duration_seconds_bucket';
    }

    #[Override]
    public function help(): string {
        return 'AIquila tasks that took at most le seconds, by task type and status.';
    }

    #[Override]
    public function metrics(): Generator {
        foreach ($this->durations->series() as $series) {
            $labels = ['task_type' => $series['task_type'], 'status' => $series['status']];
            foreach ($series['buckets'] as $bound => $count) {
                // Canonical float form, as OpenMetrics asks for in `le`.
                yield new Metric($count, $labels + ['le' => $bound . '.0']);
            }
            yield new Metric($series['count'], $labels + ['le' => '+Inf']);
        }
    }
}
