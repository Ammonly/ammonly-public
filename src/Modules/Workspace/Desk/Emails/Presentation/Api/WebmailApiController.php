<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use App\Core\Engine\Application\Security\{PermissionContextFactory, PermissionGuard};
use App\Modules\Workspace\Desk\Emails\Application\Service\{
    WebmailAuthService, WebmailFolderService, WebmailMessageService, WebmailRecipientSearchService,
    WebmailSyncService
};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Identity\Structure\Application\Service\OrganizationDomainService;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard;
use App\Modules\Workspace\Desk\Emails\Domain\Contract\WebmailSenderServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Exception\WebmailAuthException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Yiisoft\User\CurrentUser;

/**
 * REST API Controller for Webmail Headless Operations (/api/v1/mail/webmail/*).
 */
final readonly class WebmailApiController
{
    use ApiResponseTrait;

    public const RECIP_ALL = WebmailRecipientSearchService::RECIP_ALL;
    public const RECIP_CONTACT = WebmailRecipientSearchService::RECIP_CONTACT;
    public const RECIP_COMPANY = WebmailRecipientSearchService::RECIP_COMPANY;
    public const RECIP_USER = WebmailRecipientSearchService::RECIP_USER;
    public const RECIP_PARTNER = WebmailRecipientSearchService::RECIP_PARTNER;

    private const string ERR_ACCESS_DENIED = 'Access denied to webmail.';

    private WebmailMessagesApiController $messagesController;
    private WebmailPasswordApiController $passwordController;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private CurrentUser $currentUser,
        private WebmailAuthService $authService,
        private WebmailFolderService $folderService,
        private WebmailMessageService $messageService,
        private WebmailSenderServiceInterface $senderService,
        private ?WebmailSyncService $syncService = null,
        private ?OrganizationDomainService $organizationDomainService = null,
        private ?WebmailRecipientSearchService $recipientSearchService = null,
        ?WebmailMessagesApiController $messagesController = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        ?WebmailPasswordApiController $passwordController = null,
        private ?WebmailMfaAccessGuard $mfaAccessGuard = null,
    ) {
        $this->messagesController = $messagesController ?? new WebmailMessagesApiController(
            $this->responseFactory, $this->currentUser, $this->authService,
            $this->messageService, $this->senderService, $this->permissionGuard,
        );
        $this->passwordController = $passwordController ?? new WebmailPasswordApiController(
            $this->responseFactory, $this->currentUser, $this->authService, null, $this->mfaAccessGuard,
        );
    }

    /** GET /api/v1/mail/webmail/accounts */
    public function accounts(?ServerRequestInterface $request = null, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeConfiguredGuard($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        $mailboxes = $this->authService->getUserMailboxes((int) $this->currentUser->getId());
        $data = array_map(static fn($m): array => [
            'id' => $m->id, 'name' => $m->name, 'email' => $m->email, 'from_name' => $m->fromName,
            'protocol_type' => $m->protocolType, 'sync_status' => $m->syncStatus, 'last_sync_at' => $m->lastSyncAt,
            'folder_inbox' => $m->folderInbox, 'folder_sent' => $m->folderSent, 'folder_drafts' => $m->folderDrafts,
            'folder_trash' => $m->folderTrash, 'folder_spam' => $m->folderSpam, 'folder_archive' => $m->folderArchive,
        ], $mailboxes);

        return $this->jsonSuccess($this->responseFactory, ['accounts' => $data]);
    }

    /** POST /api/v1/mail/webmail/connect */
    public function connect(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $denied = $this->authorizeConfiguredGuard($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        $body = (new RequestValidationService())->extractSanitizedBody($request);
        $email = (string) ($body['email'] ?? '');
        $password = (string) ($body['password'] ?? '');
        $serverId = (int) ($body['mail_server_id'] ?? 0);
        $remember = (bool) ($body['remember_credentials'] ?? true);

        if ($email === '' || $password === '' || $serverId <= 0) {
            return $this->jsonValidation($this->responseFactory, [
                'email' => ['Email is required.'],
                'password' => ['Password is required.'],
                'mail_server_id' => ['Valid mail server ID is required.'],
            ]);
        }

        $effectiveCtx = $ctx ?? $this->resolvePermissionContext($request);
        $userId = (int) $this->currentUser->getId();
        return $this->executeConnect($userId, $email, $password, $serverId, $remember, $effectiveCtx);
    }

    private function executeConnect(
        int $userId,
        string $email,
        string $password,
        int $serverId,
        bool $remember,
        ?PermissionContext $ctx
    ): ResponseInterface {
        try {
            $this->mfaAccessGuard?->assertNotImpersonated();
            $mailbox = $this->authService->connectAndLinkMailbox(
                $userId, $email, $password, $serverId, $remember, $ctx
            );
            return $this->jsonSuccess($this->responseFactory, [
                'mailbox_id' => $mailbox->id,
                'email' => $mailbox->email,
                'message' => 'Mailbox connected successfully.',
            ]);
        } catch (WebmailAuthException $e) {
            error_log('[WebmailApiController] connect forbidden: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Access denied to mailbox.', 403);
        } catch (Exception $e) {
            error_log('[WebmailApiController] connect failed: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Failed to connect mailbox.', 400);
        }
    }

    /** GET /api/v1/mail/webmail/mailboxes/{id}/folders */
    public function folders(
        int $id,
        ?ServerRequestInterface $request = null,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $denied = $this->authorizeConfiguredGuard($request, $ctx)
            ?? ($request !== null ? $this->guardMailboxMfaUnlock($request, $id) : null);
        if ($denied !== null) {
            return $denied;
        }

        $tree = $this->folderService->buildMultiAccountFolderTree((int) $this->currentUser->getId());
        $targetFolders = [];
        foreach ($tree as $node) {
            if ($node['mailbox']->id === $id) {
                $targetFolders = $node['folders'];
                break;
            }
        }

        return $this->jsonSuccess($this->responseFactory, ['folders' => $targetFolders]);
    }

    /** GET /api/v1/mail/webmail/mailboxes/{id}/messages */
    public function messages(ServerRequestInterface $request, int $id): ResponseInterface
    {
        return $this->authorizeConfiguredGuard($request, null)
            ?? $this->guardMailboxMfaUnlock($request, $id)
            ?? $this->messagesController->messages($request, $id);
    }

    /** GET /api/v1/mail/webmail/mailboxes/{id}/messages/{uid} */
    public function messageDetail(ServerRequestInterface $request, int $id, string $uid): ResponseInterface
    {
        return $this->authorizeConfiguredGuard($request, null)
            ?? $this->guardMailboxMfaUnlock($request, $id)
            ?? $this->messagesController->messageDetail($request, $id, $uid);
    }

    /** GET /api/v1/mail/webmail/mailboxes/{id}/messages/{uid}/parts/{partId} */
    public function downloadAttachment(
        ServerRequestInterface $request,
        int $id,
        string $uid,
        string $partId,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        return $this->authorizeConfiguredGuard($request, $ctx)
            ?? $this->guardMailboxMfaUnlock($request, $id)
            ?? $this->messagesController->downloadAttachment($request, $id, $uid, $partId, $ctx);
    }

    /** GET /api/v1/mail/webmail/mailboxes/{id}/messages/{uid}/attachments-zip */
    public function downloadAttachmentsZip(
        ServerRequestInterface $request,
        int $id,
        string $uid,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        return $this->authorizeConfiguredGuard($request, $ctx)
            ?? $this->guardMailboxMfaUnlock($request, $id)
            ?? $this->messagesController->downloadAttachmentsZip($request, $id, $uid, $ctx);
    }

    /** POST /api/v1/mail/webmail/mailboxes/{id}/send */
    public function send(ServerRequestInterface $request, int $id): ResponseInterface
    {
        return $this->authorizeConfiguredGuard($request, null)
            ?? $this->guardMailboxMfaUnlock($request, $id)
            ?? $this->messagesController->send($request, $id);
    }

    private function guardMailboxMfaUnlock(ServerRequestInterface $req, int $mailboxId): ?ResponseInterface
    {
        return $this->mfaAccessGuard?->guardMailboxHttpRequest(
            $req,
            $mailboxId,
            (int) ($this->currentUser->getId() ?? 0),
            $this->authService,
            $this->responseFactory,
            true
        );
    }

    /** POST /api/v1/mail/webmail/mailboxes/{id}/reauth */
    public function reauth(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null,
    ): ResponseInterface {
        return $this->authorizeConfiguredGuard($request, $ctx)
            ?? $this->passwordController->reauth($request, $id, $ctx ?? $this->resolvePermissionContext($request));
    }

    /** POST /api/v1/mail/webmail/mailboxes/{id}/password */
    public function changePassword(
        ServerRequestInterface $request, int $id, ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $effCtx = $ctx ?? $this->resolvePermissionContext($request);

        return $this->authorizeConfiguredGuard($request, $ctx)
            ?? $this->passwordController->changePassword($request, $id, $effCtx);
    }

    /** GET or POST /api/v1/mail/webmail/check-new */
    public function checkNew(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeConfiguredGuard($request, null);
        if ($denied !== null) {
            return $denied;
        }

        if ($this->syncService === null) {
            return $this->jsonError($this->responseFactory, 'WebmailSyncService is not configured.', 500);
        }

        $queryParams = $request->getQueryParams();
        $userId = $this->resolveUserId($request);
        $force = ($queryParams['force'] ?? '0') === '1';
        $silent = ($queryParams['silent'] ?? '0') === '1';

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $this->executeCheckNew($userId, $force, $silent);
    }

    private function executeCheckNew(int $userId, bool $force, bool $silent): ResponseInterface
    {
        try {
            $allMailboxes = $this->authService->getUserMailboxes($userId);
            $mailboxes = $this->mfaAccessGuard === null
                ? $allMailboxes
                : array_values(array_filter(
                    $allMailboxes,
                    fn($m): bool => $this->mfaAccessGuard->isMailboxUnlockedForSession($m)
                ));
            $result = $mailboxes !== []
                ? $this->syncService->syncMailboxes($mailboxes, $force)
                : ['has_new' => false, 'new_count' => 0, 'total_unseen' => 0, 'badge_text' => '0', 'messages' => []];

            return $this->jsonSuccess($this->responseFactory, [
                'has_mailboxes'  => $allMailboxes !== [],
                'has_new'        => $silent ? false : $result['has_new'],
                'new_count'      => $silent ? 0 : $result['new_count'],
                'total_unseen'   => $result['total_unseen'],
                'badge_text'     => $result['badge_text'] ?? (string) $result['total_unseen'],
                'mailbox_counts' => $result['mailbox_counts'] ?? [],
                'messages'       => $silent ? [] : $result['messages'],
            ]);
        } catch (Exception $e) {
            error_log('[WebmailApiController] checkNew error: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Failed to check new messages.', 500);
        }
    }

    private function resolveUserId(ServerRequestInterface $request): int
    {
        $sessionUserId = (int) $this->currentUser->getId();
        if ($sessionUserId > 0) {
            return $sessionUserId;
        }

        $userAttr = $request->getAttribute('user');
        return (is_array($userAttr) && !empty($userAttr['id'])) ? (int) $userAttr['id'] : 0;
    }

    /** GET /api/v1/mail/webmail/recipients */
    public function recipients(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeConfiguredGuard($request, null);
        if ($denied !== null) {
            return $denied;
        }
        $ctx = $this->resolvePermissionContext($request);

        return ($this->recipientSearchService === null || $ctx === null)
            ? $this->jsonSuccess($this->responseFactory, ['recipients' => []])
            : $this->executeRecipientsSearch($request, $ctx);
    }

    private function executeRecipientsSearch(
        ServerRequestInterface $request,
        PermissionContext $context
    ): ResponseInterface {
        $params = $request->getQueryParams();
        $query = trim((string) ($params['q'] ?? ''));
        $type = trim((string) ($params['type'] ?? self::RECIP_ALL));
        $rawLimit = (int) ($params['per_page'] ?? $params['limit'] ?? 25);
        $limit = max(1, min(100, $rawLimit > 0 ? $rawLimit : 25));
        $page = max(1, (int) ($params['page'] ?? 1));

        try {
            $filtered = $this->recipientSearchService?->searchRecipients($type, $query, $limit, $context) ?? [];
            return $this->jsonSuccess($this->responseFactory, [
                'recipients' => $filtered,
                'meta'       => ['page' => $page, 'per_page' => $limit, 'limit' => $limit, 'offset' => 0],
            ]);
        } catch (Exception $e) {
            error_log('[WebmailApiController] recipients endpoint error: ' . $e->getMessage());
            return $this->jsonError($this->responseFactory, 'Failed to load recipients.', 500);
        }
    }

    private function authorizeConfiguredGuard(
        ?ServerRequestInterface $request,
        ?PermissionContext $ctx
    ): ?ResponseInterface {
        $effectiveCtx = $ctx ?? ($request !== null ? $this->resolvePermissionContext($request) : null);
        if (
            $this->permissionGuard === null
            || $effectiveCtx === null
            || !$effectiveCtx->isAuthenticated()
            || !$this->permissionGuard->canView($effectiveCtx, 'webmail')
        ) {
            return $this->jsonError($this->responseFactory, self::ERR_ACCESS_DENIED, 403);
        }

        return null;
    }

    private function resolvePermissionContext(ServerRequestInterface $request): ?PermissionContext
    {
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory?->createFromRequest($request);
    }

    /** GET /api/v1/mail/webmail/organization-domains */
    public function organizationDomains(
        ?ServerRequestInterface $request = null,
        ?PermissionContext $ctx = null,
    ): ResponseInterface {
        $denied = $this->authorizeConfiguredGuard($request, $ctx);
        if ($denied !== null) {
            return $denied;
        }

        $domains = $this->organizationDomainService?->getInternalDomains() ?? [];

        return $this->jsonSuccess($this->responseFactory, ['domains' => $domains]);
    }
}
