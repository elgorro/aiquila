<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Db;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Counters of the task duration histogram: one row per task type, status and
 * bucket. A task is counted in the one bucket it falls into;
 * TaskDurationService adds the buckets up for the export.
 */
class TaskDurationCounters {
    private const TABLE = 'aiquila_task_durations';

    /** `bucket` of a task longer than every bound. */
    public const OVERFLOW = 0;

    public function __construct(
        private readonly IDBConnection $db,
    ) {
    }

    /** Count one task. Safe against other workers counting at the same time. */
    public function add(string $taskType, string $status, int $bucket, int $seconds): void {
        if ($this->increment($taskType, $status, $bucket, $seconds)) {
            return;
        }
        // The first task in this bucket.
        $qb = $this->db->getQueryBuilder();
        $qb->insert(self::TABLE)->values([
            'task_type' => $qb->createNamedParameter($taskType, IQueryBuilder::PARAM_STR),
            'status' => $qb->createNamedParameter($status, IQueryBuilder::PARAM_STR),
            'bucket' => $qb->createNamedParameter($bucket, IQueryBuilder::PARAM_INT),
            'observations' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
            'sum_seconds' => $qb->createNamedParameter($seconds, IQueryBuilder::PARAM_INT),
        ]);
        try {
            $qb->executeStatement();
        } catch (Exception $e) {
            if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                throw $e;
            }
            // Another worker created the row first.
            $this->increment($taskType, $status, $bucket, $seconds);
        }
    }

    private function increment(string $taskType, string $status, int $bucket, int $seconds): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::TABLE)
            ->set('observations', $qb->func()->add('observations', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
            ->set('sum_seconds', $qb->func()->add('sum_seconds', $qb->createNamedParameter($seconds, IQueryBuilder::PARAM_INT)))
            ->where($qb->expr()->eq('task_type', $qb->createNamedParameter($taskType, IQueryBuilder::PARAM_STR)))
            ->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status, IQueryBuilder::PARAM_STR)))
            ->andWhere($qb->expr()->eq('bucket', $qb->createNamedParameter($bucket, IQueryBuilder::PARAM_INT)));
        return $qb->executeStatement() > 0;
    }

    /**
     * @return list<array{task_type: string, status: string, bucket: int, observations: int, sum_seconds: int}>
     */
    public function findAll(): array {
        $qb = $this->db->getQueryBuilder();
        $qb->select('task_type', 'status', 'bucket', 'observations', 'sum_seconds')
            ->from(self::TABLE)
            ->orderBy('task_type')
            ->addOrderBy('status')
            ->addOrderBy('bucket');
        $result = $qb->executeQuery();
        $rows = [];
        while ($row = $result->fetch()) {
            $rows[] = [
                'task_type' => (string)$row['task_type'],
                'status' => (string)$row['status'],
                'bucket' => (int)$row['bucket'],
                'observations' => (int)$row['observations'],
                'sum_seconds' => (int)$row['sum_seconds'],
            ];
        }
        $result->closeCursor();
        return $rows;
    }
}
