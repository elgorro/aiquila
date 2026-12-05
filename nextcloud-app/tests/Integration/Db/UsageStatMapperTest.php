<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Integration\Db;

use OCA\AIquila\Db\UsageStat;
use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\UsageExport\UsageExportFilter;
use OCA\AIquila\Tests\Integration\IntegrationTestCase;

/**
 * The usage table was the blind spot that hid a write-path bug while the
 * mapper was mocked: these run its SQL against the real schema.
 */
final class UsageStatMapperTest extends IntegrationTestCase {
    private UsageStatMapper $mapper;

    /** 2026-11-02 00:00:00 UTC, a Monday */
    private const MONDAY = 1793577600;

    protected function setUp(): void {
        parent::setUp();
        $this->mapper = $this->service(UsageStatMapper::class);
    }

    private function stat(array $fields): UsageStat {
        return $this->insert($this->mapper, UsageStat::class, $fields + [
            'userId' => $this->user,
            'model' => 'model-a',
            'provider' => 'anthropic',
            'requestType' => 'chat',
            'inputTokens' => 10,
            'outputTokens' => 5,
            'createdAt' => self::MONDAY,
        ]);
    }

    public function testInsertRoundTripsEveryColumn(): void {
        $saved = $this->stat([
            'conversationId' => 42,
            'cacheCreationTokens' => 7,
            'cacheReadTokens' => 3,
            'serviceTier' => 'batch',
            'speed' => 'fast',
        ]);

        $rows = $this->mapper->findByUser($this->user);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame($saved->getId(), $row->getId());
        $this->assertSame('model-a', $row->getModel());
        $this->assertSame('anthropic', $row->getProvider());
        $this->assertSame('chat', $row->getRequestType());
        $this->assertSame(10, $row->getInputTokens());
        $this->assertSame(5, $row->getOutputTokens());
        $this->assertSame(42, $row->getConversationId());
        $this->assertSame(7, $row->getCacheCreationTokens());
        $this->assertSame(3, $row->getCacheReadTokens());
        $this->assertSame('batch', $row->getServiceTier());
        $this->assertSame('fast', $row->getSpeed());
        $this->assertSame(self::MONDAY, $row->getCreatedAt());
    }

    public function testFindByUserOrdersNewestFirstAndPages(): void {
        $old = $this->stat(['createdAt' => self::MONDAY]);
        $new = $this->stat(['createdAt' => self::MONDAY + 60]);
        $this->stat(['userId' => $this->user . '-other']);

        $this->assertSame([$new->getId(), $old->getId()], self::ids($this->mapper->findByUser($this->user)));
        $this->assertSame([$old->getId()], self::ids($this->mapper->findByUser($this->user, 1, 1)));
        $this->assertSame(2, $this->mapper->countByUser($this->user));
    }

    public function testDeleteByUserRemovesOnlyThatUser(): void {
        $this->stat([]);
        $this->stat(['userId' => $this->user . '-other']);

        $this->mapper->deleteByUser($this->user);

        $this->assertSame(0, $this->mapper->countByUser($this->user));
        $this->assertSame(1, $this->mapper->countByUser($this->user . '-other'));
    }

