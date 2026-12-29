<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Automation\Queue\Application\Service\UserBackgroundTaskFeedService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Self-Service User Background Task Queue REST & HTMX Drawer Controller.
 *
 * Serves `GET /api/v1/user/tasks` and `GET /htmx/tasks/drawer` strictly scoped
 * to the authenticated actor's own background queue records.
 */
final readonly class UserTasksApiController
{
    use ApiResponseTrait;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?CurrentUser $currentUser,
        private UserBackgroundTaskFeedService $taskFeedService,
        private ?TwigEnvironment $twig = null,
    ) {
    }

    /**
     * GET /api/v1/user/tasks
     */
    public function listTasks(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }

        $query = $request->getQueryParams();
        $limit = min(50, max(1, (int) ($query['per_page'] ?? $query['limit'] ?? 20)));
        $tasks = $this->taskFeedService->getRecentTasksForUser($userId, $limit);
        $activeCount = $this->taskFeedService->countActiveTasksForUser($userId);

        return $this->jsonSuccess($this->responseFactory, [
            'active_count' => $activeCount,
            'tasks'        => $tasks,
        ]);
    }

    /**
     * GET /htmx/tasks/drawer
     */
    public function drawerPartial(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->responseFactory->createResponse(401);
        }
        if ($this->twig === null) {
            return $this->responseFactory->createResponse(503);
        }

        $tasks = $this->taskFeedService->getRecentTasksForUser($userId, 20);
        $activeCount = $this->taskFeedService->countActiveTasksForUser($userId);
        $html = $this->twig->render('automation/partials/user_task_queue_drawer_body.twig', [
            'tasks'        => $tasks,
            'active_count' => $activeCount,
            'base_path'    => $this->resolveBasePath($request),
        ]);

        $badgeLabel = $activeCount > 99 ? '99+' : (string) $activeCount;
        $badgeOob = $activeCount > 0
            ? sprintf(
                '<span id="topbar-task-queue-badge" hx-swap-oob="outerHTML" '
                . 'class="badge bg-primary text-white rounded-pill topbar-action-badge">%s</span>',
                $badgeLabel
            )
            : '<span id="topbar-task-queue-badge" hx-swap-oob="outerHTML" class="d-none"></span>';

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html . $badgeOob);

        return $response;
    }

    private function resolveAuthenticatedUserId(ServerRequestInterface $request): int
    {
        $currentId = (int) ($this->currentUser?->getId() ?? 0);
        if ($currentId > 0) {
            return $currentId;
        }
        $attrId = $request->getAttribute('authenticated_user_id') ?? $request->getAttribute('user_id');

        return is_numeric($attrId) && (int) $attrId > 0 ? (int) $attrId : 0;
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $rx = '#^/(' . implode('|', TierRegistry::names()) . ')(?=/|$)#';
        if (preg_match($rx, $request->getUri()->getPath(), $m) === 1) {
            return '/' . $m[1];
        }
        if ((string) getenv('APP_TIER') !== '') {
            return (new TierPrefixResolver())->resolveTier()->baseUri();
        }

        return '';
    }
}
