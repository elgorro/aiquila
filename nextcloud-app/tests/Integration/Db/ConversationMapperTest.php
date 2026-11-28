<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Db;

use OCA\AIquila\Db\Conversation;
use OCA\AIquila\Db\ConversationMapper;
use OCA\AIquila\Db\Message;
use OCA\AIquila\Db\MessageFile;
use OCA\AIquila\Db\MessageFileMapper;
use OCA\AIquila\Db\MessageMapper;
use OCA\AIquila\Tests\Integration\IntegrationTestCase;
use OCP\AppFramework\Db\DoesNotExistException;

final class ConversationMapperTest extends IntegrationTestCase {
    private ConversationMapper $conversations;
    private MessageMapper $messages;
    private MessageFileMapper $files;

    protected function setUp(): void {
        parent::setUp();
        $this->conversations = $this->service(ConversationMapper::class);
        $this->messages = $this->service(MessageMapper::class);
        $this->files = $this->service(MessageFileMapper::class);
    }

    private function conversation(array $fields = []): Conversation {
        return $this->insert($this->conversations, Conversation::class, $fields + [
            'userId' => $this->user,
            'model' => 'model-a',
            'createdAt' => 1000,
            'updatedAt' => 1000,
        ]);
    }

    private function message(Conversation $c, array $fields = []): Message {
        return $this->insert($this->messages, Message::class, $fields + [
            'conversationId' => $c->getId(),
            'role' => 'user',
            'content' => 'hello',
            'createdAt' => 1000,
        ]);
    }

    public function testInsertRoundTripsEveryColumn(): void {
        $c = $this->conversation([
            'title' => 'T',
            'provider' => 'anthropic',
            'projectId' => 7,
            'effort' => 'high',
            'thinking' => true,
            'thinkingBudget' => 2048,
            'speedFast' => false,
            'toolState' => '{"a":1}',
        ]);

        $row = $this->conversations->findByIdAndUser($c->getId(), $this->user);
        $this->assertSame('T', $row->getTitle());
        $this->assertSame('anthropic', $row->getProvider());
        $this->assertSame(7, $row->getProjectId());
        $this->assertSame('high', $row->getEffort());
        $this->assertTrue($row->getThinking());
        $this->assertSame(2048, $row->getThinkingBudget());
        $this->assertFalse($row->getSpeedFast());
        $this->assertSame('{"a":1}', $row->getToolState());
        $this->assertSame(0, $row->getToolStateVersion());
        $this->assertSame($c->getId(), $this->conversations->findById($c->getId())->getId());
    }

    public function testFindByIdAndUserRejectsAnotherUser(): void {
        $c = $this->conversation();
        $this->expectException(DoesNotExistException::class);
        $this->conversations->findByIdAndUser($c->getId(), $this->user . '-other');
    }

    public function testFindAllByUserNewestUpdateFirst(): void {
        $old = $this->conversation(['updatedAt' => 1000]);
        $new = $this->conversation(['updatedAt' => 2000]);
        $this->conversation(['userId' => $this->user . '-other']);

        $this->assertSame([$new->getId(), $old->getId()], self::ids($this->conversations->findAllByUser($this->user)));
    }

    public function testCountAllAndFindAllSeeNewRows(): void {
        $before = $this->conversations->countAll();
        $c = $this->conversation();
        $this->assertSame($before + 1, $this->conversations->countAll());
        $this->assertContains($c->getId(), self::ids($this->conversations->findAll()));
    }

    public function testDeleteAllByUser(): void {
        $this->conversation();
        $keep = $this->conversation(['userId' => $this->user . '-other']);

        $this->conversations->deleteAllByUser($this->user);

        $this->assertSame([], $this->conversations->findAllByUser($this->user));
        $this->assertSame([$keep->getId()], self::ids($this->conversations->findAllByUser($this->user . '-other')));
    }

    public function testClearProject(): void {
        $in = $this->conversation(['projectId' => 99_000_001]);
        $out = $this->conversation(['projectId' => 99_000_002]);

        $this->conversations->clearProject(99_000_001);

        $this->assertNull($this->conversations->findById($in->getId())->getProjectId());
        $this->assertSame(99_000_002, $this->conversations->findById($out->getId())->getProjectId());
    }

    public function testSetTitleIfUntitledOnlyFillsEmptyTitles(): void {
        $null = $this->conversation(['title' => null]);
        $empty = $this->conversation(['title' => '']);
        $named = $this->conversation(['title' => 'Kept']);

        $this->assertTrue($this->conversations->setTitleIfUntitled($null->getId(), 'A'));
        $this->assertTrue($this->conversations->setTitleIfUntitled($empty->getId(), 'B'));
        $this->assertFalse($this->conversations->setTitleIfUntitled($named->getId(), 'C'));

        $this->assertSame('A', $this->conversations->findById($null->getId())->getTitle());
        $this->assertSame('B', $this->conversations->findById($empty->getId())->getTitle());
        $this->assertSame('Kept', $this->conversations->findById($named->getId())->getTitle());
    }

