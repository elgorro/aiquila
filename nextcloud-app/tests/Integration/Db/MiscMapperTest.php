<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Db;

use OCA\AIquila\Db\FileUpload;
use OCA\AIquila\Db\FileUploadMapper;
use OCA\AIquila\Db\McpServer;
use OCA\AIquila\Db\McpServerMapper;
use OCA\AIquila\Db\ProviderAccessRule;
use OCA\AIquila\Db\ProviderAccessRuleMapper;
use OCA\AIquila\Db\TalkMessage;
use OCA\AIquila\Db\TalkMessageMapper;
use OCA\AIquila\Service\McpServerState;
use OCA\AIquila\Tests\Integration\IntegrationTestCase;

/** File uploads, MCP servers, provider access rules and the Talk buffer. */
final class MiscMapperTest extends IntegrationTestCase {
    public function testFileUploads(): void {
        $mapper = $this->service(FileUploadMapper::class);
        $make = fn (array $f) => $this->insert($mapper, FileUpload::class, $f + [
            'userId' => $this->user, 'sha256' => hash('sha256', $this->user), 'anthropicFileId' => 'file_' . $this->user, 'uploadedAt' => 1,
        ]);
        $legacy = $make(['uploadedAt' => 10]);
        $expired = $make(['sha256' => str_repeat('a', 64), 'anthropicFileId' => 'f2-' . $this->user, 'uploadedAt' => 20, 'expiresAt' => 50]);
        $live = $make(['sha256' => str_repeat('b', 64), 'anthropicFileId' => 'f3-' . $this->user, 'uploadedAt' => 30, 'expiresAt' => 500]);

        $this->assertSame($legacy->getId(), $mapper->findByHash($this->user, hash('sha256', $this->user))?->getId());
        $this->assertNull($mapper->findByHash($this->user . '-other', hash('sha256', $this->user)));

        $mine = [$legacy->getId(), $expired->getId(), $live->getId()];
        $legacyOnly = array_values(array_intersect(self::ids($mapper->findToDelete(15, false, 1000)), $mine));
        $this->assertSame([$legacy->getId()], $legacyOnly);
        $all = array_values(array_intersect(self::ids($mapper->findToDelete(0, true, 100000)), $mine));
        $this->assertSame($mine, $all);

        $this->assertGreaterThanOrEqual(1, $mapper->deleteExpired(100));
        $this->assertNotContains($expired->getId(), self::ids($mapper->findToDelete(0, true, 100000)));

        $this->assertSame(1, $mapper->deleteByFileId('f3-' . $this->user));
        $this->assertSame(0, $mapper->deleteByFileId('f3-' . $this->user));
    }

    public function testMcpServers(): void {
        $mapper = $this->service(McpServerMapper::class);
        $make = fn (array $f) => $this->insert($mapper, McpServer::class, $f + [
            'displayName' => 'srv', 'url' => 'https://mcp.example/' . $this->user, 'createdAt' => 1, 'updatedAt' => 1,
        ]);
        $b = $make(['displayName' => $this->user . '-b', 'oauthState' => 'state-' . $this->user, 'oauthFlowIssRequired' => true, 'oauthScope' => 'mcp:tools']);
        $a = $make(['displayName' => $this->user . '-a', 'isEnabled' => false]);

        $row = $mapper->findByOauthState('state-' . $this->user);
        $this->assertSame($b->getId(), $row->getId());
        $this->assertTrue($row->getOauthFlowIssRequired());
        $this->assertSame('mcp:tools', $row->getOauthScope());
        $this->assertSame($a->getId(), $mapper->findById($a->getId())->getId());

        $all = array_values(array_intersect(self::ids($mapper->findAll()), [$a->getId(), $b->getId()]));
        $this->assertSame([$a->getId(), $b->getId()], $all);
        $enabled = self::ids($mapper->findAllEnabled());
        $this->assertContains($b->getId(), $enabled);
        $this->assertNotContains($a->getId(), $enabled);

        // The times of the state are in a table of their own.
        $times = function () use ($mapper, $b): array {
            $server = $mapper->findById($b->getId());
            return [$server->getLastStatus(), $server->getStatusSince(), $server->getLastCheckedAt()];
        };
        $this->assertSame([null, null, null], $times());
        McpServerState::apply($b, McpServerState::OK, null, 100);
        $mapper->update($b);
        $this->assertSame(['ok', 100, 100], $times());
        $stored = $mapper->findById($b->getId());
        McpServerState::apply($stored, McpServerState::OK, null, 400);
        $mapper->update($stored);
        $this->assertSame(['ok', 100, 400], $times(), 'only the times changed');
        $this->assertNull($mapper->findById($a->getId())->getLastCheckedAt(), 'another server is untouched');
        McpServerState::reset($stored);
        $mapper->update($stored);
        $this->assertSame([null, null, null], $times());

        $mapper->delete($stored);
        $qb = \OCP\Server::get(\OCP\IDBConnection::class)->getQueryBuilder();
        $left = $qb->select('id')->from('aiquila_mcp_checks')
            ->where($qb->expr()->eq('server_id', $qb->createNamedParameter($b->getId())))->executeQuery();
        $this->assertFalse($left->fetchOne());
        $left->closeCursor();
    }

    public function testProviderAccessRules(): void {
        $mapper = $this->service(ProviderAccessRuleMapper::class);
        $provider = 'prov-' . $this->user;

        $mapper->replaceList($provider, ProviderAccessRule::RULE_ALLOW, ProviderAccessRule::PRINCIPAL_GROUP, ['g1', 'g2', 'g1', '']);
        $mapper->replaceList($provider, ProviderAccessRule::RULE_BLOCK, ProviderAccessRule::PRINCIPAL_USER, [$this->user]);
        $this->assertCount(3, $mapper->findByProvider($provider));

        // Replacing one list leaves the others alone.
        $mapper->replaceList($provider, ProviderAccessRule::RULE_ALLOW, ProviderAccessRule::PRINCIPAL_GROUP, ['g3']);
        $rules = $mapper->findByProvider($provider);
        $this->assertEqualsCanonicalizing(['g3', $this->user], array_map(static fn ($r) => $r->getPrincipalId(), $rules));
        $this->assertGreaterThanOrEqual(2, count($mapper->findAll()));

        $mapper->deleteByPrincipal(ProviderAccessRule::PRINCIPAL_USER, $this->user);
        $this->assertSame(['g3'], array_map(static fn ($r) => $r->getPrincipalId(), $mapper->findByProvider($provider)));
    }

    public function testTalkMessageBuffer(): void {
        $mapper = $this->service(TalkMessageMapper::class);
        $room = 'room-' . $this->user;
        $ids = [];
        for ($i = 1; $i <= 5; $i++) {
            $ids[] = $this->insert($mapper, TalkMessage::class, [
                'roomToken' => $room, 'messageId' => $i, 'actorName' => 'a', 'fromBot' => $i % 2 === 0, 'content' => "m$i", 'createdAt' => $i,
            ])->getId();
        }

        $recent = $mapper->findRecent($room, 3);
        $this->assertSame(array_slice($ids, 2), self::ids($recent), 'oldest first');
        $this->assertTrue($recent[1]->getFromBot());

        $mapper->prune($room, 2);
        $this->assertSame(array_slice($ids, 3), self::ids($mapper->findRecent($room, 10)));

        // Fewer rows than `keep`: nothing to prune.
        $mapper->prune($room, 10);
        $this->assertCount(2, $mapper->findRecent($room, 10));

        $mapper->deleteAll();
        $this->assertSame([], $mapper->findRecent($room, 10));
    }
}
