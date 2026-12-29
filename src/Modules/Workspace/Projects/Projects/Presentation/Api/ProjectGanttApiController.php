<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Projects\Projects\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Projects\Projects\Application\Service\ProjectGanttApplicationService;
use App\Modules\Workspace\Projects\Projects\Application\Service\ProjectGanttDataTransformer;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Project Gantt Chart REST API Controller with CBAC and BOLA enforcement.
 *
 * @package App\Modules\Workspace\Projects\Projects\Presentation\Api
 */
final readonly class ProjectGanttApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHENTICATED = 'Authentication required.';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_PROJECT_NOT_FOUND = 'Project not found.';
    private const string ERR_STAGE_NOT_FOUND = 'Project stage not found.';

    private ProjectGanttApplicationService $ganttService;

    public function __construct(
        ProjectGanttDataTransformer $transformer,
        private Psr17Factory $psr17,
        object $repository,
        private ?PermissionGuard $guard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
        $this->ganttService = ProjectGanttApplicationService::fromSource($transformer, $repository);
    }

    /**
     * Returns Gantt tree dataset for a specific project.
     */
    public function actionProjectGantt(
        int $id,
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($context, $request);
        $denied = $this->authorizeGanttAccess($ctx, 'projects');
        if ($denied !== null || $ctx === null || $this->guard === null) {
            return $denied ?? $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }

        $dataset = $this->ganttService->buildProjectGanttDataset($id, $ctx, $this->guard);

        return $dataset === null
            ? $this->jsonError($this->psr17, self::ERR_PROJECT_NOT_FOUND, 404)
            : $this->jsonSuccess($this->psr17, $dataset);
    }

    /**
     * Returns Gantt dataset for a specific project stage.
     */
    public function actionStageGantt(
        int $id,
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($context, $request);
        $denied = $this->authorizeGanttAccess($ctx, 'project_stages');
        if ($denied !== null || $ctx === null || $this->guard === null) {
            return $denied ?? $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }

        $dataset = $this->ganttService->buildStageGanttDataset($id, $ctx, $this->guard);

        return $dataset === null
            ? $this->jsonError($this->psr17, self::ERR_STAGE_NOT_FOUND, 404)
            : $this->jsonSuccess($this->psr17, $dataset);
    }

    /**
     * Returns global Gantt dataset for all active projects using batched child queries (zero N+1).
     */
    public function actionAllProjectsGantt(
        ?PermissionContext $context = null,
        ?ServerRequestInterface $request = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($context, $request);
        $denied = $this->authorizeGanttAccess($ctx, 'projects');
        if ($denied !== null || $ctx === null || $this->guard === null) {
            return $denied ?? $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403);
        }

        return $this->jsonSuccess($this->psr17, $this->ganttService->buildAllProjectsGanttDataset($ctx, $this->guard));
    }

    private function authorizeGanttAccess(?PermissionContext $ctx, string $module): ?ResponseInterface
    {
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERR_UNAUTHENTICATED, 401);
        }

        return ($this->guard === null || !$this->guard->canView($ctx, $module, $module))
            ? $this->jsonError($this->psr17, self::ERR_ACCESS_DENIED, 403)
            : null;
    }

    private function resolveContext(
        ?PermissionContext $context,
        ?ServerRequestInterface $request = null
    ): ?PermissionContext {
        if ($context !== null) {
            return $context;
        }
        if ($request !== null) {
            $attr = $request->getAttribute(PermissionContext::class) ?? $request->getAttribute('permission_context');
            if ($attr instanceof PermissionContext) {
                return $attr;
            }
        }
        $req = $request ?? new ServerRequest('GET', '/api/v1/projects/gantt');

        return $this->contextFactory?->createFromRequest($req);
    }
}
