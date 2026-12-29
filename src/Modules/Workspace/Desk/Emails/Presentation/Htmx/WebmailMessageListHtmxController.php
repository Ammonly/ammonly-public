<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Http\HtmxTriggerResponder;

use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailMessageService;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailSearchCriteriaDto;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Service\SpecialFolderPathResolver;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;
use App\Modules\Workspace\Desk\Emails\Domain\Model\MailFolderDto;

/**
 * HTMX Partial Controller for Folder Message Listing, Filtering, and Pagination.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Htmx
 */
final readonly class WebmailMessageListHtmxController
{
    /**
     * WebmailMessageListHtmxController constructor.
     *
     * @param TwigEnvironment          $twig            Twig template renderer.
     * @param CurrentUser              $currentUser     Authenticated platform user.
     * @param ResponseFactoryInterface $responseFactory PSR-17 response factory.
     * @param WebmailAuthService       $authService     Mailbox authentication service.
     * @param WebmailMessageService    $messageService  Message persistence and protocol service.
     */
    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        private WebmailMessageService $messageService
    ) {
    }

    /**
     * Renders message list partial for a folder with pagination and filters.
     */
    public function messagesList(ServerRequestInterface $request): ResponseInterface
    {
        $userId = (int) $this->currentUser->getId();
        if ($userId <= 0) {
            return $this->htmlResponse('Unauthorized.', 401);
        }

        $params = $request->getQueryParams();
        $mailboxId = (int) ($params['mailbox_id'] ?? 0);
        $folder    = trim((string) ($params['folder'] ?? ''));
        if ($folder === '') {
            $folder = 'INBOX';
        }
        $page      = max(1, (int) ($params['page'] ?? 1));
        $filter    = (string) ($params['filter'] ?? 'all');
        $search    = (string) ($params['q'] ?? '');

        $mailboxes = $this->authService->getUserMailboxes($userId);
        $resolvedMailbox = $this->resolveTargetMailbox($mailboxes, $mailboxId, $userId);
        if ($resolvedMailbox instanceof ResponseInterface) {
            return $resolvedMailbox;
        }
        $mailboxId = $resolvedMailbox;
        $activeMailbox = $this->findMailboxById($mailboxes, $mailboxId);
        $archiveFolder = (new SpecialFolderPathResolver())->resolveArchive($activeMailbox);
        $isArchiveFolder = strcasecmp($folder, $archiveFolder) === 0;
        $folderContext = MailFolderDto::resolveHeaderContext($activeMailbox, $folder);
        $this->unlockSession();

        $criteria = $this->buildSearchCriteria($params, $folder, $filter, $search);

        $isExplicitRefresh = ($params['refresh'] ?? '') === '1';
        $forceRefresh = $isExplicitRefresh || ($params['bg_sync'] ?? '') === '1';
        $prevTotal = isset($params['prev_total']) ? (int) $params['prev_total'] : null;
        $fetched = $this->loadMessagesOrAbort($mailboxId, $userId, $criteria, $page, $forceRefresh);

        return $fetched instanceof ResponseInterface
            ? $fetched
            : $this->renderLoadedMessagesList(
                $fetched,
                [
                    'page'                => $page,
                    'mailbox_id'          => $mailboxId,
                    'folder'              => $folder,
                    'is_archive_folder'   => $isArchiveFolder,
                    'filter'              => $filter,
                    'search'              => $search,
                    'criteria'            => $criteria,
                    ...$folderContext,
                ],
                $isExplicitRefresh,
                $prevTotal
            );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function buildSearchCriteria(
        array $params,
        string $folder,
        string $filter,
        string $search
    ): MailSearchCriteriaDto {
        $sortField = strtolower(trim((string) ($params['sort_field'] ?? 'date')));
        if (!in_array($sortField, ['date', 'from', 'subject', 'size'], true)) {
            $sortField = 'date';
        }
        $sortDir = strtolower(trim((string) ($params['sort_dir'] ?? 'desc'))) === 'asc' ? 'asc' : 'desc';
        $listMode = strtolower(trim((string) ($params['list_mode'] ?? 'list'))) === 'threads' ? 'threads' : 'list';

        $minSize = isset($params['min_size']) && (int) $params['min_size'] > 0 ? (int) $params['min_size'] : null;
        $maxSize = isset($params['max_size']) && (int) $params['max_size'] > 0 ? (int) $params['max_size'] : null;

        return new MailSearchCriteriaDto(
            folder: $folder,
            query: $search !== '' ? $search : null,
            from: $this->nonEmptyParam($params, 'from'),
            subject: $this->nonEmptyParam($params, 'subject'),
            isUnreadOnly: $filter === 'unread' || ($params['unread'] ?? '') === '1',
            isFlaggedOnly: $filter === 'flagged' || ($params['flagged'] ?? '') === '1',
            hasAttachmentsOnly: $filter === 'attachments' || ($params['has_attachments'] ?? '') === '1',
            sortField: $sortField,
            sortDirection: $sortDir,
            sinceDate: $this->nonEmptyParam($params, 'date_from'),
            to: $this->nonEmptyParam($params, 'to'),
            cc: $this->nonEmptyParam($params, 'cc'),
            body: $this->nonEmptyParam($params, 'body'),
            beforeDate: $this->nonEmptyParam($params, 'date_to'),
            minSizeKb: $minSize,
            maxSizeKb: $maxSize,
            isAnsweredOnly: $filter === 'answered' || ($params['answered'] ?? '') === '1',
            listMode: $listMode
        );
    }

    /**
     * @param array<string, mixed> $params
     */
    private function nonEmptyParam(array $params, string $key): ?string
    {
        $val = trim((string) ($params[$key] ?? ''));

        return $val !== '' ? $val : null;
    }

    /**
     * @param array{messages: array<int, mixed>, total: int, error: string|null, is_cached: bool} $fetched
     * @param array<string, mixed>                                                                $viewVars
     */
    private function renderLoadedMessagesList(
        array $fetched,
        array $viewVars,
        bool $isRefresh,
        ?int $prevTotal
    ): ResponseInterface {
        $html = $this->twig->render('mail/webmail/partials/messages_list.twig', [
            'messages'            => $fetched['messages'],
            'total'               => $fetched['total'],
            'page'                => $viewVars['page'],
            'mailbox_id'          => $viewVars['mailbox_id'],
            'folder'              => $viewVars['folder'],
            'is_archive_folder'   => (bool) ($viewVars['is_archive_folder'] ?? false),
            'mailbox_email'       => (string) ($viewVars['mailbox_email'] ?? ''),
            'mailbox_short_name'  => (string) ($viewVars['mailbox_short_name'] ?? ''),
            'folder_display_name' => (string) ($viewVars['folder_display_name'] ?? ''),
            'folder_icon'         => (string) ($viewVars['folder_icon'] ?? ''),
            'filter'              => $viewVars['filter'],
            'search'            => $viewVars['search'],
            'criteria'          => $viewVars['criteria'],
            'error'             => $fetched['error'],
            'is_cached'         => $fetched['is_cached'],
            'folder_unseen'     => $fetched['folder_unseen'] ?? null,
        ]);

        $response = $this->htmlResponse($html);
        if ($isRefresh) {
            $toast = $this->buildRefreshToast($fetched['error'], $fetched['total'], $prevTotal);
            $response = HtmxTriggerResponder::withTriggers($response, ['webmailRefreshResult' => $toast]);
        }

        return $response;
    }

    /**
     * @param array<\App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox> $mailboxes
     */
    private function resolveTargetMailbox(array $mailboxes, int $mailboxId, int $userId): int|ResponseInterface
    {
        if ($mailboxId <= 0) {
            if ($mailboxes !== []) {
                return $mailboxes[0]->id;
            }
            $this->unlockSession();
            $html = $this->twig->render('mail/webmail/partials/empty_list.twig', [
                'message' => 'No connected mailboxes found.',
            ]);

            return $this->htmlResponse($html);
        }

        return $this->userCanAccessMailbox($mailboxes, $mailboxId, $userId)
            ? $mailboxId
            : $this->htmlResponse('Access to mailbox is forbidden.', 403);
    }

    /**
     * @return array{messages: array<mixed>, total: int, is_cached: bool, error: ?string}|ResponseInterface
     */
    private function loadMessagesOrAbort(
        int $mailboxId,
        int $userId,
        MailSearchCriteriaDto $criteria,
        int $page,
        bool $isRefresh
    ): array|ResponseInterface {
        try {
            $data = $this->messageService->fetchMessages($mailboxId, $userId, $criteria, $page, 25, $isRefresh);

            return [
                'messages'      => $data['messages'],
                'total'         => $data['total'],
                'is_cached'     => (bool) ($data['is_cached'] ?? false),
                'folder_unseen' => isset($data['folder_unseen']) && is_int($data['folder_unseen'])
                    ? $data['folder_unseen']
                    : null,
                'error'         => null,
            ];
        } catch (WebmailAuthException) {
            return $this->htmlResponse('Access to mailbox is forbidden.', 403);
        } catch (Exception $e) {
            $handled = $this->handleFetchError($e, $mailboxId, $isRefresh);

            return $handled['redirectResponse'] ?? [
                'messages'  => [],
                'total'     => 0,
                'is_cached' => false,
                'error'     => $handled['error'],
            ];
        }
    }

    /**
     * @param array<UserMailbox> $mailboxes
     */
    private function findMailboxById(array $mailboxes, int $mailboxId): ?UserMailbox
    {
        foreach ($mailboxes as $mailbox) {
            if ($mailbox->id === $mailboxId) {
                return $mailbox;
            }
        }

        return null;
    }

    /**
     * @param array<\App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox> $mailboxes
     */
    private function userCanAccessMailbox(array $mailboxes, int $mailboxId, int $userId): bool
    {
        foreach ($mailboxes as $mailbox) {
            if ($mailbox->id === $mailboxId) {
                return $mailbox->owner === $userId
                    || $mailbox->isShared
                    || in_array($userId, $mailbox->coOwners, true);
            }
        }

        return false;
    }

    /**
     * @return array{error: string, redirectResponse: ?ResponseInterface}
     */
    private function handleFetchError(Exception $e, int $mailboxId, bool $isRefresh): array
    {
        $msg = $e->getMessage();
        $isDecryptionError = str_contains($msg, 'Decryption failed')
            || str_contains($msg, 'authentication tag mismatch');
        $isAuthError = $isDecryptionError || str_contains(strtolower($msg), 'auth');
        $syncStatus = $isAuthError ? 'auth_error' : 'connection_error';
        $this->authService->updateMailboxSyncStatus($mailboxId, $syncStatus);

        if (!$isRefresh) {
            $basePath = (string) getenv('APP_TIER') !== ''
                ? (new \App\Core\Tier\Application\Service\TierPrefixResolver())->resolveTier()->baseUri()
                : '';
            $response = $this->responseFactory->createResponse(200);
            $redirect = $response->withHeader('HX-Redirect', $basePath . '/mail?view=hub&mailbox_id=' . $mailboxId);
            return ['error' => 'Mailbox connection error.', 'redirectResponse' => $redirect];
        }

        error_log('[WebmailMessageListHtmxController] fetchMessages failed: ' . $msg);
        $error = $isDecryptionError
            ? 'Mailbox authentication failed: credentials could not be decrypted. Please re-authenticate.'
            : 'Unable to synchronize mailbox messages. Please verify server connectivity.';

        return ['error' => $error, 'redirectResponse' => null];
    }

    /**
     * @return array{type: string, message: string}
     */
    private function buildRefreshToast(?string $error, int $total, ?int $prevTotal): array
    {
        if ($error !== null) {
            return [
                'type' => 'danger',
                'message' => 'Failed to refresh mailbox: ' . $error,
            ];
        }

        if ($prevTotal !== null && $total > $prevTotal) {
            $diff = $total - $prevTotal;
            $msg = $diff === 1 ? 'Fetched 1 new message.' : "Fetched {$diff} new messages.";

            return [
                'type' => 'success',
                'message' => $msg,
            ];
        }

        return [
            'type' => 'info',
            'message' => 'No new messages. Mailbox is up to date.',
        ];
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
