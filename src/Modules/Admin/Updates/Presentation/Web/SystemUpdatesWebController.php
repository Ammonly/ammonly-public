<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\SystemLevelResolver;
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
 * Web controller rendering the Panel System Updates workspace (`/system/updates`).
 *
 * Displays per-tier installation cards (`panel`, `helpdesk`, `crm`, `shop`), unique installation
 * serial numbers, manual two-step ZIP package upload/inspection, and complete release history from `0.0.1`.
 *
 * @package App\Modules\Admin\Updates\Presentation\Web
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
        if (
            $context === null
            || !$context->isAuthenticated()
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($context, SystemUpdatesApiController::MODULE_NAME)
        ) {
            return $this->responseFactory->createResponse(403);
        }

        $query = $request->getQueryParams();
        $rawTier = (string) ($query['tier'] ?? $query['level'] ?? SystemLevelResolver::resolveEffectiveLevel(null));
        $selectedTier = AppTier::tryFromProfile(strtolower(trim($rawTier))) ?? AppTier::Panel;
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = min(100, max(5, (int) ($query['per_page'] ?? 20)));

        $tierCards = $this->updatesService->getAllTierCards();
        $overview = $this->updatesService->getTierOverview($selectedTier);
        $history = $this->updatesService->listHistory($selectedTier, $page, $perPage);
        $totalPages = max(1, (int) ceil($history['total'] / $history['per_page']));
        $canApplyUpdate = $this->permissionGuard->canAction(
            $context,
            SystemUpdatesApiController::ACTION_APPLY,
            SystemUpdatesApiController::MODULE_NAME
        );

        $html = $this->twig->render('updates/index.twig', [
            'page_title'       => 'System Updates',
            'selected_tier'    => $selectedTier->value,
            'tier_cards'       => $tierCards,
            'overview'         => $overview,
            'history_items'    => array_map(static fn($r): array => $r->toArray(), $history['items']),
            'history_meta'     => [
                'page'        => $history['page'],
                'per_page'    => $history['per_page'],
                'total_count' => $history['total'],
                'total_pages' => $totalPages,
            ],
            'can_apply_update' => $canApplyUpdate,
        ]);

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
        $response->getBody()->write($html);

        return $response;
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
