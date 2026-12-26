<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Listener;

use OCP\TaskProcessing\Task;

/**
 * Tells AIquila's own TaskProcessing tasks from other apps'. Using classes must
 * inject OCP\TaskProcessing\IManager as $taskProcessingManager.
 */
trait AiquilaTaskTrait {

    /**
     * OCP\TaskProcessing\Task exposes no provider id, so the provider is resolved
     * through the manager. Note getPreferredProvider() answers "who would run
     * this task type now", not "who ran this task": the admin preference is
     * cached for a few minutes, so a change between scheduling and completion
     * can misattribute. Best approximation available; for aiquila's synchronous
     * providers the event fires in-process right after the preferred provider
     * ran, so it is accurate in practice.
     */
    private function isAiquilaTask(Task $task): bool {
        try {
            $provider = $this->taskProcessingManager->getPreferredProvider($task->getTaskTypeId());
        } catch (\OCP\TaskProcessing\Exception\Exception) {
            // No provider for this task type -> not ours. Unexpected throwables
            // propagate to handle(), which logs rather than hides them.
            return false;
        }

        return str_starts_with($provider->getId(), 'aiquila:');
    }
}
