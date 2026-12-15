<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Mail\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Mail\Application\Service\WebmailAuthService;
use App\Modules\Mail\Application\Service\WebmailFolderService;
use App\Modules\Mail\Domain\Model\MailFolderDto;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Exception;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Handles Webmail HTMX interactions for folder management and trees.
 *
 * @package App\Modules\Mail\Presentation\Htmx
 */
final readonly class WebmailFoldersHtmxController
{
    private const string TEMPLATE_ALERT = 'mail/webmail/partials/alert.twig';
    private WebmailMailboxActionsHtmxController $mailboxActionsController;
    private WebmailFolderModalsHtmxController $folderModalsController;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private WebmailFolderService $folderService,
        ?WebmailMailboxActionsHtmxController $mailboxActionsController = null,
        ?WebmailFolderModalsHtmxController $folderModalsController = null
    ) {
        $this->mailboxActionsController = $mailboxActionsController ?? new WebmailMailboxActionsHtmxController(
            $this->twig,
            $this->currentUser,
            $this->responseFactory,
            $this->authService,
            $this->folderService
        );
        $this->folderModalsController = $folderModalsController ?? new WebmailFolderModalsHtmxController(
            $this->twig,
            $this->currentUser,
            $this->responseFactory,
            $this->authService,
            $this->folderService
        );
    }

    /**
     * Renders multi-account folder tree partial (defaults to cache-first on GET unless sync/refresh is requested).
     */
    public function foldersTree(ServerRequestInterface $request, ?bool $preferCache = null): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $useCache = $preferCache ?? $this->resolveDefaultPreferCache($request->getMethod(), $params);
        $folderTree = $this->folderService->buildMultiAccountFolderTree($userId, $useCache);
        $activeMailboxId = $this->resolveActiveMailboxId($params, $folderTree);
        $activeFolder = trim((string) ($params['folder'] ?? '')) ?: 'INBOX';
        $expandedMailboxIds = $this->resolveExpandedMailboxIds(
            (string) ($params['expanded_ids'] ?? ''),
            $activeMailboxId
        );

        $html = $this->twig->render('mail/webmail/partials/folders_tree.twig', [
            'folder_tree'          => $folderTree,
            'active_mailbox_id'    => $activeMailboxId,
            'active_folder'        => $activeFolder,
            'expanded_mailbox_ids' => $expandedMailboxIds,
        ]);

        return $this->htmlResponse($html);
    }

    /** @param array<string, mixed> $params */
    private function resolveDefaultPreferCache(string $method, array $params): bool
    {
        $sync = strtolower(trim((string) ($params['sync'] ?? $params['refresh'] ?? '')));
        $forceLive = $sync === '1' || $sync === 'true' || (($params['prefer_cache'] ?? null) === '0');

        return !$forceLive && (strtoupper($method) === 'GET' || (($params['prefer_cache'] ?? null) === '1'));
    }

    /**
     * @param array<string, mixed> $params
     * @param array<int, array<string, mixed>> $folderTree
     */
    private function resolveActiveMailboxId(array $params, array $folderTree): ?int
    {
        $raw = $params['mailbox_id'] ?? $params['active_mailbox_id'] ?? null;
        if ($raw !== null) {
            return (int) $raw;
        }

        return $folderTree !== [] ? $folderTree[0]['mailbox']->id : null;
    }

    /** @return list<int> */
    private function resolveExpandedMailboxIds(string $rawExpandedIds, ?int $activeMailboxId): array
    {
        $mapped = array_map('intval', explode(',', $rawExpandedIds));
        $ids = array_values(array_filter($mapped, static fn(int $id): bool => $id > 0));
        if ($activeMailboxId !== null && !in_array($activeMailboxId, $ids, true)) {
            $ids[] = $activeMailboxId;
        }

        return $ids;
    }

    /**
     * Renders folder tree partial for a single mailbox account asynchronously.
     */
    public function accountFolders(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $activeFolder = trim((string) ($params['folder'] ?? ''));
        if ($activeFolder === '') {
            $activeFolder = 'INBOX';
        }

        try {
            $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        } catch (Exception) {
            $html = $this->twig->render(self::TEMPLATE_ALERT, [
                'type'    => 'danger',
                'class'   => 'small px-3 py-2',
                'message' => 'Mailbox not found or unauthorized.',
            ]);
            return $this->htmlResponse($html);
        }

        $sync = (string) ($params['sync'] ?? '');
        $preferCache = ($sync !== '1' && $sync !== 'true');
        $accountNode = $this->folderService->buildSingleAccountFolderTree($mailbox, $preferCache);

        $activeMailboxId = isset($params['active_mailbox_id'])
            ? (int) $params['active_mailbox_id']
            : $mailboxId;

        if ($accountNode['error'] !== null && empty($accountNode['folders']) && $mailboxId === $activeMailboxId) {
            $isAuth = str_contains(strtolower($accountNode['error']), 'auth');
            $this->authService->updateMailboxSyncStatus($mailboxId, $isAuth ? 'auth_error' : 'connection_error');
            $basePath = '';
            $rx = '#^/(' . implode('|', TierRegistry::names()) . ')(?=/|$)#';
            if (preg_match($rx, $request->getUri()->getPath(), $m) === 1) {
                $basePath = '/' . $m[1];
            } elseif ((string) getenv('APP_TIER') !== '') {
                $basePath = (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolveTier()->baseUri();
            }
            $response = $this->responseFactory->createResponse(200);
            return $response->withHeader('HX-Redirect', $basePath . '/mail?view=hub&mailbox_id=' . $mailboxId);
        }

        $html = $this->twig->render('mail/webmail/partials/account_folders.twig', [
            'account'           => $accountNode,
            'active_mailbox_id' => $activeMailboxId,
            'active_folder'     => $activeFolder,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Renders folder creation / nesting / renaming modal.
     */
    public function folderModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->folderModalsController->folderModal($request);
    }

    /**
     * Handles folder creation request.
     */
    public function createFolder(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $name = trim((string) ($body['name'] ?? ''));
        $parent = isset($body['parent']) && $body['parent'] !== '' ? (string) $body['parent'] : null;

        if ($name !== '') {
            $this->folderService->createFolder($mailboxId, $userId, $name, $parent);
        }

        return $this->foldersTree($request);
    }

    /**
     * Handles mailbox reordering via drag-and-drop.
     */
    public function reorderMailboxes(ServerRequestInterface $request): ResponseInterface
    {
        return $this->mailboxActionsController->reorderMailboxes(
            $request,
            fn(ServerRequestInterface $req, bool $cache): ResponseInterface => $this->foldersTree($req, $cache)
        );
    }

    /**
     * Handles shifting mailbox position up or down.
     */
    public function moveMailbox(ServerRequestInterface $request): ResponseInterface
    {
        return $this->mailboxActionsController->moveMailbox(
            $request,
            fn(ServerRequestInterface $req, bool $cache): ResponseInterface => $this->foldersTree($req, $cache)
        );
    }

    /**
     * Handles folder reordering (move up or down, or relative drag-and-drop).
     */
    public function reorderFolder(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $folderPath = (string) ($body['folder_path'] ?? '');
        $targetFolder = (string) ($body['target_folder'] ?? '');
        $position = (string) ($body['position'] ?? '');
        $direction = (string) ($body['direction'] ?? '');

        $success = false;
        if ($folderPath !== '') {
            try {
                if ($targetFolder !== '' && in_array($position, ['before', 'after', 'into'], true)) {
                    $this->folderService->moveFolderRelative(
                        $mailboxId,
                        $userId,
                        $folderPath,
                        $targetFolder,
                        $position
                    );
                } else {
                    $dir = $direction !== '' ? $direction : 'up';
                    $this->folderService->reorderFolder($mailboxId, $userId, $folderPath, $dir);
                }
                $success = true;
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        $preferCache = $success && ($position !== 'into');
        $response = $this->foldersTree($request, $preferCache);
        $payload = $success
            ? ['message' => 'Folder layout updated successfully.', 'type' => 'success']
            : ['message' => 'Failed to move folder.', 'type' => 'danger'];

        $trigger = json_encode(['webmailFolderReordered' => $payload], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $response->withHeader('HX-Trigger', $trigger);
    }

    /**
     * Handles folder nesting / parent folder change.
     */
    public function nestFolder(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $folderPath = (string) ($body['folder_path'] ?? '');
        $newParent = isset($body['new_parent']) && $body['new_parent'] !== ''
            ? (string) $body['new_parent'] : null;

        if ($folderPath !== '') {
            $this->folderService->nestFolder($mailboxId, $userId, $folderPath, $newParent);
        }

        return $this->foldersTree($request);
    }

    /**
     * Handles folder renaming.
     */
    public function renameFolder(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $oldPath = (string) ($body['old_path'] ?? '');
        $newName = trim((string) ($body['new_name'] ?? ''));

        if ($oldPath !== '' && $newName !== '') {
            $this->folderService->renameFolder($mailboxId, $userId, $oldPath, $newName);
        }

        return $this->foldersTree($request);
    }

    /**
     * Handles folder deletion.
     */
    public function deleteFolder(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $folderPath = (string) ($body['folder_path'] ?? '');

        if ($folderPath !== '') {
            $this->folderService->deleteFolder($mailboxId, $userId, $folderPath);
        }

        return $this->foldersTree($request);
    }

    /**
     * Renders folder delete confirmation modal with target folder selection.
     */
    public function deleteFolderModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->folderModalsController->deleteFolderModal($request);
    }

    /**
     * Handles folder deletion after migrating messages to destination folder.
     */
    public function deleteFolderConfirm(ServerRequestInterface $request): ResponseInterface
    {
        return $this->folderModalsController->deleteFolderConfirm(
            $request,
            fn(ServerRequestInterface $req): ResponseInterface => $this->foldersTree($req)
        );
    }

    /**
     * Renders mailbox technical details, quota statistics, and protocol status modal.
     */
    public function mailboxInfoModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->mailboxActionsController->mailboxInfoModal($request);
    }

    /**
     * Renders mailbox unassign confirmation modal.
     */
    public function unassignMailboxModal(ServerRequestInterface $request): ResponseInterface
    {
        return $this->mailboxActionsController->unassignMailboxModal($request);
    }

    /**
     * Handles unassigning mailbox from current user.
     */
    public function unassignMailboxConfirm(ServerRequestInterface $request): ResponseInterface
    {
        return $this->mailboxActionsController->unassignMailboxConfirm(
            $request,
            fn(ServerRequestInterface $req, bool $cache): ResponseInterface => $this->foldersTree($req, $cache)
        );
    }

    /**
     * Recursively flattens hierarchical folder tree into array.
     *
     * @param array<int, MailFolderDto> $nodes
     * @return array<int, MailFolderDto>
     */
    public function flattenFolderTree(array $nodes): array
    {
        return $this->folderModalsController->flattenFolderTree($nodes);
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
