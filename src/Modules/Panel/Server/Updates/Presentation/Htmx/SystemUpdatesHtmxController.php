<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Server\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Panel\Server\Updates\Presentation\Api\SystemUpdatesApiController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * HTMX partial controller for `/htmx/system/updates/*` (release history, hotfix list, and step-log modals).
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Htmx
 */
final readonly class SystemUpdatesHtmxController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private SystemUpdatesServiceInterface $updatesService,
        private ?CurrentUser $currentUser = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    public function historyPartial(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canViewUpdates($request)) {
            return $this->responseFactory->createResponse(403);
        }

        $query = $request->getQueryParams();
        $selectedTier = $this->resolveSelectedTier($query);
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($query['per_page'] ?? 20)));
        $history = $this->updatesService->listHistory($selectedTier, $page, $perPage);
        $totalPages = max(1, (int) ceil($history['total'] / max(1, $history['per_page'])));

        return $this->renderHtml('updates/partials/history_table.twig', [
            'selected_tier' => $selectedTier->value,
            'history_items' => array_map(static fn($r): array => $r->toArray(), $history['items']),
            'history_meta'  => [
                'page'        => $history['page'],
                'per_page'    => $history['per_page'],
                'total_count' => $history['total'],
                'total_pages' => $totalPages,
            ],
        ]);
    }

    public function hotfixesPartial(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolvePermissionContext($request);
        if (!$this->canViewUpdates($request) || $ctx === null || $this->permissionGuard === null) {
            return $this->responseFactory->createResponse(403);
        }

        $query = $request->getQueryParams();
        $selectedTier = $this->resolveSelectedTier($query);
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($query['per_page'] ?? 20)));
        $hotfixes = $this->updatesService->listHotfixes($selectedTier, $page, $perPage);
        $hfItemsRaw = is_array($hotfixes['items'] ?? null) ? $hotfixes['items'] : [];
        $hfTotal = (int) ($hotfixes['total'] ?? 0);
        $hfCurPage = (int) ($hotfixes['page'] ?? $page);
        $hfPerPage = max(1, (int) ($hotfixes['per_page'] ?? $perPage));
        $totalPages = max(1, (int) ceil($hfTotal / $hfPerPage));
        $canApply = $this->permissionGuard->canAction(
            $ctx,
            SystemUpdatesApiController::ACTION_APPLY,
            SystemUpdatesApiController::MODULE_NAME
        );

        return $this->renderHtml('updates/partials/hotfixes_table.twig', [
            'selected_tier'    => $selectedTier->value,
            'hotfix_items'     => array_map(static fn($p): array => $p->toArray(), $hfItemsRaw),
            'hotfix_meta'      => [
                'page'        => $hfCurPage,
                'per_page'    => $hfPerPage,
                'total_count' => $hfTotal,
                'total_pages' => $totalPages,
            ],
            'can_apply_update' => $canApply,
        ]);
    }

    public function logModal(int $id, ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canViewUpdates($request)) {
            return $this->responseFactory->createResponse(403);
        }

        $selectedTier = $this->resolveSelectedTier($request->getQueryParams());
        $record = $this->updatesService->findHistoryEntry($selectedTier, $id);
        if ($record === null) {
            return $this->responseFactory->createResponse(404);
        }

        return $this->renderHtml('updates/partials/log_modal.twig', [
            'selected_tier' => $selectedTier->value,
            'record'        => $record->toArray(),
            'is_hotfix'     => false,
        ]);
    }

    public function hotfixLogModal(int $id, ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canViewUpdates($request)) {
            return $this->responseFactory->createResponse(403);
        }

        $selectedTier = $this->resolveSelectedTier($request->getQueryParams());
        $record = $this->updatesService->findHotfixEntry($selectedTier, $id);
        if ($record === null) {
            return $this->responseFactory->createResponse(404);
        }

        return $this->renderHtml('updates/partials/log_modal.twig', [
            'selected_tier' => $selectedTier->value,
            'record'        => $record->toArray(),
            'is_hotfix'     => true,
        ]);
    }

    /** @param array<string, mixed> $params */
    private function renderHtml(string $template, array $params): ResponseInterface
    {
        $html = $this->twig->render($template, $params);
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    /** @param array<string, mixed> $query */
    private function resolveSelectedTier(array $query): AppTier
    {
        $explicit = isset($query['tier']) || isset($query['level'])
            ? (string) ($query['tier'] ?? $query['level'])
            : null;
        $resolved = SystemLevelResolver::resolveEffectiveLevel($explicit, AppTier::PREFIX_PANEL);

        return AppTier::tryFromProfile(strtolower(trim($resolved))) ?? AppTier::panel();
    }

    private function canViewUpdates(ServerRequestInterface $request): bool
    {
        $ctx = $this->resolvePermissionContext($request);
        $reqTier = $request->getAttribute('tier');

        return $ctx !== null
            && $ctx->isAuthenticated()
            && $ctx->actorTierId === AppTier::panel()->tierId()
            && (!($reqTier instanceof AppTier) || $reqTier->isControlPlane())
            && $this->permissionGuard !== null
            && $this->permissionGuard->canView($ctx, SystemUpdatesApiController::MODULE_NAME);
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        if ($attr instanceof PermissionContext) {
            return $attr;
        }
        if ($this->currentUser !== null && !$this->currentUser->isGuest()) {
            return PermissionContext::fromSession(['id' => (int) $this->currentUser->getId()], '127.0.0.1');
        }

        return null;
    }
}
