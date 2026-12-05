<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Tests\Unit\Service;

use OCA\AIquila\Db\Conversation;
use OCA\AIquila\Db\Message;
use OCA\AIquila\Db\MessageMapper;
use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\ConversationStats;
use OCA\AIquila\Service\Pricing\UsageCost;
use OCA\AIquila\Tests\Unit\Service\Pricing\InMemorySettings;
use PHPUnit\Framework\TestCase;

/**
 * The figures behind `/stats`: totals and cost from the usage ledger, turns
 * from the answers, and the two paired by their token counts.
 */
class ConversationStatsTest extends TestCase {
    use InMemorySettings;

    /** @var list<array{user: string, conversation: int}> */
    private array $queried = [];

    /**
     * @param list<Message> $messages
     * @param list<array<string, mixed>> $ledger
     */
    private function stats(array $messages, array $ledger): ConversationStats {
        $messageMapper = $this->createStub(MessageMapper::class);
        $messageMapper->method('findByConversation')->willReturn($messages);

        $usage = $this->createStub(UsageStatMapper::class);
        $usage->method('findForConversation')->willReturnCallback(function (string $user, int $conversation) use ($ledger): array {
            $this->queried[] = ['user' => $user, 'conversation' => $conversation];
            return $ledger;
        });
        $usage->method('sumForConversation')->willReturnCallback(static function () use ($ledger): array {
            $groups = [];
            foreach ($ledger as $row) {
                $key = implode('|', [$row['provider'], $row['model'], $row['service_tier'], $row['speed']]);
                $group = $groups[$key] ?? [
                    'provider' => $row['provider'], 'model' => $row['model'],
                    'service_tier' => $row['service_tier'], 'speed' => $row['speed'], 'requests' => 0,
                    'input_tokens' => 0, 'output_tokens' => 0, 'cache_creation_tokens' => 0, 'cache_read_tokens' => 0,
                ];
                $group['requests']++;
                foreach (['input_tokens', 'output_tokens', 'cache_creation_tokens', 'cache_read_tokens'] as $k) {
                    $group[$k] += $row[$k];
                }
                $groups[$key] = $group;
            }
            return array_values($groups);
        });

        return new ConversationStats($messageMapper, $usage, new UsageCost($this->pricing()));
    }

    private function conversation(string $model = 'claude-opus-5-5'): Conversation {
        $conversation = new Conversation();
        $conversation->setId(7);
        $conversation->setUserId('alice');
        $conversation->setModel($model);
        return $conversation;
    }

    private static function answer(int $id, int $in, int $out, int $write = 0, int $read = 0, ?int $ms = null, ?string $trace = null): Message {
        $m = new Message();
        $m->setId($id);
        $m->setConversationId(7);
        $m->setRole('assistant');
        $m->setContent('answer');
        $m->setInputTokens($in);
        $m->setOutputTokens($out);
        $m->setCacheCreationTokens($write ?: null);
        $m->setCacheReadTokens($read ?: null);
        $m->setLatencyMs($ms);
        $m->setToolTrace($trace);
        $m->setCreatedAt(1_800_000_000 + $id);
        return $m;
    }

    private static function question(int $id): Message {
        $m = new Message();
        $m->setId($id);
        $m->setConversationId(7);
        $m->setRole('user');
        $m->setContent('question');
        $m->setCreatedAt(1_800_000_000 + $id);
        return $m;
    }

    /** @return array<string, mixed> */
    private static function ledger(int $id, string $model, int $in, int $out, int $write = 0, int $read = 0, ?string $provider = 'anthropic', ?string $speed = null): array {
        return ['id' => $id, 'created_at' => 1_800_000_000 + $id, 'provider' => $provider, 'model' => $model,
            'service_tier' => null, 'speed' => $speed, 'input_tokens' => $in, 'output_tokens' => $out,
            'cache_creation_tokens' => $write, 'cache_read_tokens' => $read];
    }

