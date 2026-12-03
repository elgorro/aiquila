<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Controller;

use OCA\AIquila\Db\UsageStatMapper;
use OCA\AIquila\Service\Pricing\ModelPricing;
use OCA\AIquila\Service\Pricing\ModelRate;
use OCA\AIquila\Service\Pricing\UsageCost;
use OCA\AIquila\Service\UsageExport\UsageExportFilter;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Estimated cost of the token usage in `aiquila_usage_stats`, and the model
 * pricing table it is computed from.
 *
 * `/api/usage/cost` is the caller's own usage. `/api/admin/usage/cost` covers
 * every user or one, and `/api/admin/pricing` reads and overrides the prices;
 * the framework refuses those to non-admins with 403.
 *
 * Costs are estimates from the pricing table (UsageCost), in each price's own
 * currency; a model with no price contributes tokens and no cost. See
 * docs/analytics.md.
 *
 * @psalm-import-type AIquilaModelPricing from \OCA\AIquila\ResponseDefinitions
 * @psalm-import-type AIquilaUsageCost from \OCA\AIquila\ResponseDefinitions
 * @psalm-import-type AIquilaUsageCostGroup from \OCA\AIquila\ResponseDefinitions
 */
class UsageCostController extends Controller {
    use ErrorResponseTrait;
    use RequiresUserIdTrait;

    // Column width in Version0001Date20260218000000.
    private const MAX_MODEL = 100;

