<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\BackgroundJob;

use OCA\AIquila\Service\McpHealthService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Updates the state of every enabled MCP server every five minutes. Unlike
 * HealthCheckJob it always runs: the state is shown in Nextcloud itself.
 */
class McpHealthJob extends TimedJob {
    public function __construct(
        ITimeFactory $time,
        private readonly McpHealthService $health,
    ) {
        parent::__construct($time);
        $this->setInterval(300);
        $this->setAllowParallelRuns(false);
    }

    protected function run($argument): void {
        $this->health->refresh();
    }
}
