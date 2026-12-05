<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Indexes `aiquila_usage_stats.conversation_id`.
 *
 * The conversation statistics (`/stats` in the chat) read one conversation's
 * rows. Without the index that query walks every row of the user.
 */
class Version0036Date20261205000000 extends SimpleMigrationStep {
    public const INDEX = 'aiquila_usage_conv_idx';

    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();

        if (!$schema->hasTable('aiquila_usage_stats')) {
            return null;
        }

        $table = $schema->getTable('aiquila_usage_stats');
        if ($table->hasIndex(self::INDEX)) {
            return null;
        }

        $table->addIndex(['conversation_id'], self::INDEX);
        return $schema;
    }
}
