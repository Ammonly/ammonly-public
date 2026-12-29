<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\HtmxTriggerResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use App\Modules\Workspace\Desk\Emails\Application\Contract\EmailContextWorkspaceResolverInterface;
use App\Modules\Workspace\Desk\Emails\Application\Service\Encoding\MailCharsetConverter;
use App\Modules\Workspace\Desk\Emails\Application\Service\Message\WebmailRichContentInspector;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Service\SpecialFolderPathResolver;
use Exception;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface, UploadedFileInterface};
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/** HTMX Partial Controller for Single/Bulk Message Actions, Folder Maintenance, and .eml Import. */
final readonly class WebmailMessageActionHtmxController
{
    private const string FLAG_FLAGGED = '\\Flagged';
    private const int MAX_EML_IMPORT_BYTES = 26214400; // 25 MB

    public function __construct(
        private TwigEnvironment $twig, private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory, private WebmailAuthService $authService,
        private WebmailMessageService $messageService,
        private ?EmailContextWorkspaceResolverInterface $crmResolver = null,
    ) {
    }

    /** Toggles flag (\Flagged or \Seen) for a message. */
    public function toggleFlag(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        $body   = RequestValidationService::extractBody($request);

        $mailboxId = (int) ($body['mailbox_id'] ?? 0);
        $folder    = (string) ($body['folder'] ?? 'INBOX');
        $uid       = (string) ($body['uid'] ?? '');
        $flag      = (string) ($body['flag'] ?? self::FLAG_FLAGGED);
        $add       = (bool) ($body['add'] ?? true);

        if ($mailboxId > 0 && $uid !== '') {
            try {
                $this->messageService->setFlags($mailboxId, $userId, $folder, [$uid], [$flag], $add);
            } catch (Exception $e) {
                error_log('[WebmailMessageActionHtmxController] toggleFlag failed: ' . $e->getMessage());
            }
        }

        return $this->responseFactory->createResponse(204);
    }

    /** Handles single, bulk, or folder-level message actions. */
    public function messageAction(ServerRequestInterface $request): ResponseInterface
    {
        $userId          = (int) $this->currentUser->getId();
        $body            = RequestValidationService::extractBody($request);
        $mailboxId       = (int) ($body['mailbox_id'] ?? 0);
        $targetMailboxId = isset($body['target_mailbox_id']) ? (int) $body['target_mailbox_id'] : $mailboxId;
        $folder          = (string) ($body['folder'] ?? 'INBOX');
        $action          = (string) ($body['action'] ?? '');
        $keyword         = (string) ($body['keyword'] ?? '$Important');
        $targetFolder    = (string) ($body['target_folder'] ?? '');
        $filter          = (string) ($body['filter'] ?? 'all');
        $allScope        = !empty($body['all_scope']) || !empty($body['all_pages']);

        if (in_array($action, ['mark_folder_read', 'compact_folder', 'empty_folder'], true)) {
            return $this->executeFolderLevelAction($action, $mailboxId, $userId, $folder);
        }

        try {
            $uids = $this->resolveActionUids($body, $allScope, $mailboxId, $userId, $folder, $filter);
            $mailbox = null;
            if ($uids !== []) {
                $mailbox = $this->applyAction($action, $userId, [
                    'mailbox_id'        => $mailboxId,
                    'target_mailbox_id' => $targetMailboxId,
                    'folder'            => $folder,
                    'target_folder'     => $targetFolder,
                    'keyword'           => $keyword,
                ], $uids);
            }
            $html = $this->renderActionResultHtml($action, $body, $mailboxId, $userId, $folder, $uids, $mailbox);
        } catch (Exception $e) {
            error_log('[WebmailMessageActionHtmxController] messageAction failed: ' . $e->getMessage());
            return $this->renderToastTriggerResponse('danger', 'Message operation failed on mail server.', 422)
                ->withHeader('HX-Reswap', 'none');
        }

        return $this->htmlResponse($html)->withHeader('HX-Trigger', 'webmailMessageActionCompleted');
    }

    /** Imports one or more uploaded RFC 822 (.eml) files into the active mailbox folder. */
    public function importMessages(ServerRequestInterface $request): ResponseInterface
    {
        $userId    = (int) $this->currentUser->getId();
        $body      = RequestValidationService::extractBody($request);
        $params    = $request->getQueryParams();
        $mailboxId = (int) ($body['mailbox_id'] ?? $params['mailbox_id'] ?? 0);
        $folder    = trim((string) ($body['folder'] ?? $params['folder'] ?? 'INBOX')) ?: 'INBOX';

        $files = $this->collectUploadedEmlFiles($request->getUploadedFiles());
        if ($mailboxId <= 0 || $files === []) {
            return $this->renderToastTriggerResponse('warning', 'Select at least one valid .eml file to import.', 422);
        }

        try {
            $importedCount = $this->importUploadedEmlBatch($files, $mailboxId, $userId, $folder);
        } catch (Exception $e) {
            error_log('[WebmailMessageActionHtmxController] importMessages failed: ' . $e->getMessage());
            return $this->renderToastTriggerResponse('danger', 'Failed to import .eml message archive.', 400);
        }

        $isSuccess = $importedCount > 0;
        $msg = $this->formatImportSummaryMessage($importedCount);

        return $this->renderToastTriggerResponse(
            $isSuccess ? 'success' : 'warning',
            $msg,
            $isSuccess ? 200 : 422,
            $isSuccess
        );
    }

    /** @param list<\Psr\Http\Message\UploadedFileInterface> $files */
    private function importUploadedEmlBatch(array $files, int $mailboxId, int $userId, string $folder): int
    {
        $imported = 0;
        foreach ($files as $file) {
            $size = (int) ($file->getSize() ?? 0);
            if ($file->getError() === UPLOAD_ERR_OK && $size > 0 && $size <= self::MAX_EML_IMPORT_BYTES) {
                $rawContent = (string) $file->getStream();
                if ($this->messageService->importRawMessage($mailboxId, $userId, $folder, $rawContent) !== null) {
                    $imported++;
                }
            }
        }

        return $imported;
    }

    private function formatImportSummaryMessage(int $importedCount): string
    {
        if ($importedCount === 0) {
            return 'No valid .eml messages were imported.';
        }

        return $importedCount === 1
            ? 'Imported 1 message (.eml).'
            : sprintf('Imported %d messages (.eml).', $importedCount);
    }

    private function executeFolderLevelAction(
        string $action,
        int $mailboxId,
        int $userId,
        string $folder
    ): ResponseInterface {
        if ($mailboxId <= 0 || $folder === '') {
            return $this->renderToastTriggerResponse('danger', 'Invalid folder action parameters.', 400);
        }

        try {
            $toastMsg = match ($action) {
                'mark_folder_read' => sprintf(
                    'Marked %d unread messages as read.',
                    $this->messageService->markFolderAsRead($mailboxId, $userId, $folder)
                ),
                'compact_folder' => (function () use ($mailboxId, $userId, $folder): string {
                    $this->messageService->compactFolder($mailboxId, $userId, $folder);
                    return 'Folder compacted successfully.';
                })(),
                'empty_folder' => sprintf(
                    'Removed %d messages from folder.',
                    $this->messageService->emptyFolder($mailboxId, $userId, $folder)
                ),
                default => 'Folder updated.',
            };

            return $this->renderToastTriggerResponse('success', $toastMsg, 200, true);
        } catch (Exception $e) {
            error_log('[WebmailMessageActionHtmxController] folderAction failed: ' . $e->getMessage());
            return $this->renderToastTriggerResponse('danger', 'Folder maintenance operation failed.', 500);
        }
    }

    /**
     * @param array<string, mixed> $uploadedFiles
     * @return list<UploadedFileInterface>
     */
    private function collectUploadedEmlFiles(array $uploadedFiles): array
    {
        $collected = [];
        foreach ($uploadedFiles as $entry) {
            if ($entry instanceof UploadedFileInterface) {
                $collected[] = $entry;
            } elseif (is_array($entry)) {
                $collected = array_merge($collected, $this->collectUploadedEmlFiles($entry));
            }
        }

        return $collected;
    }

    private function renderToastTriggerResponse(
        string $type,
        string $message,
        int $status = 200,
        bool $refreshList = false
    ): ResponseInterface {
        $triggers = [
            'webmailRefreshResult' => ['type' => $type, 'message' => $message],
        ];
        if ($refreshList) {
            $triggers['webmailMessageActionCompleted'] = ['refreshed' => true];
        }

        return HtmxTriggerResponder::withTriggers($this->htmlResponse('', $status), $triggers);
    }

    /**
     * @param array<string, mixed> $context
     * @param list<string>         $uids
     */
    private function applyAction(string $action, int $userId, array $context, array $uids): UserMailbox
    {
        $mailboxId = (int) ($context['mailbox_id'] ?? 0);
        $targetMailboxId = (int) ($context['target_mailbox_id'] ?? $mailboxId);
        $folder = (string) ($context['folder'] ?? 'INBOX');
        $targetFolder = (string) ($context['target_folder'] ?? '');
        $keyword = (string) ($context['keyword'] ?? '$Important');

        $mailbox = $this->authService->getMailboxForUser($mailboxId, $userId);
        $folderResolver = new SpecialFolderPathResolver();
        $spamFolder = $folderResolver->resolveSpam($mailbox);
        $archiveFolder = $folderResolver->resolveArchive($mailbox);
        match ($action) {
            'trash'   => $this->messageService->deleteMessages($mailboxId, $userId, $folder, $uids),
            'spam'    => $this->messageService->moveMessages($mailboxId, $userId, $folder, $spamFolder, $uids),
            'archive' => $this->messageService->moveMessages($mailboxId, $userId, $folder, $archiveFolder, $uids),
            'move'    => $this->executeMoveAction($targetFolder, $targetMailboxId, $mailboxId, $userId, $folder, $uids),
            'copy'    => $targetFolder !== ''
                ? $this->messageService->copyMessages($mailboxId, $userId, $folder, $targetFolder, $uids)
                : null,
            'read', 'mark_read'     => $this->messageService->setFlags(
                $mailboxId, $userId, $folder, $uids, ['\\Seen'], true
            ),
            'unread', 'mark_unread' => $this->messageService->setFlags(
                $mailboxId, $userId, $folder, $uids, ['\\Seen'], false
            ),
            'flag'    => $this->messageService->setFlags(
                $mailboxId, $userId, $folder, $uids, [self::FLAG_FLAGGED], true
            ),
            'unflag'  => $this->messageService->setFlags(
                $mailboxId, $userId, $folder, $uids, [self::FLAG_FLAGGED], false
            ),
            'label'   => $this->messageService->setFlags($mailboxId, $userId, $folder, $uids, [$keyword], true),
            'unlabel' => $this->messageService->setFlags($mailboxId, $userId, $folder, $uids, [$keyword], false),
            default   => null,
        };

        return $mailbox;
    }

    /** @param array<string, mixed> $body @param list<string> $uids */
    private function renderActionResultHtml(
        string $action, array $body, int $mailboxId, int $userId, string $folder, array $uids, ?UserMailbox $mbox = null
    ): string {
        if (in_array($action, ['trash', 'spam', 'archive', 'move'], true)) {
            return $this->twig->render('mail/webmail/partials/empty_preview.twig', [
                'message' => 'Select a message from the list to preview.',
            ]);
        }
        if (count($uids) === 1 && !empty($body['refresh_preview'])) {
            $firstUid = reset($uids);
            return $this->renderRefreshedPreview($mailboxId, $userId, $folder, (string) $firstUid, $mbox);
        }

        return '';
    }

    private function renderRefreshedPreview(
        int $mailboxId, int $userId, string $folder, string $singleUid, ?UserMailbox $mailbox = null
    ): string {
        try {
            $detail = $this->messageService->getMessageDetail($mailboxId, $userId, $folder, $singleUid, false);
            $classification = $this->crmResolver?->classifySender((string) $detail->summary->fromEmail) ?? [
                'is_internal' => false, 'is_known' => false, 'type' => 'unknown',
                'type_label' => 'Unknown', 'name' => null,
            ];
            $cleanFrom = $this->messageService->normalizeSenderEmail((string) $detail->summary->fromEmail);
            $isTrusted = $cleanFrom !== '' && $this->messageService->isSenderImagesTrusted($userId, $cleanFrom);
            return $this->twig->render('mail/webmail/partials/message_preview.twig', [
                'detail'                => $detail,
                'mailbox_id'            => $mailboxId,
                'folder'                => $folder,
                'uid'                   => $singleUid,
                'allow_images'          => $isTrusted,
                'sender_classification' => $classification,
                'rich_content'          => (new WebmailRichContentInspector())->inspect($detail),
                'view_format'           => 'html',
                'paper_theme'           => 'auto',
                'supported_charsets'    => MailCharsetConverter::SUPPORTED_OVERRIDE_CHARSETS,
                'reader_dir'            => 'auto',
                'target_folders'        => (new SpecialFolderPathResolver())->flattenTargetFolders($mailbox),
            ]);
        } catch (Exception $e) {
            error_log('[WebmailMessageActionHtmxController] preview refresh error: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string>
     */
    private function resolveActionUids(
        array $body,
        bool $allScope,
        int $mailboxId,
        int $userId,
        string $folder,
        string $filter
    ): array {
        $uids = [];
        if ($allScope && $mailboxId > 0) {
            $criteria = match ($filter) {
                'unread'      => new MailSearchCriteriaDto(folder: $folder, isUnreadOnly: true),
                'flagged'     => new MailSearchCriteriaDto(folder: $folder, isFlaggedOnly: true),
                'attachments' => new MailSearchCriteriaDto(folder: $folder, hasAttachmentsOnly: true),
                'answered'    => new MailSearchCriteriaDto(folder: $folder, isAnsweredOnly: true),
                default       => new MailSearchCriteriaDto(folder: $folder),
            };
            $uids = $this->messageService->getAllFolderUids($mailboxId, $userId, $folder, $criteria);
        } elseif (isset($body['uids']) && is_array($body['uids'])) {
            $uids = array_map('strval', $body['uids']);
        } elseif (isset($body['uid']) && $body['uid'] !== '') {
            $uids = [(string) $body['uid']];
        }

        return $uids;
    }

    /** @param array<string> $uids */
    private function executeMoveAction(
        string $targetFolder,
        int $targetMailboxId,
        int $mailboxId,
        int $userId,
        string $folder,
        array $uids
    ): void {
        if ($targetFolder === '') {
            return;
        }
        if ($targetMailboxId > 0 && $targetMailboxId !== $mailboxId) {
            $this->messageService->moveMessagesCrossMailbox(
                $mailboxId, $targetMailboxId, $userId, $folder, $targetFolder, $uids
            );
            return;
        }
        $this->messageService->moveMessages($mailboxId, $userId, $folder, $targetFolder, $uids);
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);
        return $response;
    }
}