    public function testSumForCostGroupsByModelTierAndSpeed(): void {
        $this->assertSame([], $this->mapper->sumForCost($this->user));

        $this->stat(['inputTokens' => 100, 'outputTokens' => 20, 'cacheCreationTokens' => 4]);
        $this->stat(['inputTokens' => 50, 'outputTokens' => 5, 'cacheReadTokens' => 9]);
        $this->stat(['inputTokens' => 1, 'outputTokens' => 1, 'serviceTier' => 'batch']);
        $this->stat(['inputTokens' => 2, 'outputTokens' => 2, 'speed' => 'fast']);
        $this->stat(['userId' => $this->user . '-other', 'inputTokens' => 1000]);

        $rows = $this->mapper->sumForCost($this->user);
        $this->assertCount(3, $rows);
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[($row['service_tier'] ?? '-') . '|' . ($row['speed'] ?? '-')] = $row;
        }
        $this->assertSame(
            ['model' => 'model-a', 'service_tier' => null, 'speed' => null, 'input_tokens' => 150, 'output_tokens' => 25, 'cache_creation_tokens' => 4, 'cache_read_tokens' => 9],
            $byKey['-|-'],
        );
        $this->assertSame(1, $byKey['batch|-']['input_tokens']);
        $this->assertSame(2, $byKey['-|fast']['input_tokens']);
    }

    public function testConversationRowsAreThatUsersChatRowsOldestFirst(): void {
        $first = $this->stat(['conversationId' => 42, 'inputTokens' => 1, 'cacheReadTokens' => 7, 'speed' => 'fast']);
        $second = $this->stat(['conversationId' => 42, 'inputTokens' => 2, 'model' => 'model-b', 'provider' => null]);
        $this->stat(['conversationId' => 42, 'requestType' => 'task']);
        $this->stat(['conversationId' => 43]);
        $this->stat(['conversationId' => 42, 'userId' => $this->user . '-other']);

        $rows = $this->mapper->findForConversation($this->user, 42);
        $this->assertSame([$first->getId(), $second->getId()], array_column($rows, 'id'));
        $this->assertSame(['id' => $first->getId(), 'created_at' => self::MONDAY, 'provider' => 'anthropic', 'model' => 'model-a',
            'service_tier' => null, 'speed' => 'fast', 'input_tokens' => 1, 'output_tokens' => 5,
            'cache_creation_tokens' => 0, 'cache_read_tokens' => 7], $rows[0]);
        $this->assertNull($rows[1]['provider']);
    }

    public function testSumForConversationGroupsByProviderModelTierAndSpeed(): void {
        $this->assertSame([], $this->mapper->sumForConversation($this->user, 42));

        $this->stat(['conversationId' => 42, 'inputTokens' => 100, 'cacheCreationTokens' => 4]);
        $this->stat(['conversationId' => 42, 'inputTokens' => 50, 'cacheReadTokens' => 9]);
        $this->stat(['conversationId' => 42, 'inputTokens' => 1, 'provider' => 'bedrock']);
        $this->stat(['conversationId' => 42, 'inputTokens' => 2, 'speed' => 'fast']);
        $this->stat(['conversationId' => 42, 'inputTokens' => 1000, 'requestType' => 'api']);
        $this->stat(['conversationId' => 43, 'inputTokens' => 1000]);
        $this->stat(['conversationId' => 42, 'inputTokens' => 1000, 'userId' => $this->user . '-other']);

        $rows = $this->mapper->sumForConversation($this->user, 42);
        $this->assertCount(3, $rows);
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[($row['provider'] ?? '-') . '|' . ($row['speed'] ?? '-')] = $row;
        }
        $this->assertSame(
            ['provider' => 'anthropic', 'model' => 'model-a', 'service_tier' => null, 'speed' => null, 'requests' => 2,
                'input_tokens' => 150, 'output_tokens' => 10, 'cache_creation_tokens' => 4, 'cache_read_tokens' => 9],
            $byKey['anthropic|-'],
        );
        $this->assertSame(1, $byKey['bedrock|-']['input_tokens']);
        $this->assertSame(2, $byKey['anthropic|fast']['input_tokens']);
    }

    public function testSumForCostHonoursAHalfOpenRange(): void {
        $this->stat(['createdAt' => self::MONDAY - 1, 'inputTokens' => 1000]);
        $this->stat(['createdAt' => self::MONDAY, 'inputTokens' => 30, 'outputTokens' => 3]);
        $this->stat(['createdAt' => self::MONDAY + 10, 'inputTokens' => 70, 'outputTokens' => 7]);
        $this->stat(['createdAt' => self::MONDAY + 20, 'inputTokens' => 5000]);

        $rows = $this->mapper->sumForCost($this->user, self::MONDAY, self::MONDAY + 20);
        $this->assertCount(1, $rows);
        $this->assertSame([100, 10], [$rows[0]['input_tokens'], $rows[0]['output_tokens']]);
    }

    /** Without a user it sums everyone: compare against the rows already in the stack. */
    public function testSumForCostWithoutAUser(): void {
        $model = 'model-' . $this->user;
        $this->stat(['model' => $model, 'inputTokens' => 3]);
        $this->stat(['model' => $model, 'userId' => $this->user . '-other', 'inputTokens' => 4]);

        $mine = array_values(array_filter($this->mapper->sumForCost(null), static fn (array $r): bool => $r['model'] === $model));
        $this->assertCount(1, $mine);
        $this->assertSame(7, $mine[0]['input_tokens']);
    }

    public function testSumTokensByModelAndTypeGroups(): void {
        // A global aggregate: compare against the rows already in the stack.
        $before = $this->byModelAndType();
        $model = 'model-' . $this->user;
        $this->stat(['model' => $model, 'requestType' => 'chat', 'inputTokens' => 1, 'outputTokens' => 2]);
        $this->stat(['model' => $model, 'requestType' => 'chat', 'inputTokens' => 3, 'outputTokens' => 4, 'cacheReadTokens' => 5]);
        $this->stat(['model' => $model, 'requestType' => 'task', 'inputTokens' => 10, 'outputTokens' => 20]);

        $after = $this->byModelAndType();
        $this->assertSame(array_diff_key($before, $after), [], 'existing groups vanished');
        $this->assertSame(
            ['model' => $model, 'request_type' => 'chat', 'input_tokens' => 4, 'output_tokens' => 6, 'cache_creation_tokens' => 0, 'cache_read_tokens' => 5],
            $after["$model|chat"],
        );
        $this->assertSame(
            ['model' => $model, 'request_type' => 'task', 'input_tokens' => 10, 'output_tokens' => 20, 'cache_creation_tokens' => 0, 'cache_read_tokens' => 0],
            $after["$model|task"],
        );
    }

    /** @return array<string, array<string, int|string>> */
    private function byModelAndType(): array {
        $out = [];
        foreach ($this->mapper->sumTokensByModelAndType() as $row) {
            $out[$row['model'] . '|' . $row['request_type']] = $row;
        }
        return $out;
    }

    public function testExportUserIdsHonoursTheFilter(): void {
        $other = $this->user . '-b';
        $this->stat(['model' => 'model-x']);
        $this->stat(['userId' => $other, 'model' => 'model-y', 'provider' => 'mistral']);

        $ids = $this->mapper->exportUserIds(UsageExportFilter::fromInput(model: 'model-y'));
        $this->assertContains($other, $ids);
        $this->assertNotContains($this->user, $ids);

        $ids = $this->mapper->exportUserIds(UsageExportFilter::fromInput(provider: 'anthropic', from: '2026-11-02', to: '2026-11-02'));
        $this->assertContains($this->user, $ids);
        $this->assertNotContains($other, $ids);
    }

    public function testExportRequestPageKeysetPagination(): void {
        $a = $this->stat(['createdAt' => self::MONDAY]);
        $b = $this->stat(['createdAt' => self::MONDAY + 1, 'provider' => null, 'cacheReadTokens' => 2]);
        $c = $this->stat(['createdAt' => self::MONDAY + 2, 'requestType' => 'task']);
        $all = UsageExportFilter::fromInput();

        $page = $this->mapper->exportRequestPage($this->user, $all, 0, 2);
        $this->assertSame([$a->getId(), $b->getId()], array_column($page, 'id'));
        $this->assertNull($page[1]['provider']);
        $this->assertSame(2, $page[1]['cache_read_tokens']);
        $this->assertNull($page[0]['cache_read_tokens']);
        $this->assertNull($page[0]['conversation_id']);

        $next = $this->mapper->exportRequestPage($this->user, $all, $b->getId(), 2);
        $this->assertSame([$c->getId()], array_column($next, 'id'));

        $tasks = $this->mapper->exportRequestPage($this->user, UsageExportFilter::fromInput(requestType: 'task'), 0, 10);
        $this->assertSame([$c->getId()], array_column($tasks, 'id'));
    }

    public function testExportAggregatesBucketsByUtcDayAndMondayWeek(): void {
        $sunday = self::MONDAY - 86400;
        $this->stat(['createdAt' => $sunday + 3600, 'inputTokens' => 1]);
        $this->stat(['createdAt' => self::MONDAY + 3600, 'inputTokens' => 2]);
        $this->stat(['createdAt' => self::MONDAY + 86400 * 6 + 3600, 'inputTokens' => 4, 'cacheReadTokens' => 1]);
        $all = UsageExportFilter::fromInput();

        $days = iterator_to_array($this->mapper->exportAggregates($this->user, $all, 'day'), false);
        $this->assertSame([$sunday, self::MONDAY, self::MONDAY + 86400 * 6], array_column($days, 'bucket'));
        $this->assertSame([1, 2, 4], array_column($days, 'input_tokens'));
        $this->assertSame([1, 1, 1], array_column($days, 'requests'));
        $this->assertNull($days[0]['cache_read_tokens']);

        $weeks = iterator_to_array($this->mapper->exportAggregates($this->user, $all, 'week'), false);
        $this->assertSame([self::MONDAY - 7 * 86400, self::MONDAY], array_column($weeks, 'bucket'));
        $this->assertSame([1, 6], array_column($weeks, 'input_tokens'));
        $this->assertSame([1, 2], array_column($weeks, 'requests'));
        $this->assertSame('anthropic', $weeks[1]['provider']);
    }
}
