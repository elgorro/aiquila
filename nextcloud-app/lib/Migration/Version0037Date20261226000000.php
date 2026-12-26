<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds `aiquila_task_durations`, the counters behind the task duration
 * histogram: one row per task type, status and bucket.
 *
 * Kept apart from the runs and tasks themselves because both get deleted
 * (runs with their coworker, tasks by Nextcloud's cleanup), and a Prometheus
 * counter must not go down. Holds no user data.
 */
class Version0037Date20261226000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();

        if ($schema->hasTable('aiquila_task_durations')) {
            return null;
        }

        $table = $schema->createTable('aiquila_task_durations');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('task_type', Types::STRING, ['notnull' => true, 'length' => 100]);
        $table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
        // Upper bound of the bucket in seconds; 0 = above every bound.
        $table->addColumn('bucket', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('observations', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('sum_seconds', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['task_type', 'status', 'bucket'], 'aiquila_taskdur_uniq');
        return $schema;
    }
}
