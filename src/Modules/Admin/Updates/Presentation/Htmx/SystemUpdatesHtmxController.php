<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\PermissionContextMiddleware;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Admin\Updates\Presentation\Api\SystemUpdatesApiController;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * HTMX partial controller for `/htmx/system/updates/*` (live history refreshes and step-log modals).
 *
 * @package App\Modules\Admin\Updates\Presentation\Htmx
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
        $selectedTier = AppTier::tryFromProfile(strtolower(trim((string) ($query['tier'] ?? 'panel'))))
            ?? AppTier::Panel;
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($query['per_page'] ?? 20)));
        $history = $this->updatesService->listHistory($selectedTier, $page, $perPage);
        $totalPages = max(1, (int) ceil($history['total'] / $history['per_page']));

        $html = $this->twig->render('updates/partials/history_table.twig', [
            'selected_tier' => $selectedTier->value,
            'history_items' => array_map(static fn($r): array => $r->toArray(), $history['items']),
            'history_meta'  => [
                'page'        => $history['page'],
                'per_page'    => $history['per_page'],
                'total_count' => $history['total'],
                'total_pages' => $totalPages,
            ],
        ]);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    public function logModal(int $id, ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->canViewUpdates($request)) {
            return $this->responseFactory->createResponse(403);
        }

        $query = $request->getQueryParams();
        $selectedTier = AppTier::tryFromProfile(strtolower(trim((string) ($query['tier'] ?? 'panel'))))
            ?? AppTier::Panel;
        $record = $this->updatesService->findHistoryEntry($selectedTier, $id);
        if ($record === null) {
            return $this->responseFactory->createResponse(404);
        }

        $html = $this->twig->render('updates/partials/log_modal.twig', [
            'selected_tier' => $selectedTier->value,
            'record'        => $record->toArray(),
        ]);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
    }

    private function canViewUpdates(ServerRequestInterface $request): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        $attr = $request->getAttribute(PermissionContextMiddleware::REQUEST_ATTRIBUTE);
        $ctx = null;
        if ($attr instanceof PermissionContext) {
            $ctx = $attr;
        } elseif ($this->currentUser !== null && !$this->currentUser->isGuest()) {
            $ctx = PermissionContext::fromSession(['id' => (int) $this->currentUser->getId()], '127.0.0.1');
        }

        return $ctx !== null
            && $ctx->isAuthenticated()
            && $this->permissionGuard->canView($ctx, SystemUpdatesApiController::MODULE_NAME);
    }
}
