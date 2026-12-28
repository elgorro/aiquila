<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Db;

use OCP\AppFramework\Db\Entity;

/**
 * When the state of an MCP server started and when it was last checked. The
 * state itself is `last_status` on McpServer.
 *
 * Kept apart from McpServer on purpose. After an update on the command line
 * the web server re-reads each PHP file up to opcache.revalidate_freq seconds
 * late, so old and new files mix for a while. A new column makes the old
 * McpServer fail on every row, and a new method on it is missing there.
 *
 * @method int getServerId()
 * @method void setServerId(int $serverId)
 * @method int getStatusSince()
 * @method void setStatusSince(int $statusSince)
 * @method int getLastCheckedAt()
 * @method void setLastCheckedAt(int $lastCheckedAt)
 */
class McpServerCheck extends Entity {
    use InsertsFullRow;

    protected int $serverId = 0;
    protected int $statusSince = 0;
    protected int $lastCheckedAt = 0;

    public function __construct() {
        $this->addType('serverId', 'integer');
        $this->addType('statusSince', 'integer');
        $this->addType('lastCheckedAt', 'integer');
        $this->markFieldsForInsert();
    }
}
