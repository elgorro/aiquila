<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Controller;

use OCA\AIquila\Db\ConversationMapper;
use OCA\AIquila\Service\ConversationStats;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * What one of the caller's chat conversations consumed, for `/stats` in the
 * chat. See ConversationStats and docs/analytics.md.
 *
 * @psalm-import-type AIquilaConversationStats from \OCA\AIquila\ResponseDefinitions
 */
class ConversationStatsController extends Controller {
    use ErrorResponseTrait;
    use RequiresUserIdTrait;

    public function __construct(
        string $appName,
        IRequest $request,
        private ConversationMapper $conversations,
        private ConversationStats $stats,
        private ?string $userId,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Token usage, timings and estimated cost of one conversation
     *
     * Totals, the per-model breakdown and the cost come from the usage
     * ledger; the per-turn list from the conversation's answers. Costs are
     * estimates from the model pricing table, one total per currency, never
     * converted; a model without a price has `cost: null` and its tokens
     * count in `unpriced_tokens`.
     *
     * @param int $id Conversation ID
     *
     * 200: The conversation's figures
     * 404: Conversation not found, or not the caller's
     *
     * @return JSONResponse<Http::STATUS_OK, AIquilaConversationStats, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 60)]
    #[OpenAPI]
    public function show(int $id): JSONResponse {
        try {
            $conversation = $this->conversations->findByIdAndUser($id, $this->requireUserId());
        } catch (DoesNotExistException) {
            return $this->clientError(Http::STATUS_NOT_FOUND, 'Conversation not found');
        }
        return new JSONResponse($this->stats->forConversation($conversation));
    }
}
