<?php
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\AIquila\Controller;

use OCA\AIquila\ResponseDefinitions;
use OCA\AIquila\Service\HealthCheckService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * The app's health checks as JSON.
 *
 * Admin-only: the framework refuses a method without `#[NoAdminRequired]` to
 * anyone else. The messages hold no configuration value even so.
 *
 * @psalm-import-type AIquilaHealthCheck from ResponseDefinitions
 */
class HealthController extends Controller {
    public function __construct(
        string $appName,
        IRequest $request,
        private HealthCheckService $health,
    ) {
        parent::__construct($appName, $request);
    }

    /**
     * Run the app's health checks
     *
     * Runs the checks when called, which can take several seconds. The status
     * code is 200 whatever they find; read `healthy`, which is false when any
     * check is at `warning` or `error`.
     *
     * 200: The result of every check
     *
     * @return JSONResponse<Http::STATUS_OK, array{healthy: bool, checks: list<AIquilaHealthCheck>}, array{}>
     */
    #[UserRateLimit(limit: 10, period: 60)]
    #[OpenAPI(scope: OpenAPI::SCOPE_ADMINISTRATION)]
    public function index(): JSONResponse {
        $checks = $this->health->run();
        $healthy = array_all($checks, static fn (array $check): bool => HealthCheckService::isPassing($check['status']));

        return new JSONResponse(['healthy' => $healthy, 'checks' => $checks]);
    }
}
