<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Modules\Mail\Application\Service\WebmailFolderService;
use App\Modules\Mail\Domain\Repository\MailRepositoryInterface;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Handles Webmail HTMX interactions for mailbox-level operations and technical info modals.
 *
 * @package App\Modules\Mail\Presentation\Htmx
 */
final readonly class WebmailMailboxActionsHtmxController
{
    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private WebmailFolderService $folderService,
        private MailRepositoryInterface $mailRepo
    ) {
    }

    /**
     * Handles mailbox reordering via drag-and-drop.
     *
     * @param ServerRequestInterface $request
     * @param Closure(ServerRequestInterface, bool): ResponseInterface $treeRenderer
     * @return ResponseInterface
     */
    public function reorderMailboxes(ServerRequestInterface $request, Closure $treeRenderer): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = (array) $request->getParsedBody();
        $rawIds = $body['mailbox_ids'] ?? $body['mailbox_ids[]'] ?? [];
        if (is_string($rawIds)) {
            $rawIds = explode(',', $rawIds);
        }
        $mailboxIds = array_map(static fn(mixed $id): int => (int) $id, (array) $rawIds);

        if ($mailboxIds !== []) {
            $this->authService->reorderMailboxes($userId, $mailboxIds);
        }

        return $treeRenderer($request, true);
    }

    /**
     * Handles shifting mailbox position up or down.
     *
     * @param ServerRequestInterface $request
     * @param Closure(ServerRequestInterface, bool): ResponseInterface $treeRenderer
     * @return ResponseInterface
     */
    public function moveMailbox(ServerRequestInterface $request, Closure $treeRenderer): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $params = array_merge((array) $request->getQueryParams(), (array) $request->getParsedBody());
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $direction = (string) ($params['direction'] ?? 'up');

        if ($mailboxId > 0 && in_array($direction, ['up', 'down'], true)) {
            $this->authService->moveMailbox($userId, $mailboxId, $direction);
        }

        return $treeRenderer($request, true);
    }

    /**
     * Renders mailbox technical details, quota statistics, and protocol status modal.
     */
    public function mailboxInfoModal(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);

        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $server = $this->mailRepo->findMailServerById($mailbox->mailServerId);
        $quota = $this->folderService->getMailboxQuota($mailboxId, $userId);

        $html = $this->twig->render('mail/webmail/partials/mailbox_info_modal.twig', [
            'mailbox' => $mailbox,
            'server'  => $server,
            'quota'   => $quota,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Renders mailbox unassign confirmation modal.
     */
    public function unassignMailboxModal(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);

        try {
            $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        } catch (Exception) {
            return $this->htmlResponse('');
        }

        $html = $this->twig->render('mail/webmail/partials/mailbox_unassign_modal.twig', [
            'mailbox' => $mailbox,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Handles unassigning mailbox from current user.
     *
     * @param ServerRequestInterface $request
     * @param Closure(ServerRequestInterface, bool): ResponseInterface $treeRenderer
     * @return ResponseInterface
     */
    public function unassignMailboxConfirm(ServerRequestInterface $request, Closure $treeRenderer): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = (array) $request->getParsedBody();
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);

        if ($mailboxId > 0) {
            $this->authService->unassignMailbox($mailboxId, $userId);
        }

        $response = $treeRenderer($request, false);
        $payload = [
            'mailbox_id' => $mailboxId,
            'message'    => 'Mailbox unassigned successfully.',
            'type'       => 'success',
        ];

        $trigger = json_encode([
            'webmailMailboxUnassigned' => $payload,
            'mailFoldersChanged'       => true,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $response->withHeader('HX-Trigger', $trigger);
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);
        return $response;
    }

    private function unlockSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }
}
