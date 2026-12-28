<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends ChangeTrackingMapper<McpServerCheck>
 */
class McpServerCheckMapper extends ChangeTrackingMapper {
    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'aiquila_mcp_checks', McpServerCheck::class);
    }

    public function findByServer(int $serverId): ?McpServerCheck {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from($this->getTableName())
            ->where($qb->expr()->eq('server_id', $qb->createNamedParameter($serverId, IQueryBuilder::PARAM_INT)));
        return $this->findEntities($qb)[0] ?? null;
    }

    /** @return array<int, McpServerCheck> by server ID */
    public function findAllByServer(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($this->getTableName());
        $checks = [];
        foreach ($this->findEntities($qb) as $check) {
            $checks[$check->getServerId()] = $check;
        }
        return $checks;
    }

    /** Note a check at $now. The start of the state moves only when the state changed. */
    public function record(int $serverId, bool $stateChanged, int $now): void {
        $qb = $this->db->getQueryBuilder();
        $qb->update($this->getTableName())
            ->set('last_checked_at', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('server_id', $qb->createNamedParameter($serverId, IQueryBuilder::PARAM_INT)));
        if ($stateChanged) {
            $qb->set('status_since', $qb->createNamedParameter($now, IQueryBuilder::PARAM_INT));
        }
        if ($qb->executeStatement() === 0) {
            // No row yet. MySQL also reports 0 for unchanged values: then this does nothing.
            $this->db->insertIgnoreConflict($this->getTableName(), [
                'server_id' => $serverId,
                'status_since' => $now,
                'last_checked_at' => $now,
            ]);
        }
    }

    public function forget(int $serverId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete($this->getTableName())
            ->where($qb->expr()->eq('server_id', $qb->createNamedParameter($serverId, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
    }
}
