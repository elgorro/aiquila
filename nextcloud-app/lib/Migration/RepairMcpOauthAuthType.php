<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Migration;

use OCA\AIquila\Db\McpServerMapper;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;

/**
 * Renames the MCP server auth type `oauth` to `oauth2`.
 *
 * `occ aiquila:mcp:add --auth=oauth` used to save `oauth`, which nothing else
 * in the app knows, so such a server could never sign in. A bearer token
 * saved along with it is dropped, as the admin settings do for OAuth servers.
 */
class RepairMcpOauthAuthType implements IRepairStep {
    public function __construct(
        private McpServerMapper $mapper,
        private LoggerInterface $logger,
    ) {
    }

    public function getName(): string {
        return 'Correct the auth type of OAuth MCP servers added with occ';
    }

    public function run(IOutput $output): void {
        try {
            foreach ($this->mapper->findAll() as $server) {
                if ($server->getAuthType() !== 'oauth') {
                    continue;
                }
                $server->setAuthType('oauth2');
                $server->setAuthToken(null);
                $server->setUpdatedAt(time());
                $this->mapper->update($server);
                $output->info(sprintf(
                    'MCP server "%s" now uses OAuth 2.0. Sign in to it in the AIquila admin settings.',
                    $server->getDisplayName()
                ));
            }
        } catch (\Throwable $e) {
            $this->logger->warning('AIquila: correcting the auth type of MCP servers failed', ['exception' => $e]);
            $output->warning('Could not correct the auth type of MCP servers: ' . $e->getMessage());
        }
    }
}
