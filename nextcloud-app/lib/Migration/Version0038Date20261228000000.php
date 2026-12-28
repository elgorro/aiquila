<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Adds when an MCP server's state started and when it was last checked, and
 * moves the stored states to the values of McpServerState.
 *
 * `error` said nothing about the cause, so it becomes "not checked yet"; the
 * next run of McpHealthJob finds out.
 */
class Version0038Date20261228000000 extends SimpleMigrationStep {
    public function __construct(
        private readonly IDBConnection $db,
    ) {
    }

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        if (!$schema->hasTable('aiquila_mcp_servers')) {
            return null;
        }

        $table = $schema->getTable('aiquila_mcp_servers');
        $changed = false;
        foreach (['status_since', 'last_checked_at'] as $column) {
            if (!$table->hasColumn($column)) {
                $table->addColumn($column, Types::BIGINT, ['notnull' => false]);
                $changed = true;
            }
        }
        return $changed ? $schema : null;
    }

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        foreach (['auth_expired' => 'auth_required', 'error' => null] as $old => $new) {
            $qb = $this->db->getQueryBuilder();
            $qb->update('aiquila_mcp_servers')
                ->set('last_status', $qb->createNamedParameter($new))
                ->where($qb->expr()->eq('last_status', $qb->createNamedParameter($old)))
                ->executeStatement();
        }
    }
}
