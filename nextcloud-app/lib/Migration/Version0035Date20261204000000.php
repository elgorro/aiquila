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
 * Adds `aiquila_messages.reasoning_content`.
 *
 * DeepSeek in thinking mode answers 400 to a request with tools unless every
 * earlier assistant turn carries its `reasoning_content`
 * (https://api-docs.deepseek.com/guides/thinking_mode). The column keeps the
 * reasoning behind an assistant answer, server-side only, so later turns can
 * send it back; the reasoning of the tool-call turns before the answer lives
 * in `tool_trace` (Service\ToolTrace).
 *
 * Nullable: answers from other providers, answers without thinking, and every
 * existing message have none.
 */
class Version0035Date20261204000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();

        if (!$schema->hasTable('aiquila_messages')) {
            return null;
        }

        $table = $schema->getTable('aiquila_messages');
        if ($table->hasColumn('reasoning_content')) {
            return null;
        }

        $table->addColumn('reasoning_content', Types::TEXT, [
            'notnull' => false,
        ]);
        return $schema;
    }
}
