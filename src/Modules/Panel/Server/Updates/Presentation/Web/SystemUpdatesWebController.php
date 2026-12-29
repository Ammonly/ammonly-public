<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Web;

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
 * Web controller rendering the Panel System Updates & Manual Hotfixes workspace (`/system/updates`).
 *
 * Displays tier identity, manual release/hotfix uploader, 6-point updater diagnostics,
 * and stacked histories for system releases and versionless hotfixes.
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Web
 */
final readonly class SystemUpdatesWebController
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

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolvePermissionContext($request);
        $reqTier = $request->getAttribute('tier');
        if (
            $context === null
            || !$context->isAuthenticated()
            || $context->actorTierId !== AppTier::controlPlane()->tierId()
            || ($reqTier instanceof AppTier && !$reqTier->isControlPlane())
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($context, SystemUpdatesApiController::MODULE_NAME)
        ) {
            $denied = $this->responseFactory->createResponse(403)->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
            if ($this->twig->getLoader()->exists('layouts/error.twig')) {
                $denied->getBody()->write($this->twig->render('layouts/error.twig', [
                    'statusCode'  => 403,
                    'errorTitle'  => 'Access Denied',
                    'pageTitle'   => 'Access Denied',
                    'active_tier' => AppTier::controlPlane()->value,
                ]));
            }

            return $denied;
        }

        $query = $request->getQueryParams();
        $headerTier = trim($request->getHeaderLine('X-Admin-Tier'));
        $resolvedLevel = SystemLevelResolver::resolveEffectiveLevel(
            $headerTier !== '' ? $headerTier : null,
            AppTier::PREFIX_PANEL
        );
        $selectedTier = AppTier::tryFromProfile(strtolower(trim($resolvedLevel))) ?? AppTier::controlPlane();
        $activeTab = strtolower(trim((string) ($query['tab'] ?? 'releases'))) === 'hotfixes'
            ? 'hotfixes'
            : 'releases';
        $page = max(1, (int) ($query['page'] ?? 1));
        $hotfixPage = max(1, (int) ($query['hotfix_page'] ?? 1));
        $perPage = min(100, max(5, (int) ($query['per_page'] ?? 20)));

        $overview = $this->updatesService->getTierOverview($selectedTier);
        $history = $this->updatesService->listHistory($selectedTier, $page, $perPage);
        $hotfixes = $this->updatesService->listHotfixes($selectedTier, $hotfixPage, $perPage);
        $hfItemsRaw = is_array($hotfixes['items'] ?? null) ? $hotfixes['items'] : [];
        $hfTotal = (int) ($hotfixes['total'] ?? 0);
        $hfCurPage = (int) ($hotfixes['page'] ?? $hotfixPage);
        $hfPerPage = max(1, (int) ($hotfixes['per_page'] ?? $perPage));
        $totalPages = max(1, (int) ceil($history['total'] / max(1, $history['per_page'])));
        $hotfixTotalPages = max(1, (int) ceil($hfTotal / $hfPerPage));
        $canApplyUpdate = $this->permissionGuard->canAction(
            $context,
            SystemUpdatesApiController::ACTION_APPLY,
            SystemUpdatesApiController::MODULE_NAME
        );

        return (new \App\Core\Engine\Presentation\Web\Support\CentralModuleWorkspaceRenderer(
            $this->twig,
            $this->responseFactory
        ))->renderStandaloneWorkspace($request, SystemUpdatesApiController::MODULE_NAME, 'updates/index.twig', [
            'page_title'       => 'System Updates',
            'active_tier'      => AppTier::panel()->value,
            'selected_tier'    => $selectedTier->value,
            'active_tab'       => $activeTab,
            'overview'         => $overview,
            'history_items'    => array_map(static fn($r): array => $r->toArray(), $history['items']),
            'history_meta'     => [
                'page'        => $history['page'],
                'per_page'    => $history['per_page'],
                'total_count' => $history['total'],
                'total_pages' => $totalPages,
            ],
            'hotfix_items'     => array_map(static fn($p): array => $p->toArray(), $hfItemsRaw),
            'hotfix_meta'      => [
                'page'        => $hfCurPage,
                'per_page'    => $hfPerPage,
                'total_count' => $hfTotal,
                'total_pages' => $hotfixTotalPages,
            ],
            'can_apply_update' => $canApplyUpdate,
        ], $context);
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
