<?php

declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\AIquila;

/**
 * Shared response shapes. openapi-extractor turns each alias into a schema under
 * `components/schemas` (prefix stripped), and controllers import them with
 * `@psalm-import-type`, so Psalm checks the code and the spec against one definition.
 *
 * @psalm-type AIquilaFileNode = array{
 *     name: string,
 *     path: string,
 *     size: int,
 *     mimeType: string,
 *     mtime: int,
 *     etag: string,
 *     permissions: int,
 *     type: 'file'|'folder',
 *     isEncrypted: bool,
 *     id: int,
 * }
 *
 * @psalm-type AIquilaHealthCheck = array{
 *     id: string,
 *     status: 'success'|'info'|'warning'|'error',
 *     message: string,
 * }
 *
 * @psalm-type AIquilaSequenceInput = array{
 *     name: string,
 *     type: 'string'|'integer'|'number'|'boolean'|'array',
 *     required: bool,
 *     description: string,
 *     default?: mixed,
 * }
 *
 * @psalm-type AIquilaSequenceStep = array{
 *     id: string,
 *     tool: string,
 *     arguments: array<string, mixed>|\stdClass,
 *     onFailure: 'stop'|'continue',
 * }
 *
 * @psalm-type AIquilaSequenceDefinition = array{
 *     inputs: list<AIquilaSequenceInput>,
 *     steps: list<AIquilaSequenceStep>,
 * }
 *
 * @psalm-type AIquilaSequence = array{
 *     id: int,
 *     scope: 'user'|'instance',
 *     slug: string,
 *     title: string,
 *     description: ?string,
 *     definition: AIquilaSequenceDefinition,
 *     pinned: bool,
 *     enabled: bool,
 *     createdAt: int,
 *     updatedAt: int,
 * }
 *
 * @psalm-type AIquilaSequenceBuiltin = array{
 *     slug: string,
 *     title: string,
 *     description: string,
 *     adminEnabled: bool,
 *     enabled: bool,
 * }
 *
 * @psalm-type AIquilaSequencePolicy = array{
 *     allowPersonal: bool,
 *     maxPerUser: int,
 *     maxSteps: int,
 *     maxPinned: int,
 * }
 *
 * @psalm-type AIquilaEffectiveSequence = array{
 *     scope: 'user'|'instance',
 *     slug: string,
 *     title: string,
 *     description: ?string,
 *     definition: AIquilaSequenceDefinition,
 *     pinned: bool,
 * }
 *
 * @psalm-type AIquilaBatchRun = array{
 *     id: int,
 *     operation: string,
 *     status: 'queued'|'running'|'pending'|'success'|'error'|'cancelled',
 *     itemsTotal: int,
 *     itemsProcessed: int,
 *     itemsFailed: int,
 *     itemsSkipped: int,
 *     summary: ?string,
 *     error: ?string,
 *     startedAt: int,
 *     finishedAt: ?int,
 *     pendingBatchId: ?string,
 *     outputs: list<string>,
 *     pollIntervalSeconds: ?int,
 * }
 *
 * @psalm-type AIquilaBatchRunLogEntry = array{
 *     ts: int,
 *     level: string,
 *     message: string,
 *     item: ?string,
 * }
 *
 * @psalm-type AIquilaBatchRunDetail = AIquilaBatchRun&array{
 *     log: list<AIquilaBatchRunLogEntry>,
 * }
 *
 * @psalm-type AIquilaBatchOperation = array{
 *     id: string,
 *     label: string,
 *     options: list<string>,
 * }
 *
 * @psalm-type AIquilaModelPrice = array{
 *     model: string,
 *     source: 'shipped'|'override',
 *     priced: bool,
 *     currency: ?string,
 *     input: ?float,
 *     output: ?float,
 *     cache_write: ?float,
 *     cache_read: ?float,
 *     fast_multiplier: ?float,
 * }
 *
 * @psalm-type AIquilaModelPricing = array{
 *     unit: 'per million tokens',
 *     batch_multiplier: float,
 *     models: list<AIquilaModelPrice>,
 * }
 *
 * @psalm-type AIquilaUsageCostGroup = array{
 *     model: string,
 *     service_tier: ?string,
 *     speed: ?string,
 *     input_tokens: int,
 *     output_tokens: int,
 *     cache_creation_tokens: int,
 *     cache_read_tokens: int,
 *     cost: ?float,
 *     currency: ?string,
 * }
 *
 * @psalm-type AIquilaCostAmount = array{
 *     currency: string,
 *     amount: float,
 * }
 *
 * @psalm-type AIquilaUsageCost = array{
 *     from: ?int,
 *     to: ?int,
 *     costs: list<AIquilaCostAmount>,
 *     priced_tokens: int,
 *     unpriced_tokens: int,
 *     unpriced_models: list<string>,
 *     groups: list<AIquilaUsageCostGroup>,
 * }
 *
 * @psalm-type AIquilaCostByKind = array{
 *     currency: string,
 *     input: float,
 *     output: float,
 *     cache_write: float,
 *     cache_read: float,
 * }
 *
 * @psalm-type AIquilaConversationStatsModel = array{
 *     provider: ?string,
 *     model: string,
 *     service_tier: ?string,
 *     speed: ?string,
 *     requests: int,
 *     input_tokens: int,
 *     output_tokens: int,
 *     cache_creation_tokens: int,
 *     cache_read_tokens: int,
 *     cost: ?float,
 *     currency: ?string,
 * }
 *
 * @psalm-type AIquilaConversationStatsTurn = array{
 *     index: int,
 *     message_id: int,
 *     created_at: int,
 *     provider: ?string,
 *     model: ?string,
 *     service_tier: ?string,
 *     speed: ?string,
 *     input_tokens: int,
 *     output_tokens: int,
 *     cache_creation_tokens: int,
 *     cache_read_tokens: int,
 *     model_calls: int,
 *     tool_calls: int,
 *     duration_ms: ?int,
 *     cost: ?float,
 *     currency: ?string,
 * }
 *
 * @psalm-type AIquilaConversationStats = array{
 *     conversation_id: int,
 *     turns: int,
 *     model_calls: int,
 *     tool_calls: int,
 *     tokens: array{input: int, output: int, cache_write: int, cache_read: int},
 *     cache_hit_rate: ?float,
 *     duration: array{total_ms: int, recorded_turns: int},
 *     context: ?array{model: string, tokens: int, window: ?int, approximate: bool},
 *     costs: list<AIquilaCostAmount>,
 *     costs_by_kind: list<AIquilaCostByKind>,
 *     costs_without_cache: list<AIquilaCostAmount>,
 *     priced_tokens: int,
 *     unpriced_tokens: int,
 *     unpriced_models: list<string>,
 *     models: list<AIquilaConversationStatsModel>,
 *     turn_list: list<AIquilaConversationStatsTurn>,
 * }
 */
class ResponseDefinitions {
}
