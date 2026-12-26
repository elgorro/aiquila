<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\BackgroundJob;

use OCA\AIquila\Service\HealthCheckService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Runs the health checks every five minutes, for CheckStatusExporter. */
class HealthCheckJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private readonly HealthCheckService $health,
    ) {
        parent::__construct($time);
        $this->setInterval(300);
    }

    protected function run($argument): void {
        $this->health->refresh();
    }
}
