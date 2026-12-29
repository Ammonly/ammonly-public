<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Modules\Workspace\Start\Comments\Presentation\Web\CommentAttachmentDownloadWebController;
use App\Modules\Workspace\Desk\Documents\Presentation\Web\DocumentDownloadWebController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfQueueHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfSignatureHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Web\PdfWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Modular route dispatcher for PDF generation, templates, queues, and document/attachment downloads.
 */
final readonly class DocumentAndPdfRouteDispatcher implements ModuleRouteDispatcherInterface
{
    public function __construct(
        private ?PdfHtmxController $pdfHtmxController,
        private ?PdfSignatureHtmxController $pdfSignatureHtmxController,
        private ?PdfQueueHtmxController $pdfQueueHtmxController,
        private ?PdfWebController $pdfWebController,
        private ?DocumentDownloadWebController $documentDownloadWebController,
        private ?CommentAttachmentDownloadWebController $commentAttachmentDownloadWebController,
        private PermissionContextFactory $contextFactory,
        private AuthenticatedOnlyMiddleware $authMiddleware,
        private Psr17Factory $psr17Factory,
        private ?CsrfMiddleware $csrfMiddleware = null,
        private ?PermissionGuard $permissionGuard = null
    ) {
    }

    public function canDispatch(string $path): bool
    {
        return str_starts_with($path, '/htmx/pdf/')
            || str_starts_with($path, '/pdf/')
            || (bool) preg_match('#^/documents/(\d+)/files/(\d+)/download$#', $path)
            || $this->matchCommentAttachmentToken($path) !== null;
    }

    public function dispatch(string $path, ServerRequestInterface $request): ?ResponseInterface
    {
        $attachmentToken = $this->matchCommentAttachmentToken($path);
        if ($attachmentToken !== null) {
            return $this->dispatchCommentAttachmentDownloadRoute($attachmentToken, $request);
        }

        return match (true) {
            str_starts_with($path, '/htmx/pdf/') => $this->dispatchHtmxPdfRoutes($path, $request),
            str_starts_with($path, '/pdf/') => $this->dispatchPdfWebRoute($path, $request),
            (bool) preg_match('#^/documents/(\d+)/files/(\d+)/download$#', $path, $m) =>
                $this->dispatchDocumentDownloadRoute((int) $m[1], (int) $m[2], $request),
            default => null,
        };
    }

    private function matchCommentAttachmentToken(string $path): ?string
    {
        if (preg_match('#^/comments/attachments/([\w-]+)/download$#', $path, $m) === 1) {
            return $m[1];
        }
        if (preg_match('#^/comments/attachment/([\w-]+)$#', $path, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    private function dispatchHtmxPdfRoutes(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->pdfHtmxController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $sigCtrl = $this->pdfSignatureHtmxController;
        $qCtrl = $this->pdfQueueHtmxController;
        $ctxFactory = $this->contextFactory;
        $permGuard = $this->permissionGuard;

        return $this->processWithCsrfAndAuth(
            $request,
            new class(
                $this->pdfHtmxController,
                $sigCtrl,
                $qCtrl,
                $ctxFactory,
                $permGuard,
                $path,
                $this->psr17Factory
            ) implements RequestHandlerInterface {
                public function __construct(
                    private PdfHtmxController $controller,
                    private ?PdfSignatureHtmxController $sigCtrl,
                    private ?PdfQueueHtmxController $qCtrl,
                    private PermissionContextFactory $ctxFactory,
                    private ?PermissionGuard $permissionGuard,
                    private string $path,
                    private Psr17Factory $psr17Factory
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $ctx = $this->ctxFactory->createFromRequest($req);
                    $canManageQueue = $this->permissionGuard?->canTool($ctx, 'pdf_queue_admin') ?? false;
                    $enrichedReq = $req
                        ->withAttribute('actor_user_id', $ctx->actorUserId)
                        ->withAttribute('actor_tier_id', $ctx->actorTierId);

                    return match (true) {
                        $this->path === '/htmx/pdf/signature-modal' =>
                            $this->sigCtrl?->modalSignature($enrichedReq) ?? $this->psr17Factory->createResponse(404),
                        $this->path === '/htmx/pdf/signature-save' && $req->getMethod() === 'POST' =>
                            $this->sigCtrl?->saveSignature($enrichedReq) ?? $this->psr17Factory->createResponse(404),
                        $this->path === '/htmx/pdf/queue/create' && $req->getMethod() === 'POST' =>
                            $this->qCtrl?->createQueue($enrichedReq) ?? $this->psr17Factory->createResponse(404),
                        (bool) preg_match('#^/htmx/pdf/queue/status/(\d+)$#', $this->path, $m) =>
                            $this->qCtrl?->status((int) $m[1], $ctx->actorUserId, $canManageQueue)
                            ?? $this->psr17Factory->createResponse(404),
                        (bool) preg_match('#^/htmx/pdf/([a-zA-Z0-9_-]+)/print-modal/(\d+)$#', $this->path, $m) =>
                            $this->controller->modalPrintRecord($m[1], (int) $m[2], $enrichedReq),
                        (bool) preg_match('#^/htmx/pdf/([a-zA-Z0-9_-]+)/bulk-modal$#', $this->path, $m) =>
                            $this->controller->modalBulkPdf($enrichedReq, $m[1]),
                        (bool) preg_match('#^/htmx/pdf/preview/(\d+)/(\d+)$#', $this->path, $m) =>
                            $this->controller->preview($enrichedReq, (int) $m[1], (int) $m[2]),
                        default => $this->psr17Factory->createResponse(404),
                    };
                }
            }
        );
    }

    private function dispatchPdfWebRoute(string $path, ServerRequestInterface $request): ResponseInterface
    {
        if ($this->pdfWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        $qCtrl = $this->pdfQueueHtmxController;
        $ctxFactory = $this->contextFactory;
        $permGuard = $this->permissionGuard;

        return $this->processWithCsrfAndAuth(
            $request,
            new class(
                $this->pdfWebController,
                $qCtrl,
                $ctxFactory,
                $permGuard,
                $path,
                $this->psr17Factory
            ) implements RequestHandlerInterface {
                public function __construct(
                    private PdfWebController $controller,
                    private ?PdfQueueHtmxController $qCtrl,
                    private PermissionContextFactory $ctxFactory,
                    private ?PermissionGuard $permissionGuard,
                    private string $path,
                    private Psr17Factory $psr17Factory
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $ctx = $this->ctxFactory->createFromRequest($req);
                    $userId = $ctx->actorUserId;
                    $guard = $this->permissionGuard;
                    $isAuth = $guard !== null && (
                        $guard->canAction($ctx, 'pdf_queue', 'pdf_templates')
                        || $guard->canAction($ctx, 'pdf_queue', 'pdf')
                        || $guard->canAction($ctx, 'bulk_pdf', 'pdf_templates')
                        || $guard->canAction($ctx, 'bulk_pdf', 'invoices')
                        || $guard->canAction($ctx, 'export_pdf', 'invoices')
                        || $guard->canAction($ctx, 'export_pdf', 'quotes')
                        || $guard->canAction($ctx, 'export_pdf', 'orders')
                        || $guard->canAction($ctx, 'bulk_pdf', 'pdf')
                        || $guard->canAction($ctx, 'export_pdf', 'pdf')
                    );
                    $canManageQueue = ($guard?->canTool($ctx, 'pdf_queue') ?? false)
                        || ($guard?->canTool($ctx, 'pdf_queue_admin') ?? false);

                    return match (true) {
                        (bool) preg_match('#^/pdf/queue/download/([a-fA-F0-9]{64})$#', $this->path, $m) =>
                            $this->qCtrl?->downloadByHash(
                                (string) $m[1],
                                $userId,
                                $isAuth,
                                !$canManageQueue,
                                $ctx->actorTierId
                            ) ?? $this->psr17Factory->createResponse(404),
                        (bool) preg_match('#^/pdf/queue/download/(\d+)$#', $this->path, $m) =>
                            !$isAuth
                                ? $this->psr17Factory->createResponse(403)
                                : ($this->qCtrl?->download((int) $m[1], $userId, $canManageQueue)
                                    ?? $this->psr17Factory->createResponse(404)),
                        (bool) preg_match('#^/pdf/export/([a-zA-Z0-9_-]+)/(\d+)$#', $this->path, $m) =>
                            $this->controller->exportRecord($req, (string)$m[1], (int)$m[2]),
                        (bool) preg_match('#^/pdf/download/(\d+)/(\d+)$#', $this->path, $m) =>
                            $this->controller->download($req, (int) $m[1], (int) $m[2]),
                        $this->path === '/pdf/bulk-download' && $req->getMethod() === 'POST' =>
                            $this->controller->bulkDownload($req),
                        (bool) preg_match('#^/pdf/(?:builder/(\d+)|templates/builder/(\d+))$#', $this->path, $m) =>
                            $this->controller->builder((int) ($m[1] !== '' ? $m[1] : $m[2]), $req),
                        (bool) preg_match(
                            '#^/pdf/(?:templates/save-blocks/(\d+)|save-blocks/(\d+))$#',
                            $this->path,
                            $m
                        ) && $req->getMethod() === 'POST' =>
                            $this->controller->saveBlocks($req, (int) ($m[1] !== '' ? $m[1] : $m[2])),
                        default => $this->psr17Factory->createResponse(404),
                    };
                }
            }
        );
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

        if ($this->csrfMiddleware !== null) {
            return $this->csrfMiddleware->process($request, $authProtectedHandler);
        }

        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $this->psr17Factory->createResponse(403);
        }

        return $authProtectedHandler->handle($request);
    }

    private function dispatchDocumentDownloadRoute(
        int $documentId,
        int $fileId,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->documentDownloadWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class(
                $this->documentDownloadWebController,
                $documentId,
                $fileId,
                $this->contextFactory
            ) implements RequestHandlerInterface {
                public function __construct(
                    private DocumentDownloadWebController $controller,
                    private int $documentId,
                    private int $fileId,
                    private PermissionContextFactory $contextFactory
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $context = $this->contextFactory->createFromRequest($req);
                    return $this->controller->actionDownload($this->documentId, $this->fileId, $context);
                }
            }
        );
    }

    private function dispatchCommentAttachmentDownloadRoute(
        string $token,
        ServerRequestInterface $request
    ): ResponseInterface {
        if ($this->commentAttachmentDownloadWebController === null) {
            return $this->psr17Factory->createResponse(404);
        }

        return $this->authMiddleware->process(
            $request,
            new class(
                $this->commentAttachmentDownloadWebController,
                $token,
                $this->contextFactory
            ) implements RequestHandlerInterface {
                public function __construct(
                    private CommentAttachmentDownloadWebController $controller,
                    private string $token,
                    private PermissionContextFactory $contextFactory
                ) {
                }

                public function handle(ServerRequestInterface $req): ResponseInterface
                {
                    $context = $this->contextFactory->createFromRequest($req);
                    return $this->controller->actionDownload($this->token, $context);
                }
            }
        );
    }
}
