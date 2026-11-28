<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Process\Application\Service\ProcessAnalyticsQueryService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * REST API controller exposing zero-hardcoding Process Analytics & Forecasting
 * (`GET /api/v1/engine/{module}/process-analytics`).
 *
 * Strictly adheres to Presentation Layer DI purity (zero PDO / raw SQL imports).
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class ProcessAnalyticsApiController
{
    use ApiResponseTrait;

    private ResponseFactoryInterface $factory;

    public function __construct(
        private ProcessAnalyticsQueryService $analyticsService,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $guard = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function actionAnalytics(
        string $module,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->factory, 'Authentication required.', 401);
        }
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
            if ($this->guard === null || !$this->guard->canView($context, 'module', $module)) {
                throw new PermissionDeniedException('Forbidden.');
            }
            $snapshot = $this->analyticsService->buildAnalyticsSnapshot($module, $tablePrefix, $context, $this->guard);

            return $this->jsonSuccess($this->factory, $snapshot);
        } catch (PermissionDeniedException) {
            return $this->jsonError($this->factory, 'Forbidden.', 403);
        }
    }
}