    public function testSwapToolStateIsACompareAndSwap(): void {
        $c = $this->conversation();
        $stale = $this->conversations->findById($c->getId());

        $this->assertTrue($this->conversations->swapToolState($c, '{"v":1}'));
        $this->assertSame(1, $c->getToolStateVersion());

        // A writer holding the old version loses.
        $this->assertFalse($this->conversations->swapToolState($stale, '{"v":"stale"}'));

        $this->conversations->reloadToolState($stale);
        $this->assertSame('{"v":1}', $stale->getToolState());
        $this->assertSame(1, $stale->getToolStateVersion());

        $this->assertTrue($this->conversations->swapToolState($stale, null));
        $this->assertNull($this->conversations->findById($c->getId())->getToolState());
    }

    public function testMessagesRoundTripAndOrder(): void {
        $c = $this->conversation();
        $first = $this->message($c, [
            'createdAt' => 1000,
            'inputTokens' => 1, 'outputTokens' => 2, 'cacheCreationTokens' => 3, 'cacheReadTokens' => 4,
            'latencyMs' => 5, 'citations' => '[]', 'documents' => '[]', 'thinkingSummary' => 's', 'toolTrace' => '[]',
        ]);
        $sameTime = $this->message($c, ['createdAt' => 1000, 'role' => 'assistant']);
        $system = $this->message($c, ['createdAt' => 500, 'role' => 'system', 'content' => 'sys-old']);
        $system2 = $this->message($c, ['createdAt' => 1500, 'role' => 'system', 'content' => 'sys-new']);

        $this->assertSame([$first->getId(), $sameTime->getId()], self::ids($this->messages->findByConversation($c->getId())));
        $this->assertSame(
            [$system->getId(), $first->getId(), $sameTime->getId(), $system2->getId()],
            self::ids($this->messages->findByConversation($c->getId(), true)),
        );
        $this->assertSame($system2->getId(), $this->messages->findLatestSystem($c->getId())?->getId());

        $row = $this->messages->findByConversation($c->getId())[0];
        $this->assertSame(5, $row->getLatencyMs());
        $this->assertSame('s', $row->getThinkingSummary());
        $this->assertSame(4, $row->getCacheReadTokens());

        $this->messages->deleteByConversation($c->getId());
        $this->assertSame([], $this->messages->findByConversation($c->getId(), true));
        $this->assertNull($this->messages->findLatestSystem($c->getId()));
    }

    public function testSearchIsScopedCaseInsensitiveAndPaged(): void {
        $mine = $this->conversation();
        $theirs = $this->conversation(['userId' => $this->user . '-other']);
        $needle = 'Needle' . bin2hex(random_bytes(3));
        $a = $this->message($mine, ['content' => "find the $needle here", 'createdAt' => 1000]);
        $b = $this->message($mine, ['content' => strtolower($needle) . ' again', 'createdAt' => 2000]);
        $this->message($mine, ['content' => "$needle in system", 'role' => 'system']);
        $this->message($theirs, ['content' => "$needle elsewhere"]);
        // LIKE wildcards in the query are literal.
        $this->message($mine, ['content' => 'percent 100% literal']);

        $this->assertSame([$b->getId(), $a->getId()], self::ids($this->messages->search($this->user, strtoupper($needle), 10, 0)));
        $this->assertSame([$a->getId()], self::ids($this->messages->search($this->user, $needle, 10, $b->getId())));
        $this->assertSame([$b->getId()], self::ids($this->messages->search($this->user, $needle, 1, 0)));
        $this->assertSame([], $this->messages->search($this->user, $needle . '%', 10, 0));
    }

    public function testMessageFiles(): void {
        $m = $this->message($this->conversation());
        $f1 = $this->insert($this->files, MessageFile::class, [
            'messageId' => $m->getId(), 'filePath' => '/a.txt', 'fileName' => 'a.txt', 'mimeType' => 'text/plain', 'createdAt' => 2,
        ]);
        $f2 = $this->insert($this->files, MessageFile::class, [
            'messageId' => $m->getId(), 'filePath' => '/b.txt', 'fileName' => 'b.txt', 'createdAt' => 1,
        ]);

        $found = $this->files->findByMessage($m->getId());
        $this->assertSame([$f2->getId(), $f1->getId()], self::ids($found));
        $this->assertSame('text/plain', $found[1]->getMimeType());
        $this->assertNull($found[0]->getMimeType());

        $this->files->deleteByMessage($m->getId());
        $this->assertSame([], $this->files->findByMessage($m->getId()));
    }

    public function testUpdatePersistsChangedFields(): void {
        $c = $this->conversation(['title' => 'before']);
        $c->setTitle('after');
        $c->setUpdatedAt(5000);
        $this->conversations->update($c);

        $row = $this->conversations->findById($c->getId());
        $this->assertSame('after', $row->getTitle());
        $this->assertSame(5000, $row->getUpdatedAt());
    }
}
