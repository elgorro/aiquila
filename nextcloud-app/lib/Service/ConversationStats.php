<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Service;

use OCA\AIquila\Db\Conversation;
use OCA\AIquila\Db\Message;
use OCA\AIquila\Db\MessageMapper;
use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\Pricing\UsageCost;

/**
 * What one chat conversation consumed: the figures behind `/stats`.
 *
 * Two sources, each for what it records:
 *
 *  - The usage ledger (`aiquila_usage_stats`, request type `chat`) is what the
 *    conversation spent: one row per turn with its model, provider, service
 *    tier and speed. The totals, the per-model breakdown and the cost come
 *    from it, summed in SQL and priced by UsageCost.
 *  - The assistant messages (`aiquila_messages`) are the turns: their tokens,
 *    duration and the tool calls kept in their tool trace.
 *
 * Each turn is paired with its ledger row by equal token counts, in order,
 * to learn its model and cost. A turn with no such row (a duplicated
 * conversation, whose spend stays with the original) shows its tokens with
 * no model and no cost; a ledger row with no turn (an answer that was not
 * kept) still counts in the totals.
 *
 * A turn's tokens are summed over every model call of its tool loop, so the
 * context fill of the last turn is exact only when it made one call. With
 * several, the per-call average is reported as a lower bound: the last call
 * of a loop carries the longest prompt.
 *
 * @psalm-import-type AIquilaConversationStats from \OCA\AIquila\ResponseDefinitions
 * @psalm-import-type AIquilaConversationStatsTurn from \OCA\AIquila\ResponseDefinitions
 * @psalm-import-type AIquilaConversationStatsModel from \OCA\AIquila\ResponseDefinitions
 * @psalm-import-type AIquilaCostAmount from \OCA\AIquila\ResponseDefinitions
 * @psalm-import-type AIquilaCostByKind from \OCA\AIquila\ResponseDefinitions
 */
class ConversationStats {
    public function __construct(
        private MessageMapper $messages,
        private UsageStatMapper $usage,
        private UsageCost $usageCost,
    ) {
    }

    /** @return AIquilaConversationStats */
    public function forConversation(Conversation $conversation): array {
        $userId = $conversation->getUserId();
        $conversationId = $conversation->getId();

        $groups = $this->usage->sumForConversation($userId, $conversationId);
        $ledger = $this->usage->findForConversation($userId, $conversationId);
        $answers = array_values(array_filter(
            $this->messages->findByConversation($conversationId),
            static fn (Message $m): bool => $m->getRole() === 'assistant',
        ));

        $turns = $this->turns($answers, $ledger);
        $models = $this->models($groups);
        $estimate = $this->usageCost->estimate($groups);

        $tokens = ['input' => 0, 'output' => 0, 'cache_write' => 0, 'cache_read' => 0];
        foreach ($groups as $group) {
            $tokens['input'] += $group['input_tokens'];
            $tokens['output'] += $group['output_tokens'];
            $tokens['cache_write'] += $group['cache_creation_tokens'];
            $tokens['cache_read'] += $group['cache_read_tokens'];
        }
        $prompt = $tokens['input'] + $tokens['cache_write'] + $tokens['cache_read'];

        $durations = array_values(array_filter(array_column($turns, 'duration_ms'), static fn (?int $d): bool => $d !== null));

        return [
            'conversation_id' => $conversationId,
            'turns' => count($turns),
            'model_calls' => array_sum(array_column($turns, 'model_calls')),
            'tool_calls' => array_sum(array_column($turns, 'tool_calls')),
            'tokens' => $tokens,
            'cache_hit_rate' => $prompt > 0 ? (float)$tokens['cache_read'] / (float)$prompt : null,
            'duration' => [
                'total_ms' => array_sum($durations),
                'recorded_turns' => count($durations),
            ],
            'context' => $this->context($turns, $conversation),
            'costs' => $estimate->costList(),
            'costs_by_kind' => $this->costsByKind($groups),
            'costs_without_cache' => $this->costsWithoutCache($groups),
            'priced_tokens' => $estimate->pricedTokens,
            'unpriced_tokens' => $estimate->unpricedTokens,
            'unpriced_models' => $estimate->unpricedModels,
            'models' => $models,
            'turn_list' => $turns,
        ];
    }

    /**
     * @param list<Message> $answers
     * @param list<array{id: int, created_at: int, provider: ?string, model: string, service_tier: ?string, speed: ?string, input_tokens: int, output_tokens: int, cache_creation_tokens: int, cache_read_tokens: int}> $ledger
     * @return list<AIquilaConversationStatsTurn>
     */
    private function turns(array $answers, array $ledger): array {
        $turns = [];
        $next = 0;
        foreach ($answers as $i => $answer) {
            $input = $answer->getInputTokens() ?? 0;
            $output = $answer->getOutputTokens() ?? 0;
            $cacheWrite = $answer->getCacheCreationTokens() ?? 0;
            $cacheRead = $answer->getCacheReadTokens() ?? 0;

            $row = null;
            if ($input + $output + $cacheWrite + $cacheRead > 0) {
                for ($j = $next, $n = count($ledger); $j < $n; $j++) {
                    $candidate = $ledger[$j];
                    if ($candidate['input_tokens'] === $input && $candidate['output_tokens'] === $output
                        && $candidate['cache_creation_tokens'] === $cacheWrite && $candidate['cache_read_tokens'] === $cacheRead) {
                        $row = $candidate;
                        $next = $j + 1;
                        break;
                    }
                }
            }
            $cost = $row === null ? null : $this->usageCost->rowCost($row);

            [$modelCalls, $toolCalls] = self::calls($answer, $input + $output + $cacheWrite + $cacheRead > 0);
            $turns[] = [
                'index' => $i + 1,
                'message_id' => $answer->getId(),
                'created_at' => $answer->getCreatedAt(),
                'provider' => $row['provider'] ?? null,
                'model' => $row['model'] ?? null,
                'service_tier' => $row['service_tier'] ?? null,
                'speed' => $row['speed'] ?? null,
                'input_tokens' => $input,
                'output_tokens' => $output,
                'cache_creation_tokens' => $cacheWrite,
                'cache_read_tokens' => $cacheRead,
                'model_calls' => $modelCalls,
                'tool_calls' => $toolCalls,
                'duration_ms' => $answer->getLatencyMs(),
                'cost' => $cost['amount'] ?? null,
                'currency' => $cost['currency'] ?? null,
            ];
        }
        return $turns;
    }

