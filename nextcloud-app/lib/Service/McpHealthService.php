<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerCheckMapper;
use OCA\AIquila\Db\McpServerMapper;
use OCP\AppFramework\Utility\ITimeFactory;

/** The state of the instance's MCP servers, one by one and overall. */
class McpHealthService {
    /** A state older than this is measured again before it is reported: background jobs are not running. */
    public const MAX_AGE = 900;

    public function __construct(
        private McpServerMapper $mapper,
        private McpServerCheckMapper $checks,
        private McpClientService $client,
        private ITimeFactory $time,
    ) {
    }

    /** Check every enabled server now. */
    public function refresh(): void {
        foreach ($this->mapper->findAllEnabled() as $server) {
            $this->client->probe($server);
        }
    }

    /**
     * The stored states. A server that was never checked, or not lately, is
     * checked first.
     *
     * @return array{state: string, servers: list<array{name: string, state: string}>}
     */
    public function overview(): array {
        $oldest = $this->time->getTime() - self::MAX_AGE;
        $checks = $this->checks->findAllByServer();
        $servers = array_map(function (McpServer $server) use ($oldest, $checks): array {
            $checkedAt = ($checks[$server->getId()] ?? null)?->getLastCheckedAt() ?? 0;
            if ($server->getLastStatus() === null || $checkedAt < $oldest) {
                $this->client->probe($server);
            }
            return [
                'name' => $server->getDisplayName(),
                'state' => $server->getLastStatus() ?? McpServerState::DEGRADED,
            ];
        }, $this->mapper->findAllEnabled());

        return ['state' => McpServerState::worst(array_column($servers, 'state')), 'servers' => $servers];
    }
}
