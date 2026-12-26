<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\OpenMetrics;

use OCA\AIquila\Service\TaskDurationService;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\MetricType;
use Override;

/**
 * Base of the three exporters that make up the
 * `aiquila_task_duration_seconds` histogram.
 *
 * Nextcloud prints every sample under its family's name, with no way to add
 * the `_bucket`, `_sum` and `_count` a histogram family needs. So each is a
 * family of its own. Their type is `unknown`, the one type whose samples
 * carry no suffix (OpenMetrics 1.0, "Unknown"). Prometheus does not need the
 * type: `histogram_quantile()` works on the `_bucket` series and its `le` label.
 */
abstract class TaskDurationExporter implements IMetricFamily {
    public function __construct(
        protected readonly TaskDurationService $durations,
    ) {
    }

    #[Override]
    public function type(): MetricType {
        return MetricType::unknown;
    }

    #[Override]
    public function unit(): string {
        // A unit has to be the end of the family name, which the suffix is.
        return '';
    }
}
