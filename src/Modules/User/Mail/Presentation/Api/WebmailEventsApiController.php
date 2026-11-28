<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\User\CurrentUser;

/**
 * Server-Sent Events (SSE) Push Controller for Webmail Live Notifications.
 *
 * @package App\Modules\Mail\Presentation\Api
 */
final readonly class WebmailEventsApiController
{
    use ApiResponseTrait;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CurrentUser $currentUser,
        private WebmailAuthService $authService,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Handles GET /api/v1/mail/events (SSE Stream).
     */
    public function stream(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $ctx = null
    ): ResponseInterface {
        $effectiveCtx = $ctx ?? ($request !== null ? $this->resolvePermissionContext($request) : null);
        $allowed = $this->permissionGuard !== null
            && $effectiveCtx !== null
            && $effectiveCtx->isAuthenticated()
            && $this->permissionGuard->canView($effectiveCtx, 'webmail');
        if (!$allowed) {
            return $this->jsonError($this->responseFactory, 'Access denied to webmail.', 403);
        }

        $userId = (int) $this->currentUser->getId();
        $mailboxes = $this->authService->getUserMailboxes($userId);

        $payload = sprintf(
            ": connected\r\nretry: 60000\r\nevent: initial_state\r\ndata: %s\r\n\r\n",
            json_encode([
                'user_id'         => $userId,
                'mailboxes_count' => count($mailboxes),
                'timestamp'       => time(),
            ])
        );

        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/event-stream; charset=utf-8')
            ->withHeader('Cache-Control', 'no-cache, no-transform')
            ->withHeader('Connection', 'keep-alive')
            ->withHeader('X-Accel-Buffering', 'no');

        $response->getBody()->write($payload);
        return $response;
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }
}
