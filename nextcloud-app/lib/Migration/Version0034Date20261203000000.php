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
 * Adds `aiquila_usage_stats.service_tier` and `.speed`.
 *
 * Both change what a request costs: the Batch API bills half the standard
 * rates, and fast mode bills the model's fast-mode rates. UsageStatService
 * stores what the provider reported ('batch', 'standard', 'priority';
 * 'fast', 'standard'). Earlier rows and providers that report neither keep
 * NULL, which UsageCost prices at the standard rates.
 */
class Version0034Date20261203000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();

        if (!$schema->hasTable('aiquila_usage_stats')) {
            return null;
        }

        $table = $schema->getTable('aiquila_usage_stats');
        $changed = false;
        foreach (['service_tier', 'speed'] as $column) {
            if (!$table->hasColumn($column)) {
                $table->addColumn($column, Types::STRING, [
                    'notnull' => false,
                    'length' => 16,
                ]);
                $changed = true;
            }
        }

        return $changed ? $schema : null;
    }
}
