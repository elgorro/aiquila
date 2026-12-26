<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCP\TaskProcessing\IManager;
use OCP\TaskProcessing\IProvider;

/**
 * What Nextcloud's TaskProcessing knows of AIquila: the providers it accepted,
 * and which of their task types it offers to apps such as Assistant.
 */
class TaskTypeRegistration {
    private const PROVIDER_PREFIX = 'aiquila:';

    public function __construct(
        private IManager $taskManager,
    ) {
    }

    /** @return list<IProvider> */
    public function providers(): array {
        return array_values(array_filter(
            $this->taskManager->getProviders(),
            static fn (IProvider $p): bool => str_starts_with($p->getId(), self::PROVIDER_PREFIX),
        ));
    }

    /**
     * Task types that have an AIquila provider and that an admin has not disabled.
     *
     * @param list<IProvider> $providers as returned by providers()
     * @return list<string>
     */
    public function exposedTypes(array $providers): array {
        $ours = array_map(static fn (IProvider $p): string => $p->getTaskTypeId(), $providers);
        return array_values(array_intersect(array_keys($this->taskManager->getAvailableTaskTypes()), $ours));
    }
}
