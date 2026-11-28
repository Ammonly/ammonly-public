<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Comments\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Comments\Application\Service\CommentMentionsQueryServiceInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX Controller handling dynamic partial updates for Mentions Inbox.
 *
 * @package App\Modules\Comments\Presentation\Htmx
 */
final readonly class MentionsHtmxController
{
    /**
     * MentionsHtmxController constructor.
     */
    public function __construct(
        private TwigEnvironment $twig,
        private CommentMentionsQueryServiceInterface $mentionsService,
        private Psr17Factory $psr17Factory
    ) {
    }

    /**
     * Renders filtered partial list of mentions.
     */
    public function actionList(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $params = $request->getQueryParams();
        $scope = (string) ($params['scope'] ?? 'unread');
        $query = (string) ($params['q'] ?? '');

        $inbox = $this->mentionsService->getInbox($ctx->actorUserId, $scope, $query, 50, 0, $ctx);

        return $this->renderListResponse($inbox, $scope, $query);
    }

    /**
     * Marks all mentions as read and re-renders stream.
     */
    public function actionMarkAllRead(ServerRequestInterface $request, PermissionContext $ctx): ResponseInterface
    {
        $this->mentionsService->markAllAsRead($ctx->actorUserId);

        $params = $request->getQueryParams();
        $scope = (string) ($params['scope'] ?? 'unread');
        $query = (string) ($params['q'] ?? '');

        $inbox = $this->mentionsService->getInbox($ctx->actorUserId, $scope, $query, 50, 0, $ctx);

        return $this->renderListResponse($inbox, $scope, $query);
    }

    /**
     * Marks a specific mention as read and re-renders stream.
     */
    public function actionMarkRead(
        ServerRequestInterface $request,
        int $commentId,
        PermissionContext $ctx
    ): ResponseInterface {
        $this->mentionsService->markAsReadUpToComment($ctx->actorUserId, $commentId);

        $params = $request->getQueryParams();
        $scope = (string) ($params['scope'] ?? 'unread');
        $query = (string) ($params['q'] ?? '');

        $inbox = $this->mentionsService->getInbox($ctx->actorUserId, $scope, $query, 50, 0, $ctx);

        return $this->renderListResponse($inbox, $scope, $query);
    }

    /**
     * Helper rendering partial list with HTMX trigger header for unread count badge.
     */
    private function renderListResponse(
        mixed $inbox,
        string $scope,
        string $query
    ): ResponseInterface {
        $html = $this->twig->render('modules/comments/partials/mentions_list.twig', [
            'inbox'        => $inbox,
            'active_scope' => $scope,
            'search_query' => $query,
        ]);

        $response = $this->psr17Factory->createResponse(200);
        $response->getBody()->write($html);

        $triggerData = json_encode(['mentionsCountUpdate' => ['count' => $inbox->unreadCount]]);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('HX-Trigger', (string) $triggerData);
    }
}
