<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\OpenMetrics;

use Generator;
use OCA\AIquila\Service\HealthCheckService;
use OCP\OpenMetrics\IMetricFamily;
use OCP\OpenMetrics\Metric;
use OCP\OpenMetrics\MetricType;
use Override;

/**
 * Exports each health check as a gauge (1 = passing, 0 = warning or error).
 * No sample means no recent result; see HealthCheckService.
 */
class CheckStatusExporter implements IMetricFamily {
    public function __construct(
        private HealthCheckService $health,
    ) {
    }

    #[Override]
    public function name(): string {
        return 'aiquila_check_status';
    }

    #[Override]
    public function type(): MetricType {
        return MetricType::gauge;
    }

    #[Override]
    public function unit(): string {
        return '';
    }

    #[Override]
    public function help(): string {
        return 'AIquila health checks (1 = passing, 0 = warning or error).';
    }

    #[Override]
    public function metrics(): Generator {
        foreach ($this->health->forScrape() as $id => $passing) {
            yield new Metric($passing ? 1 : 0, ['check' => $id]);
        }
    }
}
