<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Start\Notifications\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Panel\Start\Notifications\Application\DTO\MarkNotificationReadRequestDto;
use App\Modules\Panel\Start\Notifications\Application\Service\ActiveNotificationFeedService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Self-Service User Bell Notifications REST API & HTMX Drawer Controller.
 */
final readonly class UserNotificationsApiController
{
    use ApiResponseTrait;

    private const string ERR_AUTH_REQUIRED = 'Authentication required.';

    private RequestValidationService $validationService;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?CurrentUser $currentUser,
        private ActiveNotificationFeedService $feedService,
        private ?TwigEnvironment $twig = null,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /** GET /api/v1/user/notifications */
    public function listNotifications(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }

        $query = $request->getQueryParams();
        $limit = min(50, max(1, (int) ($query['per_page'] ?? $query['limit'] ?? 25)));
        $lang = $this->resolveLocale($request);

        return $this->jsonSuccess($this->responseFactory, [
            'unread_count'  => $this->feedService->countUnreadBellNotifications($lang, true, $userId),
            'notifications' => $this->feedService->getBellDrawerItems($lang, $userId, $limit),
        ]);
    }

    /** POST /api/v1/user/notifications/read */
    public function markReadApi(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }

        $validation = $this->validationService->validateRequest($request, MarkNotificationReadRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof MarkNotificationReadRequestDto) {
            return $this->jsonError(
                $this->responseFactory,
                $validation->getFirstError() ?? 'Invalid notification_id.',
                422,
                $validation->getErrors()
            );
        }

        $lang = $this->resolveLocale($request);
        $marked = $this->feedService->markBellNotificationRead(
            $validation->dto->resolvedNotificationId(),
            $userId,
            $lang
        );

        return $marked
            ? $this->jsonSuccess($this->responseFactory, [
                'marked_read'  => true,
                'unread_count' => $this->feedService->countUnreadBellNotifications($lang, true, $userId),
            ])
            : $this->jsonError($this->responseFactory, 'Notification not found.', 404);
    }

    /** POST /api/v1/user/notifications/read-all */
    public function markAllReadApi(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->jsonError($this->responseFactory, self::ERR_AUTH_REQUIRED, 401);
        }

        $lang = $this->resolveLocale($request);
        $count = $this->feedService->markAllBellNotificationsRead($userId, $lang);

        return $this->jsonSuccess($this->responseFactory, [
            'marked_count' => $count,
            'unread_count' => $this->feedService->countUnreadBellNotifications($lang, true, $userId),
        ]);
    }

    /** GET /htmx/notifications/drawer */
    public function drawerPartial(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->responseFactory->createResponse(401);
        }

        return $this->renderDrawerHtmlResponse($request, $userId);
    }

    /** POST /htmx/notifications/read */
    public function markReadHtmx(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->responseFactory->createResponse(401);
        }

        $validation = $this->validationService->validateRequest($request, MarkNotificationReadRequestDto::class);
        if (!$validation->isValid() || !$validation->dto instanceof MarkNotificationReadRequestDto) {
            return $this->responseFactory->createResponse(422);
        }

        $lang = $this->resolveLocale($request);
        $this->feedService->markBellNotificationRead($validation->dto->resolvedNotificationId(), $userId, $lang);

        return $this->renderDrawerHtmlResponse($request, $userId);
    }

    /** POST /htmx/notifications/read-all */
    public function markAllReadHtmx(ServerRequestInterface $request): ResponseInterface
    {
        $userId = $this->resolveAuthenticatedUserId($request);
        if ($userId <= 0) {
            return $this->responseFactory->createResponse(401);
        }

        $this->feedService->markAllBellNotificationsRead($userId, $this->resolveLocale($request));

        return $this->renderDrawerHtmlResponse($request, $userId);
    }

    private function renderDrawerHtmlResponse(ServerRequestInterface $request, int $userId): ResponseInterface
    {
        if ($this->twig === null) {
            return $this->responseFactory->createResponse(503);
        }

        $lang = $this->resolveLocale($request);
        $items = $this->feedService->getBellDrawerItems($lang, $userId, 25);
        $unreadCount = $this->feedService->countUnreadBellNotifications($lang, true, $userId);
        $basePath = $this->resolveBasePath($request);
        $routeSuffix = $this->isPanelRequest($request, $basePath) ? '/system/notifications' : '/notifications';
        $allHref = $basePath . $routeSuffix;

        $html = $this->twig->render('notifications/partials/user_notifications_drawer_body.twig', [
            'notifications' => $items,
            'unread_count'  => $unreadCount,
            'base_path'     => $basePath,
            'all_url'       => $allHref,
        ]);

        $badgeLabel = $unreadCount > 99 ? '99+' : (string) $unreadCount;
        $badgeOob = $unreadCount > 0
            ? sprintf(
                '<span id="topbar-notifications-badge" hx-swap-oob="outerHTML" '
                . 'class="badge bg-red text-white rounded-pill topbar-action-badge">%s</span>',
                $badgeLabel
            )
            : '<span id="topbar-notifications-badge" hx-swap-oob="outerHTML" class="d-none"></span>';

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

    private function resolveLocale(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('locale') ?? $request->getAttribute('current_locale');

        return (is_string($attr) && trim($attr) !== '') ? trim($attr) : '*';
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

    private function isPanelRequest(ServerRequestInterface $request, string $basePath): bool
    {
        if ($basePath === '/panel') {
            return true;
        }
        $tierAttr = $request->getAttribute('active_tier');
        if ($tierAttr instanceof AppTier) {
            return $tierAttr->isControlPlane();
        }

        return (new TierPrefixResolver())->resolveTier()->isControlPlane() && $basePath === '';
    }
}
