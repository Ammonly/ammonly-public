<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\KsefModuleReadinessInspector;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Renders centered HTMX Bootstrap modals for KSeF v2 Synchronization (`modal_ksef_sync.twig`)
 * and KSeF QR Code Verification (`modal_ksef_qr_scanner.twig`), gated by Profile capabilities.
 */
final readonly class KsefModalsHtmxController
{
    public function __construct(
        private KsefModuleReadinessInspector $readinessInspector,
        private TwigEnvironment $twig,
        private Psr17Factory $responseFactory,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /** GET /htmx/ksef/sync-modal?module=invoices|cost_invoices&invoice_id=... */
    public function syncModal(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $q = $request->getQueryParams();
        $module = ($q['module'] ?? 'invoices') === 'cost_invoices' ? 'cost_invoices' : 'invoices';

        $canSync = $ctx->isAuthenticated() && $this->permissionGuard !== null && (
            $this->permissionGuard->canAction($ctx, 'ksef_sync', $module)
            || ($module === 'invoices' && $this->permissionGuard->canAction($ctx, 'submit_ksef_invoice', 'invoices'))
            || ($module === 'cost_invoices'
                && $this->permissionGuard->canAction($ctx, 'sync_ksef_purchases', 'cost_invoices'))
        );
        if (!$canSync) {
            return $this->htmlResponse('', 403);
        }

        $invoiceId = isset($q['invoice_id']) && (int) $q['invoice_id'] > 0 ? (int) $q['invoice_id'] : null;
        $structureId = isset($q['structure_id']) && (int) $q['structure_id'] > 0 ? (int) $q['structure_id'] : null;
        try {
            InvoiceRecordAuthorizationGuard::assertStructureAuthorized($structureId, $ctx, $this->permissionGuard);
        } catch (PermissionDeniedException) {
            return $this->htmlResponse('', 403);
        }
        $readiness = $this->readinessInspector->inspect($module, $structureId);

        $html = $this->twig->render('engine/modals/modal_ksef_sync.twig', [
            'ksef_target_module' => $module,
            'is_inbound_sync' => $module === 'cost_invoices',
            'invoice_id' => $invoiceId,
            'readiness' => $readiness,
        ]);

        return $this->htmlResponse($html, 200);
    }

    /** GET /htmx/ksef/qr-modal?module=cost_invoices|invoices */
    public function qrScannerModal(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $q = $request->getQueryParams();
        $module = ($q['module'] ?? 'cost_invoices') === 'invoices' ? 'invoices' : 'cost_invoices';

        $canScan = $ctx->isAuthenticated() && $this->permissionGuard !== null && (
            $this->permissionGuard->canAction($ctx, 'ksef_qr_scan', $module)
            || $this->permissionGuard->canAction($ctx, 'ksef_qr_scan', 'cost_invoices')
            || $this->permissionGuard->canAction($ctx, 'ksef_qr_scan', 'invoices')
        );
        if (!$canScan) {
            return $this->htmlResponse('', 403);
        }

        $html = $this->twig->render('engine/modals/modal_ksef_qr_scanner.twig', [
            'module_name' => $module,
        ]);

        return $this->htmlResponse($html, 200);
    }

    /** GET /htmx/ksef/cost-import-modal?module=cost_invoices */
    public function costInvoiceImportModal(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $canImport = $ctx->isAuthenticated()
            && $this->permissionGuard !== null
            && $this->permissionGuard->canAction($ctx, 'create', 'cost_invoices');
        if (!$canImport) {
            return $this->htmlResponse('', 403);
        }

        $html = $this->twig->render('engine/modals/modal_cost_invoice_import.twig', [
            'module_name' => 'cost_invoices',
            'max_batch_files' => 20,
            'max_file_mb' => 10,
        ]);

        return $this->htmlResponse($html, 200);
    }

    private function resolveContext(ServerRequestInterface $request): PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory !== null
            ? $this->contextFactory->createFromRequest($request)
            : new PermissionContext(actorUserId: 0, actorIp: '127.0.0.1', isSuperuser: false, ownerScopeEnabled: true);
    }

    private function htmlResponse(string $html, int $status): ResponseInterface
    {
        $res = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
        $res->getBody()->write($html);

        return $res;
    }
}
