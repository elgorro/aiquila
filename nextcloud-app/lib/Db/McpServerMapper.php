<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\Entity;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * When a server's state started and was last checked is in a table of its own,
 * `aiquila_mcp_checks`. After an update on the command line the web server can
 * run the old code for a while (opcache.revalidate_freq), and an Entity
 * refuses a row with a column it does not know. This mapper joins the two
 * times on reading and stores them with the server.
 *
 * @template-extends ChangeTrackingMapper<McpServer>
 */
class McpServerMapper extends ChangeTrackingMapper {
    private const CHECKS_TABLE = 'aiquila_mcp_checks';

    public function __construct(IDBConnection $db) {
        parent::__construct($db, 'aiquila_mcp_servers', McpServer::class);
    }

    /**
     * @throws DoesNotExistException
     */
    public function findById(int $id): McpServer {
        $qb = $this->db->getQueryBuilder();
        $this->selectServers($qb)
            ->where($qb->expr()->eq('s.id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));

        return $this->findEntity($qb);
    }

    /**
     * The server whose authorization flow is waiting for this `state`.
     *
     * @throws DoesNotExistException
     */
    public function findByOauthState(string $state): McpServer {
        $qb = $this->db->getQueryBuilder();
        $this->selectServers($qb)
            ->where($qb->expr()->eq('s.oauth_state', $qb->createNamedParameter($state)));

        return $this->findEntity($qb);
    }

    /**
     * @return list<McpServer>
     */
    public function findAll(): array {
        $qb = $this->db->getQueryBuilder();
        $this->selectServers($qb)
            ->orderBy('s.display_name', 'ASC');

        return $this->findEntities($qb);
    }

    /**
     * @return list<McpServer>
     */
    public function findAllEnabled(): array {
        $qb = $this->db->getQueryBuilder();
        $this->selectServers($qb)
            ->where($qb->expr()->eq('s.is_enabled', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->orderBy('s.display_name', 'ASC');

        return $this->findEntities($qb);
    }

    private function selectServers(IQueryBuilder $qb): IQueryBuilder {
        return $qb->select('s.*', 'c.status_since', 'c.last_checked_at')
            ->from($this->getTableName(), 's')
            ->leftJoin('s', self::CHECKS_TABLE, 'c', $qb->expr()->eq('c.server_id', 's.id'));
    }

    protected function mapRowToEntity(array $row): Entity {
        ['status_since' => $since, 'last_checked_at' => $checkedAt] = $row;
        unset($row['status_since'], $row['last_checked_at']);
        $server = parent::mapRowToEntity($row);
        $server->setStatusSince($since === null ? null : (int)$since);
        $server->setLastCheckedAt($checkedAt === null ? null : (int)$checkedAt);
        $server->markCheckTimesStored();
        return $server;
    }

    /** @param McpServer $entity */
    public function update(Entity $entity): Entity {
        $saved = parent::update($entity);
        if ($saved->hasChangedCheckTimes()) {
            $this->storeCheckTimes($saved);
        }
        return $saved;
    }

    private function storeCheckTimes(McpServer $server): void {
        $since = $server->getStatusSince();
        $checkedAt = $server->getLastCheckedAt();
        $qb = $this->db->getQueryBuilder();
        $updated = $qb->update(self::CHECKS_TABLE)
            ->set('status_since', $qb->createNamedParameter($since, $since === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
            ->set('last_checked_at', $qb->createNamedParameter($checkedAt, $checkedAt === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT))
            ->where($qb->expr()->eq('server_id', $qb->createNamedParameter($server->getId(), IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        if ($updated === 0) {
            // No row yet. MySQL also reports 0 for unchanged values: then the insert does nothing.
            $this->db->insertIgnoreConflict(self::CHECKS_TABLE, [
                'server_id' => $server->getId(),
                'status_since' => $since,
                'last_checked_at' => $checkedAt,
            ]);
        }
        $server->markCheckTimesStored();
    }

    /** @param McpServer $entity */
    public function delete(Entity $entity): Entity {
        $id = $entity->getId();
        $deleted = parent::delete($entity);
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::CHECKS_TABLE)
            ->where($qb->expr()->eq('server_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
            ->executeStatement();
        return $deleted;
    }
}
