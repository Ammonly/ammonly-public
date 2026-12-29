<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailFolderService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;
use App\Modules\Workspace\Desk\Emails\Domain\Service\SpecialFolderPathResolver;
use Closure;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Handles Webmail HTMX interactions for folder creation, editing, and deletion modals.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Htmx
 */
final readonly class WebmailFolderModalsHtmxController
{
    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private WebmailFolderService $folderService
    ) {
    }

    /**
     * Renders folder creation / nesting / renaming modal.
     */
    public function folderModal(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $folderPath = (string) ($params['folder'] ?? '');
        $mode = (string) ($params['mode'] ?? 'create');

        $folders = $this->flattenFolderTree($this->folderService->getMailboxFolders($mailboxId, $userId, true));

        $html = $this->twig->render('mail/webmail/partials/folder_modal.twig', [
            'mailbox_id'  => $mailboxId,
            'folder_path' => $folderPath,
            'mode'        => $mode,
            'folders'     => $folders,
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Renders folder delete confirmation modal with target folder selection.
     */
    public function deleteFolderModal(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $this->unlockSession();
        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $folderPath = (string) ($params['folder'] ?? '');

        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $tree = $this->folderService->getMailboxFolders($mailboxId, $userId, true);
        $flat = $this->flattenFolderTree($tree);

        // Filter out folder being deleted and its subfolders
        $available = array_filter(
            $flat,
            static fn(MailFolderDto $f): bool =>
                $f->path !== $folderPath && !str_starts_with($f->path, $folderPath . '/')
        );

        $defaultTrash = (new SpecialFolderPathResolver())->resolveTrash($mailbox, $flat);
        $html = $this->twig->render('mail/webmail/partials/folder_delete_modal.twig', [
            'mailbox_id'        => $mailboxId,
            'folder_path'       => $folderPath,
            'folder_name'       => basename(str_replace('\\', '/', $folderPath)),
            'default_target'    => $defaultTrash,
            'available_folders' => array_values($available),
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * Handles folder deletion after migrating messages to destination folder.
     *
     * @param ServerRequestInterface $request
     * @param Closure(ServerRequestInterface): ResponseInterface $treeRenderer
     * @return ResponseInterface
     */
    public function deleteFolderConfirm(ServerRequestInterface $request, Closure $treeRenderer): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body = RequestValidationService::extractBody($request);
        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $folderPath = (string) ($body['folder_path'] ?? '');
        $targetFolder = (string) ($body['target_folder'] ?? 'Trash');

        if ($folderPath !== '') {
            $this->folderService->deleteFolderWithMigration($mailboxId, $userId, $folderPath, $targetFolder);
        }

        $response = $treeRenderer($request);
        return $response->withHeader('HX-Trigger', 'mailFoldersChanged');
    }

    /**
     * Recursively flattens hierarchical folder tree into array.
     *
     * @param array<int, MailFolderDto> $nodes
     * @return array<int, MailFolderDto>
     */
    public function flattenFolderTree(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            $result[] = $node;
            if ($node->hasChildren()) {
                $children = $this->flattenFolderTree($node->children);
                foreach ($children as $child) {
                    $result[] = $child;
                }
            }
        }
        return $result;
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