    public function __construct(
        string $appName,
        IRequest $request,
        private UsageStatMapper $mapper,
        private UsageCost $usageCost,
        private ModelPricing $pricing,
        private ?string $userId,
        private LoggerInterface $logger,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Estimated cost of the caller's own token usage
     *
     * Sums per model, service tier and speed, each with its cost and the
     * currency of its price, and the totals: one per currency, since prices
     * are never converted. A model without a price has `cost: null` and its
     * tokens count in `unpriced_tokens`; `costs` is empty when no token had a price.
     *
     * @param string|null $from Start, inclusive: ISO 8601 date (UTC day) or date-time with offset
     * @param string|null $to End, exclusive; a bare date includes that whole day
     *
     * 200: The estimate
     * 400: A parameter is invalid
     *
     * @return JSONResponse<Http::STATUS_OK, AIquilaUsageCost, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 60)]
    #[OpenAPI]
    public function cost(?string $from = null, ?string $to = null): JSONResponse {
        try {
            $filter = UsageExportFilter::fromInput(from: $from, to: $to);
        } catch (\InvalidArgumentException $e) {
            return $this->clientError(Http::STATUS_BAD_REQUEST, $e->getMessage());
        }
        return new JSONResponse($this->report($this->requireUserId(), $filter->from, $filter->to));
    }

    /**
     * Estimated cost of the token usage of every user, or one user
     *
     * Same shape as the personal estimate. Without `user` it covers the whole
     * instance, Talk guests included.
     *
     * @param string|null $from Start, inclusive: ISO 8601 date (UTC day) or date-time with offset
     * @param string|null $to End, exclusive; a bare date includes that whole day
     * @param string|null $user Only this user id
     *
     * 200: The estimate
     * 400: A parameter is invalid
     *
     * @return JSONResponse<Http::STATUS_OK, AIquilaUsageCost, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>
     */
    #[UserRateLimit(limit: 30, period: 60)]
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function adminCost(?string $from = null, ?string $to = null, ?string $user = null): JSONResponse {
        try {
            $filter = UsageExportFilter::fromInput(from: $from, to: $to);
        } catch (\InvalidArgumentException $e) {
            return $this->clientError(Http::STATUS_BAD_REQUEST, $e->getMessage());
        }
        $user = $user === null || $user === '' ? null : $user;
        return new JSONResponse($this->report($user, $filter->from, $filter->to));
    }

    /**
     * Get the model pricing table
     *
     * The shipped prices (USD) with the admin's overrides applied, per million
     * tokens in each entry's `currency`. `source` says which an entry comes
     * from; an override can also mark a model unpriced (`priced: false`).
     *
     * 200: The pricing table
     *
     * @return JSONResponse<Http::STATUS_OK, AIquilaModelPricing, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function pricing(): JSONResponse {
        return new JSONResponse($this->pricing->describe());
    }

    /**
     * Override the price of one model
     *
     * Replaces the shipped price for `model`, or prices a model the table
     * does not know. With `priced` false the model becomes unpriced and its
     * tokens show without a cost. Rates are per million tokens in `currency`,
     * which is stored as given and never converted; the cache rates default
     * to the input rate.
     *
     * @param string $model Model id, as recorded in the usage table
     * @param bool $priced False marks the model unpriced; the rates are then ignored
     * @param float|null $input Uncached input rate (required when priced)
     * @param float|null $output Output rate (required when priced)
     * @param float|null $cache_write Cache write rate
     * @param float|null $cache_read Cache read rate
     * @param float|null $fast_multiplier Price multiplier for fast-mode requests
     * @param string $currency ISO 4217 code the rates are in, such as USD or EUR
     *
     * 200: The pricing table after the change
     * 400: The model id or a rate is invalid
     *
     * @return JSONResponse<Http::STATUS_OK, AIquilaModelPricing, array{}>|JSONResponse<Http::STATUS_BAD_REQUEST, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function setPricing(
        string $model,
        bool $priced = true,
        ?float $input = null,
        ?float $output = null,
        ?float $cache_write = null,
        ?float $cache_read = null,
        ?float $fast_multiplier = null,
        string $currency = 'USD',
    ): JSONResponse {
        $model = trim($model);
        if ($model === '' || mb_strlen($model) > self::MAX_MODEL) {
            return $this->clientError(Http::STATUS_BAD_REQUEST, 'model must be 1 to ' . self::MAX_MODEL . ' characters');
        }
        try {
            $rate = $priced ? ModelRate::fromArray(array_filter([
                'input' => $input,
                'output' => $output,
                'cache_write' => $cache_write,
                'cache_read' => $cache_read,
                'fast_multiplier' => $fast_multiplier,
            ], static fn (?float $v): bool => $v !== null) + ['currency' => strtoupper(trim($currency))]) : null;
        } catch (\InvalidArgumentException $e) {
            return $this->clientError(Http::STATUS_BAD_REQUEST, $e->getMessage());
        }
        $this->pricing->setOverride($model, $rate);
        return new JSONResponse($this->pricing->describe());
    }

    /**
     * Remove the price override of one model
     *
     * The shipped price applies again, or the model becomes unpriced when the
     * table has none.
     *
     * @param string $model Model id of the override
     *
     * 200: The pricing table after the change
     * 404: The model has no override
     *
     * @return JSONResponse<Http::STATUS_OK, AIquilaModelPricing, array{}>|JSONResponse<Http::STATUS_NOT_FOUND, array{error: string, errorId: string}, array{}>
     */
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function deletePricing(string $model): JSONResponse {
        if (!$this->pricing->removeOverride($model)) {
            return $this->clientError(Http::STATUS_NOT_FOUND, 'This model has no price override');
        }
        return new JSONResponse($this->pricing->describe());
    }

    /** @return AIquilaUsageCost */
    private function report(?string $userId, ?int $from, ?int $to): array {
        $rows = $this->mapper->sumForCost($userId, $from, $to);
        $estimate = $this->usageCost->estimate($rows);

        $groups = [];
        foreach ($rows as $row) {
            $cost = $this->usageCost->rowCost($row);
            $groups[] = $row + ['cost' => $cost['amount'] ?? null, 'currency' => $cost['currency'] ?? null];
        }

        return [
            'from' => $from,
            'to' => $to,
            'costs' => $estimate->costList(),
            'priced_tokens' => $estimate->pricedTokens,
            'unpriced_tokens' => $estimate->unpricedTokens,
            'unpriced_models' => $estimate->unpricedModels,
            'groups' => $groups,
        ];
    }
}