    /**
     * Model calls and tool calls behind one answer, from its tool trace: each
     * assistant entry of the trace is a call that asked for tools, and the
     * answer itself is one more. A turn with no tokens and no trace made none.
     *
     * Tools the provider ran itself (the native MCP connector, server tools)
     * are not in the trace and are not counted.
     *
     * @return array{int, int}
     */
    private static function calls(Message $answer, bool $hasTokens): array {
        $toolCalls = 0;
        $toolRounds = 0;
        foreach (ToolTrace::decode($answer->getToolTrace()) as $entry) {
            if ($entry['role'] !== 'assistant') {
                continue;
            }
            $toolRounds++;
            foreach ($entry['content'] as $block) {
                if (($block['type'] ?? null) === 'tool_use') {
                    $toolCalls++;
                }
            }
        }
        $modelCalls = $toolRounds > 0 || $hasTokens ? $toolRounds + 1 : 0;
        return [$modelCalls, $toolCalls];
    }

    /**
     * Prompt size of the last turn that recorded tokens, against the model's
     * context window when the model is one the app knows.
     *
     * @param list<AIquilaConversationStatsTurn> $turns
     * @return array{model: string, tokens: int, window: ?int, approximate: bool}|null
     */
    private function context(array $turns, Conversation $conversation): ?array {
        for ($i = count($turns) - 1; $i >= 0; $i--) {
            $turn = $turns[$i];
            $prompt = $turn['input_tokens'] + $turn['cache_creation_tokens'] + $turn['cache_read_tokens'];
            if ($prompt === 0) {
                continue;
            }
            $calls = max(1, $turn['model_calls']);
            $model = $turn['model'] ?? $conversation->getModel();
            return [
                'model' => $model,
                'tokens' => intdiv($prompt, $calls),
                'window' => $model !== '' && ClaudeModels::isKnown($model) ? ClaudeModels::getContextWindow($model) : null,
                'approximate' => $calls > 1,
            ];
        }
        return null;
    }

    /**
     * @param list<array{provider: ?string, model: string, service_tier: ?string, speed: ?string, requests: int, input_tokens: int, output_tokens: int, cache_creation_tokens: int, cache_read_tokens: int}> $groups
     * @return list<AIquilaConversationStatsModel>
     */
    private function models(array $groups): array {
        $out = [];
        foreach ($groups as $group) {
            $cost = $this->usageCost->rowCost($group);
            $out[] = $group + [
                'cost' => $cost['amount'] ?? null,
                'currency' => $cost['currency'] ?? null,
            ];
        }
        return $out;
    }

    /**
     * The cost split by token kind, one entry per currency.
     *
     * @param list<array{provider: ?string, model: string, service_tier: ?string, speed: ?string, requests: int, input_tokens: int, output_tokens: int, cache_creation_tokens: int, cache_read_tokens: int}> $groups
     * @return list<AIquilaCostByKind>
     */
    private function costsByKind(array $groups): array {
        /** @var array<string, array{input: float, output: float, cache_write: float, cache_read: float}> $byCurrency */
        $byCurrency = [];
        foreach ($groups as $group) {
            $kinds = $this->usageCost->rowCostByKind($group);
            if ($kinds === null) {
                continue;
            }
            $sum = $byCurrency[$kinds['currency']] ?? ['input' => 0.0, 'output' => 0.0, 'cache_write' => 0.0, 'cache_read' => 0.0];
            foreach (['input', 'output', 'cache_write', 'cache_read'] as $kind) {
                $sum[$kind] += $kinds[$kind];
            }
            $byCurrency[$kinds['currency']] = $sum;
        }
        ksort($byCurrency);
        $out = [];
        foreach ($byCurrency as $currency => $sum) {
            $out[] = ['currency' => (string)$currency] + $sum;
        }
        return $out;
    }

    /**
     * What the priced tokens would have cost with every cache token billed
     * as input, one total per currency.
     *
     * @param list<array{provider: ?string, model: string, service_tier: ?string, speed: ?string, requests: int, input_tokens: int, output_tokens: int, cache_creation_tokens: int, cache_read_tokens: int}> $groups
     * @return list<AIquilaCostAmount>
     */
    private function costsWithoutCache(array $groups): array {
        /** @var array<string, float> $byCurrency */
        $byCurrency = [];
        foreach ($groups as $group) {
            $cost = $this->usageCost->rowCostWithoutCache($group);
            if ($cost !== null) {
                $byCurrency[$cost['currency']] = ($byCurrency[$cost['currency']] ?? 0.0) + $cost['amount'];
            }
        }
        ksort($byCurrency);
        $out = [];
        foreach ($byCurrency as $currency => $amount) {
            $out[] = ['currency' => (string)$currency, 'amount' => $amount];
        }
        return $out;
    }
}
