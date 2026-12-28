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
 * Adds `aiquila_mcp_checks`, when an MCP server's state started and when it was
 * last checked, and moves the stored states to the values of McpServerState.
 * McpServerMapper says why the times are not columns of `aiquila_mcp_servers`.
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
        if ($schema->hasTable('aiquila_mcp_checks')) {
            return null;
        }

        $table = $schema->createTable('aiquila_mcp_checks');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('server_id', Types::BIGINT, ['notnull' => true]);
        $table->addColumn('status_since', Types::BIGINT, ['notnull' => false]);
        $table->addColumn('last_checked_at', Types::BIGINT, ['notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['server_id'], 'aiquila_mcpchk_server');
        return $schema;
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
