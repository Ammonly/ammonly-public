<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Desk\Emails\Application\Service\Security\WebmailMfaAccessGuard;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthService;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailCircuitBreakerService;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\User\CurrentUser;

/**
 * Webmail Full-Page Web Controller.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Web
 */
final readonly class WebmailWebController
{
    private WebmailCircuitBreakerService $circuitBreaker;

    public function __construct(
        private TwigEnvironment $twig,
        private CurrentUser $currentUser,
        private ResponseFactoryInterface $responseFactory,
        private WebmailAuthService $authService,
        ?WebmailCircuitBreakerService $circuitBreaker = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?WebmailMfaAccessGuard $mfaAccessGuard = null,
    ) {
        $this->circuitBreaker = $circuitBreaker ?? new WebmailCircuitBreakerService();
    }

    /**
     * Handles GET /mail.
     */
    public function actionIndex(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->authorizeWebmailView($request);
        if ($denied !== null) {
            return $denied;
        }

        $userId = (int) $this->currentUser->getId();
        $mailboxes = $this->authService->getUserMailboxes($userId);

        $params = $request->getQueryParams();
        $selectedMailboxId = isset($params['mailbox_id']) ? (int) $params['mailbox_id'] : null;
        $isStandalone = ($params['mode'] ?? '') === 'standalone';
        $forcedView = (string) ($params['view'] ?? '');
        $layoutMode = $this->resolveLayoutMode((string) ($params['layout'] ?? 'widescreen'));
        $publicServers = $this->authService->findAllActiveServers();
        $basePath = $this->resolveBasePath($request);

        if ($mailboxes === []) {
            $html = $this->twig->render('mail/webmail/index.twig', [
                'base_path'         => $basePath,
                'is_standalone'     => $isStandalone,
                'mailboxes'         => [],
                'mailbox_accounts'  => [],
                'active_mailbox'    => null,
                'active_mailbox_id' => 0,
                'mailbox_id'        => 0,
                'active_folder'     => 'INBOX',
                'folder'            => 'INBOX',
                'folder_tree'       => [],
                'public_servers'    => $publicServers,
                'has_mailboxes'     => false,
                'view_mode'         => 'connect_first',
                'layout_mode'           => $layoutMode,
                'current_user_id'       => $userId,
                'asset_surface_profile' => 'webmail',
            ]);

            return $this->htmlResponse($html);
        }

        $activeMailbox = $this->resolveActiveMailbox($mailboxes, $selectedMailboxId);
        $mfaUnlocked = $this->mfaAccessGuard !== null
            ? $this->mfaAccessGuard->isMailboxUnlockedForSession($activeMailbox)
            : !$activeMailbox->requireMfaUnlock;

        $mailboxAccounts = $this->buildMailboxAccounts($mailboxes, $activeMailbox);
        $activeHasAutoLogin = $activeMailbox->hasAutoLogin();
        $activeIsAvailable = $this->circuitBreaker->isAvailable($activeMailbox->id);
        $activeHasError = in_array($activeMailbox->syncStatus, ['connection_error', 'auth_error'], true)
            || !$activeIsAvailable;
        $viewMode = !$mfaUnlocked
            ? 'mfa_locked'
            : $this->resolveViewMode($forcedView, $activeHasAutoLogin, $activeHasError);

        $activeFolder = trim((string) ($params['folder'] ?? ''));
        if ($activeFolder === '') {
            $activeFolder = 'INBOX';
        }

        $html = $this->twig->render('mail/webmail/index.twig', [
            'base_path'              => $basePath,
            'is_standalone'          => $isStandalone,
            'mailboxes'              => $mailboxes,
            'mailbox_accounts'       => $mailboxAccounts,
            'active_mailbox'         => $activeMailbox,
            'active_mailbox_id'      => $activeMailbox->id,
            'mailbox_id'             => $activeMailbox->id,
            'active_folder'          => $activeFolder,
            'folder'                 => $activeFolder,
            'folder_tree'            => [],
            'public_servers'         => $publicServers,
            'has_mailboxes'          => true,
            'view_mode'              => $viewMode,
            'default_mailbox_failed' => $activeHasError,
            'default_failed_message' => $this->circuitBreaker->getLastError($activeMailbox->id),
            'layout_mode'            => $layoutMode,
            'current_user_id'        => $userId,
            'asset_surface_profile'  => 'webmail',
        ]);

        return $this->htmlResponse($html);
    }

    private function resolveLayoutMode(string $raw): string
    {
        return match (strtolower(trim($raw))) {
            'bottom', 'horizontal' => 'bottom',
            'list', 'none'         => 'list',
            default                => 'widescreen',
        };
    }

    /**
     * Builds structured metadata for user mailboxes including autologin and health status.
     *
     * @param array<UserMailbox> $mailboxes     User mailboxes list.
     * @param UserMailbox|null   $activeMailbox Currently active mailbox.
     * @return array<array<string, mixed>> Decorated accounts list.
     */
    private function buildMailboxAccounts(array $mailboxes, ?UserMailbox $activeMailbox): array
    {
        $accounts = [];
        foreach ($mailboxes as $mbox) {
            $hasAutoLogin = $mbox->hasAutoLogin();
            $isAvailable = $this->circuitBreaker->isAvailable($mbox->id);
            $lastError = $this->circuitBreaker->getLastError($mbox->id);
            $isConnError = $mbox->syncStatus === 'connection_error' || !$isAvailable;
            $isAuthError = $mbox->syncStatus === 'auth_error';
            $isError = $isConnError || $isAuthError;

            $status = 'ready';
            if ($isConnError) {
                $status = 'connection_error';
            } elseif ($isAuthError || !$hasAutoLogin) {
                $status = 'auth_required';
            }

            $accounts[] = [
                'mailbox'        => $mbox,
                'has_auto_login' => $hasAutoLogin,
                'status'         => $status,
                'error'          => $lastError ?? ($isError ? 'Server connection error.' : null),
                'is_default'     => $mbox->isDefault,
                'is_active'      => $activeMailbox !== null && $mbox->id === $activeMailbox->id,
            ];
        }

        return $accounts;
    }

    /**
     * Resolves the active mailbox by requested ID or defaults to first available.
     *
     * @param list<UserMailbox> $mailboxes User mailboxes.
     * @param int|null $selectedId Requested mailbox ID.
     */
    private function resolveActiveMailbox(array $mailboxes, ?int $selectedId): UserMailbox
    {
        if ($selectedId !== null) {
            foreach ($mailboxes as $mbox) {
                if ($mbox->id === $selectedId) {
                    return $mbox;
                }
            }
        }

        foreach ($mailboxes as $mbox) {
            if ($mbox->isDefault) {
                return $mbox;
            }
        }

        return $mailboxes[0];
    }

    /**
     * Resolves the webmail UI view mode.
     */
    private function resolveViewMode(
        string $forcedView,
        bool $autoLogin,
        bool $hasError
    ): string {
        $shouldShowHub = $forcedView === 'hub'
            || !$autoLogin
            || $hasError;

        return $shouldShowHub ? 'account_hub' : 'workspace';
    }

    /**
     * Creates standard HTML HTTP response.
     *
     * @param string $html Rendered HTML payload.
     * @return ResponseInterface PSR-7 response.
     */
    private function htmlResponse(string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $response->getBody()->write($html);

        return $response;
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('base_path');
        if (is_string($attr)) {
            return $attr;
        }
        $global = $this->twig->getGlobals()['base_path'] ?? '';

        return is_string($global) ? $global : '';
    }

    private function authorizeWebmailView(ServerRequestInterface $request): ?ResponseInterface
    {
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);
        $ctx = $attr instanceof PermissionContext ? $attr : $this->contextFactory?->createFromRequest($request);
        if (
            $this->permissionGuard === null
            || $ctx === null
            || !$ctx->isAuthenticated()
            || !$this->permissionGuard->canView($ctx, 'webmail')
        ) {
            $response = $this->responseFactory->createResponse(403)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8');
            $response->getBody()->write('Access denied to webmail.');

            return $response;
        }

        return null;
    }
}
