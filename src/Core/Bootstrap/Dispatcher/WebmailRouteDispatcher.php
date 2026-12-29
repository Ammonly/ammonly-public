<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\MailTemplateWebController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\WebmailWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Modular route dispatcher for Webmail and Mail Templates subsystem.
 */
final readonly class WebmailRouteDispatcher implements ModuleRouteDispatcherInterface
{
    /** @var list<string> State-changing Webmail HTMX routes that MUST reject non-POST requests. */
    private const array POST_ONLY_HTMX_PATHS = [
        '/htmx/mail/flags',
        '/htmx/mail/send',
        '/htmx/mail/draft',
        '/htmx/mail/templates/quick-save',
        '/htmx/mail/login',
        '/htmx/mail/mfa-unlock',
        '/htmx/mail/settings/save',
        '/htmx/mail/settings/password',
        '/htmx/mail/settings/sieve-save',
        '/htmx/mail/accounts/reorder',
        '/htmx/mail/accounts/move',
        '/htmx/mail/account/unassign',
        '/htmx/mail/folder/create',
        '/htmx/mail/folder/reorder',
        '/htmx/mail/folder/nest',
        '/htmx/mail/folder/rename',
        '/htmx/mail/folder/delete',
        '/htmx/mail/folder/delete-confirm',
        '/htmx/mail/messages/action',
        '/htmx/mail/messages/import',
        '/htmx/mail/message/mdn',
        '/htmx/mail/message/vcard-import',
        '/htmx/mail/message/trust-sender',
        '/htmx/mail/message/relations/detect',
        '/htmx/mail/message/relations/link',
        '/htmx/mail/message/relations/unlink',
    ];

    public function __construct(
        private ?WebmailWebController $webmailWebController,
        private ?MailTemplateWebController $mailTemplateWebController,
        private ?WebmailHtmxController $webmailHtmxController,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private CsrfMiddleware $csrfMiddleware,
        private Psr17Factory $psr17Factory,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    public function canDispatch(string $path): bool
    {
        return $path === '/mail'
            || $path === '/webmail'
            || str_starts_with($path, '/mail/templates/')
            || str_starts_with($path, '/htmx/mail/');
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        return match (true) {
            $path === '/mail' || $path === '/webmail' => $this->dispatchWebmailRoute($request),
            str_starts_with($path, '/mail/templates/') => $this->dispatchMailTemplatesWebRoute($path, $request),
            str_starts_with($path, '/htmx/mail/') => $this->dispatchHtmxMailRoutes($path, $request),
            default => null,
        };
    }

    private function dispatchWebmailRoute(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->webmailWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $innerHandler = new class($this->webmailWebController) implements RequestHandlerInterface {
            public function __construct(private WebmailWebController $controller)
            {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->controller->actionIndex($req);
            }
        };

        return $this->authMiddleware->process($request, $this->wrapWebmailViewGuard($innerHandler));
    }

    private function dispatchMailTemplatesWebRoute(
        string $path,
        ServerRequestInterface $request
    ): ?ResponseInterface {
        if ($this->mailTemplateWebController === null) {
            return null;
        }

        $ctrl = $this->mailTemplateWebController;
        $handler = match (true) {
            (bool) preg_match('#^/mail/templates/(?:builder/(\d+)|(\d+)/builder)$#', $path, $m) =>
                new class($ctrl, (int) ($m[1] !== '' ? $m[1] : $m[2])) implements RequestHandlerInterface {
                    public function __construct(private MailTemplateWebController $c, private int $id)
                    {
                    }
                    public function handle(ServerRequestInterface $req): ResponseInterface
                    {
                        return $this->c->builder($this->id, $req);
                    }
                },
            (bool) preg_match('#^/mail/templates/save-blocks/(\d+)$#', $path, $m) && $request->getMethod() === 'POST' =>
                new class($ctrl, (int) $m[1]) implements RequestHandlerInterface {
                    public function __construct(private MailTemplateWebController $c, private int $id)
                    {
                    }
                    public function handle(ServerRequestInterface $req): ResponseInterface
                    {
                        return $this->c->saveBlocks($req, $this->id);
                    }
                },
            default => null,
        };

        return $handler !== null ? $this->processWithCsrfAndAuth($request, $handler) : null;
    }

    private function dispatchHtmxMailRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->webmailHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        if (in_array($path, self::POST_ONLY_HTMX_PATHS, true) && strtoupper($request->getMethod()) !== 'POST') {
            return $this->psr17Factory->createResponse(405)->withHeader('Allow', 'POST');
        }

        $ctrl = $this->webmailHtmxController;
        $psr17 = $this->psr17Factory;

        $innerHandler = new class($ctrl, $path, $psr17) implements RequestHandlerInterface {
            public function __construct(
                private WebmailHtmxController $ctrl,
                private string $path,
                private Psr17Factory $psr17
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return match ($this->path) {
                    '/htmx/mail/folders' => $this->ctrl->foldersTree($req),
                    '/htmx/mail/folders/account' => $this->ctrl->accountFolders($req),
                    '/htmx/mail/messages' => $this->ctrl->messagesList($req),
                    '/htmx/mail/preview' => $this->ctrl->messagePreview($req),
                    '/htmx/mail/flags' => $this->ctrl->toggleFlag($req),
                    '/htmx/mail/compose' => $this->ctrl->composeModal($req),
                    '/htmx/mail/compose/stage-pdf' => $this->ctrl->composeStagePdf($req),
                    '/htmx/mail/send' => $this->ctrl->sendMessage($req),
                    '/htmx/mail/draft' => $this->ctrl->saveDraft($req),
                    '/htmx/mail/templates/quick-save' => $this->ctrl->quickSaveTemplate($req),
                    '/htmx/mail/login' => $this->ctrl->loginSubmit($req),
                    '/htmx/mail/mfa-unlock' => $this->ctrl->unlockMailbox($req),
                    '/htmx/mail/oauth2/authorize' => $this->ctrl->oauth2Authorize($req),
                    '/htmx/mail/oauth2/callback' => $this->ctrl->oauth2Callback($req),
                    '/htmx/mail/settings' => $this->ctrl->settingsModal($req),
                    '/htmx/mail/settings/save' => $this->ctrl->saveSettings($req),
                    '/htmx/mail/settings/password' => $this->ctrl->changePassword($req),
                    '/htmx/mail/settings/sieve-save' => $this->ctrl->saveSieveSettings($req),
                    '/htmx/mail/accounts/reorder' => $this->ctrl->reorderMailboxes($req),
                    '/htmx/mail/accounts/move' => $this->ctrl->moveMailbox($req),
                    '/htmx/mail/account/unassign-modal' => $this->ctrl->unassignMailboxModal($req),
                    '/htmx/mail/account/unassign' => $this->ctrl->unassignMailboxConfirm($req),
                    '/htmx/mail/folder/modal' => $this->ctrl->folderModal($req),
                    '/htmx/mail/folder/create' => $this->ctrl->createFolder($req),
                    '/htmx/mail/folder/reorder' => $this->ctrl->reorderFolder($req),
                    '/htmx/mail/folder/nest' => $this->ctrl->nestFolder($req),
                    '/htmx/mail/folder/rename' => $this->ctrl->renameFolder($req),
                    '/htmx/mail/folder/delete' => $this->ctrl->deleteFolder($req),
                    '/htmx/mail/folder/delete-modal' => $this->ctrl->deleteFolderModal($req),
                    '/htmx/mail/folder/delete-confirm' => $this->ctrl->deleteFolderConfirm($req),
                    '/htmx/mail/info' => $this->ctrl->mailboxInfoModal($req),
                    '/htmx/mail/messages/action' => $this->ctrl->messageAction($req),
                    '/htmx/mail/messages/import' => $this->ctrl->importMessages($req),
                    '/htmx/mail/message/source' => $this->ctrl->messageSource($req),
                    '/htmx/mail/message/attachment-preview' => $this->ctrl->attachmentPreview($req),
                    '/htmx/mail/message/mdn' => $this->ctrl->sendReadReceipt($req),
                    '/htmx/mail/message/vcard-import' => $this->ctrl->importVcardContact($req),
                    '/htmx/mail/message/security-check' => $this->ctrl->messageSecurityCheck($req),
                    '/htmx/mail/message/trust-sender' => $this->ctrl->trustSender($req),
                    '/htmx/mail/message/relations' => $this->ctrl->messageRelations($req),
                    '/htmx/mail/message/relations/link' => $this->ctrl->messageRelationsLink($req),
                    '/htmx/mail/message/relations/search' => $this->ctrl->messageRelationsSearch($req),
                    '/htmx/mail/message/relations/detect' => $this->ctrl->messageRelationsDetect($req),
                    '/htmx/mail/message/relations/unlink' => $this->ctrl->messageRelationsUnlink($req),
                    default => $this->psr17->createResponse(404),
                };
            }
        };

        return $this->processWithCsrfAndAuth($request, $this->wrapWebmailViewGuard($innerHandler));
    }

    private function wrapWebmailViewGuard(RequestHandlerInterface $handler): RequestHandlerInterface
    {
        return new class(
            $handler,
            $this->psr17Factory,
            $this->permissionGuard,
            $this->contextFactory,
        ) implements RequestHandlerInterface {
            public function __construct(
                private RequestHandlerInterface $next,
                private Psr17Factory $psr17,
                private ?PermissionGuard $permissionGuard,
                private ?PermissionContextFactory $contextFactory,
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                $attr = $req->getAttribute('permission_context') ?? $req->getAttribute(PermissionContext::class);
                $ctx = $attr instanceof PermissionContext ? $attr : $this->contextFactory?->createFromRequest($req);
                $allowed = $this->permissionGuard !== null
                    && $ctx !== null
                    && $ctx->isAuthenticated()
                    && ($this->permissionGuard->canView($ctx, 'webmail')
                        || $this->permissionGuard->canView($ctx, 'emails'));

                return $allowed && $ctx !== null
                    ? $this->next->handle($req->withAttribute('permission_context', $ctx))
                    : $this->psr17->createResponse(403);
            }
        };
    }

    private function processWithCsrfAndAuth(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $authProtectedHandler = new class($this->authMiddleware, $handler) implements RequestHandlerInterface {
            public function __construct(
                private AuthenticatedOnlyMiddleware $authMiddleware,
                private RequestHandlerInterface $next
            ) {
            }

            public function handle(ServerRequestInterface $req): ResponseInterface
            {
                return $this->authMiddleware->process($req, $this->next);
            }
        };

        return $this->csrfMiddleware->process($request, $authProtectedHandler);
    }
}