    /** A tool loop of two rounds: three tool calls in all. */
    private static function trace(): string {
        return (string)json_encode([
            ['role' => 'assistant', 'content' => [
                ['type' => 'tool_use', 'id' => 'a', 'name' => 'list_files', 'input' => []],
                ['type' => 'tool_use', 'id' => 'b', 'name' => 'read_file', 'input' => []],
            ]],
            ['role' => 'user', 'content' => [
                ['type' => 'tool_result', 'tool_use_id' => 'a', 'content' => 'x'],
                ['type' => 'tool_result', 'tool_use_id' => 'b', 'content' => 'y'],
            ]],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'c', 'name' => 'search', 'input' => []]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'c', 'content' => 'z']]],
        ]);
    }

    public function testTotalsTurnsAndCost(): void {
        $stats = $this->stats(
            [
                self::question(1),
                self::answer(2, 10_000, 1_000, write: 20_000, ms: 1200),
                self::question(3),
                self::answer(4, 2_000, 500, read: 20_000, ms: 3400, trace: self::trace()),
            ],
            [
                self::ledger(11, 'claude-opus-5-5', 10_000, 1_000, write: 20_000),
                self::ledger(12, 'claude-opus-5-5', 2_000, 500, read: 20_000),
            ],
        )->forConversation($this->conversation());

        $this->assertSame([['user' => 'alice', 'conversation' => 7]], $this->queried);
        $this->assertSame(2, $stats['turns']);
        $this->assertSame(1 + 3, $stats['model_calls']);
        $this->assertSame(3, $stats['tool_calls']);
        $this->assertSame(['input' => 12_000, 'output' => 1_500, 'cache_write' => 20_000, 'cache_read' => 20_000], $stats['tokens']);
        $this->assertEqualsWithDelta(20_000 / 52_000, $stats['cache_hit_rate'], 1e-9);
        $this->assertSame(['total_ms' => 4600, 'recorded_turns' => 2], $stats['duration']);

        // 12k × $4 + 1.5k × $20 + 20k × $5 + 20k × $0.20, per million.
        $this->assertSame('USD', $stats['costs'][0]['currency']);
        $this->assertEqualsWithDelta(0.048 + 0.03 + 0.1 + 0.004, $stats['costs'][0]['amount'], 1e-9);
        $this->assertEqualsWithDelta(0.1, $stats['costs_by_kind'][0]['cache_write'], 1e-9);
        // Without the cache: 52k input at $4 + 1.5k output.
        $this->assertEqualsWithDelta(0.208 + 0.03, $stats['costs_without_cache'][0]['amount'], 1e-9);
        $this->assertSame(0, $stats['unpriced_tokens']);

        $this->assertCount(1, $stats['models']);
        $this->assertSame(2, $stats['models'][0]['requests']);

        [$first, $second] = $stats['turn_list'];
        $this->assertSame(1, $first['index']);
        $this->assertSame(2, $first['message_id']);
        $this->assertSame('claude-opus-5-5', $first['model']);
        $this->assertSame(1, $first['model_calls']);
        $this->assertSame(0, $first['tool_calls']);
        $this->assertEqualsWithDelta(0.04 + 0.02 + 0.1, $first['cost'], 1e-9);
        $this->assertSame(3, $second['model_calls']);
        $this->assertSame(3, $second['tool_calls']);
        $this->assertSame(3400, $second['duration_ms']);
    }

    public function testContextOfTheLastTurnAgainstTheWindow(): void {
        $stats = $this->stats(
            [self::answer(2, 1_000, 10, read: 99_000)],
            [self::ledger(11, 'claude-opus-5-5', 1_000, 10, read: 99_000)],
        )->forConversation($this->conversation());

        $this->assertSame(['model' => 'claude-opus-5-5', 'tokens' => 100_000, 'window' => 1_000_000, 'approximate' => false], $stats['context']);
    }

    public function testContextOfAToolLoopIsThePerCallAverage(): void {
        $stats = $this->stats(
            [self::answer(2, 3_000, 10, read: 87_000, trace: self::trace())],
            [self::ledger(11, 'claude-opus-5-5', 3_000, 10, read: 87_000)],
        )->forConversation($this->conversation());

        $this->assertSame(30_000, $stats['context']['tokens'] ?? null);
        $this->assertTrue($stats['context']['approximate'] ?? null);
    }

    public function testUnknownModelHasNoWindow(): void {
        $stats = $this->stats(
            [self::answer(2, 500, 10)],
            [self::ledger(11, 'mistral-large-latest', 500, 10, provider: 'mistral')],
        )->forConversation($this->conversation('mistral-large-latest'));

        $this->assertSame('mistral-large-latest', $stats['context']['model'] ?? null);
        $this->assertNotNull($stats['context']);
        $this->assertNull($stats['context']['window']);
    }

    public function testUnpricedModelsShowTokensWithoutCost(): void {
        $stats = $this->stats(
            [self::answer(2, 1_000_000, 0), self::answer(4, 300, 200)],
            [
                self::ledger(11, 'claude-haiku-4-5', 1_000_000, 0),
                self::ledger(12, 'local-model', 300, 200, provider: 'openai_compatible'),
            ],
        )->forConversation($this->conversation());

        $this->assertEqualsWithDelta(1.0, $stats['costs'][0]['amount'], 1e-9);
        $this->assertSame(500, $stats['unpriced_tokens']);
        $this->assertSame(['local-model'], $stats['unpriced_models']);
        $this->assertNull($stats['turn_list'][1]['cost']);
        $this->assertNull($stats['turn_list'][1]['currency']);
        $this->assertSame('local-model', $stats['turn_list'][1]['model']);
        $local = array_values(array_filter($stats['models'], static fn (array $m): bool => $m['model'] === 'local-model'));
        $this->assertNull($local[0]['cost']);
        $this->assertSame(0.0, $stats['cache_hit_rate']);
    }

    public function testATurnWithoutALedgerRowHasNoModelOrCost(): void {
        // A duplicated conversation: its answers keep their tokens, the spend stays with the original.
        $stats = $this->stats([self::answer(2, 100, 50)], [])->forConversation($this->conversation());

        $this->assertSame(1, $stats['turns']);
        $this->assertNull($stats['turn_list'][0]['model']);
        $this->assertNull($stats['turn_list'][0]['cost']);
        $this->assertSame(['input' => 0, 'output' => 0, 'cache_write' => 0, 'cache_read' => 0], $stats['tokens']);
        $this->assertSame([], $stats['costs']);
        $this->assertNull($stats['cache_hit_rate']);
    }

    public function testLedgerRowsWithoutAnAnswerAreSkippedWhenPairing(): void {
        $stats = $this->stats(
            [self::answer(2, 100, 50)],
            [
                self::ledger(11, 'claude-sonnet-4-6', 999, 1),
                self::ledger(12, 'claude-opus-5-5', 100, 50),
            ],
        )->forConversation($this->conversation());

        $this->assertSame('claude-opus-5-5', $stats['turn_list'][0]['model']);
        // The unpaired row still counts in the totals.
        $this->assertSame(1_099, $stats['tokens']['input']);
    }

    public function testAnErrorTurnWithNoTokensMadeNoCalls(): void {
        $error = self::answer(2, 0, 0);
        $error->setInputTokens(null);
        $error->setOutputTokens(null);
        $stats = $this->stats([$error], [])->forConversation($this->conversation());

        $this->assertSame(0, $stats['model_calls']);
        $this->assertNull($stats['context']);
        $this->assertSame(['total_ms' => 0, 'recorded_turns' => 0], $stats['duration']);
    }
}
