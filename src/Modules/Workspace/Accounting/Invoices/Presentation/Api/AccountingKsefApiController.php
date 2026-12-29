<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\{PermissionContextFactory, PermissionGuard};
use App\Core\Engine\Domain\Exception\{PermissionDeniedException, RecordNotFoundException};
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\DTO\AllocateInvoicePaymentDto;
use App\Modules\Workspace\Accounting\InvoicePayments\Application\Service\InvoicePaymentSettlementService;
use App\Modules\Workspace\Accounting\Invoices\Application\DTO\KsefQrVerifyRequestDto;
use App\Modules\Workspace\Accounting\Invoices\Application\DTO\KsefSyncRequestDto;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\AccountingDocumentVisualizationService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\DocumentCounterpartySnapshotService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\KsefModuleReadinessInspector;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\KsefQrInvoiceLookupService;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service\KsefV2SynchronizationOrchestrator;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlKsefIntegrationConfigReader;
use App\Modules\Workspace\Accounting\ProformaInvoices\Application\DTO\ConvertProformaToInvoiceDto;
use App\Modules\Workspace\Accounting\ProformaInvoices\Application\Service\ProformaToInvoiceConversionService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * Versioned REST API v1 controller for Proforma conversion/visualization, Cost Invoice visualization,
 * M:M Payment allocation, KSeF configuration readiness inspection, KSeF modal sync, and KSeF QR lookup.
 */
final readonly class AccountingKsefApiController
{
    use ApiResponseTrait;

    private const string ERR_DENIED = 'Access denied.';
    private ResponseFactoryInterface $responseFactory;

    public function __construct(
        private ProformaToInvoiceConversionService $proformaConversionService,
        private InvoicePaymentSettlementService $paymentSettlementService,
        private AccountingDocumentVisualizationService $docVisualizationService,
        private KsefModuleReadinessInspector $readinessInspector,
        private KsefQrInvoiceLookupService $qrLookupService,
        private SqlKsefIntegrationConfigReader $ksefConfigReader,
        private KsefV2SynchronizationOrchestrator $ksefOrchestrator,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        ?ResponseFactoryInterface $responseFactory = null,
        private ?DocumentCounterpartySnapshotService $counterpartySnapshotService = null,
    ) {
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    /** POST /api/v1/proforma-invoices/{id}/convert */
    public function convertProforma(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $gate = $this->requireAuthIdAndDto($request, $ctx, ConvertProformaToInvoiceDto::class, 'Invalid proforma ID.');
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        [$proformaId, $dto] = $gate;

        return $this->tryJson(
            fn (): array => $this->proformaConversionService->convertToDraftInvoice(
                $proformaId, $ctx, $dto->toOptionsArray()
            ),
            201
        );
    }

    /** GET /api/v1/proforma-invoices/{id}/visualization */
    public function visualizeProforma(ServerRequestInterface $request): ResponseInterface
    {
        return $this->renderDocVisualization($request, 'proforma', 'Invalid proforma invoice ID.');
    }

    /** GET /api/v1/cost-invoices/{id}/visualization */
    public function visualizeCostInvoice(ServerRequestInterface $request): ResponseInterface
    {
        return $this->renderDocVisualization($request, 'cost', 'Invalid cost invoice ID.');
    }

    private function renderDocVisualization(
        ServerRequestInterface $req, string $kind, string $errMsg
    ): ResponseInterface {
        $ctx = $this->resolveContext($req);
        $gate = $this->requireAuthAndPositiveId($req, $ctx, $errMsg);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        $loc = $this->resolveLocale($req);

        return $this->tryJson(fn (): array => $kind === 'proforma'
            ? $this->docVisualizationService->buildProformaVisualization($gate, $ctx, $loc)
            : $this->docVisualizationService->buildCostInvoiceVisualization($gate, $ctx, $loc));
    }

    /** POST /api/v1/invoice-payments/{id}/allocate */
    public function allocatePayment(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $gate = $this->requireAuthIdAndDto($request, $ctx, AllocateInvoicePaymentDto::class, 'Invalid payment ID.');
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        [$paymentId, $dto] = $gate;

        return $this->tryJson(
            fn (): array => $this->paymentSettlementService->allocatePayment($paymentId, $dto->allocations, $ctx)
        );
    }

    /** GET /api/v1/invoice-payments/{id}/settleable-documents */
    public function listSettleableDocuments(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $gate = $this->requireAuthAndPositiveId($request, $ctx, 'Invalid payment ID.');
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        return $this->tryJson(fn (): array => $this->paymentSettlementService->listSettleableDocuments($gate, $ctx));
    }

    /** GET /api/v1/ksef/readiness */
    public function inspectReadiness(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $authErr = $this->requireAuthAndGuard($ctx);
        if ($authErr !== null) {
            return $authErr;
        }
        $q = $request->getQueryParams();
        $mod = ($q['module'] ?? 'invoices') === 'cost_invoices' ? 'cost_invoices' : 'invoices';
        $allowed = $this->permissionGuard?->canAction($ctx, 'ksef_sync', $mod) === true
            || $this->permissionGuard?->canView($ctx, $mod) === true;
        if (!$allowed) {
            return $this->json(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        $sid = isset($q['structure_id']) && (int) $q['structure_id'] > 0 ? (int) $q['structure_id'] : null;

        return $this->tryJson(fn (): array => $this->inspectAuthorizedReadiness($mod, $sid, $ctx));
    }

    /** GET /api/v1/accounting/counterparty-snapshot */
    public function resolveCounterpartySnapshot(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $q = $request->getQueryParams();
        $id = isset($q['id']) && is_numeric($q['id']) ? (int) $q['id'] : 0;
        $entityType = isset($q['entity_type']) && is_string($q['entity_type']) ? trim($q['entity_type']) : 'company';
        $precheckErr = $this->requireAuthAndGuard($ctx) ?? (($id <= 0 || $this->counterpartySnapshotService === null)
            ? $this->json(['success' => false, 'error' => 'Invalid counterparty identifier.'], 400) : null);
        if ($precheckErr !== null || $this->counterpartySnapshotService === null) {
            return $precheckErr ?? $this->json(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        return $this->tryJson(fn (): array => [
            'snapshot' => $this->counterpartySnapshotService->resolveAuthorizedEntitySnapshot($entityType, $id, $ctx),
        ]);
    }

    /** POST /api/v1/ksef/sync */
    public function syncKsef(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $gate = $this->requireAuthAndDto($request, $ctx, KsefSyncRequestDto::class);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        /** @var KsefSyncRequestDto $dto */
        $dto = $gate;
        try {
            return $this->dispatchValidatedSync($dto, $ctx);
        } catch (
            PermissionDeniedException | RecordNotFoundException | InvoiceDomainException | KsefIntegrationException $e
        ) {
            return $this->mapError($e);
        }
    }

    /** POST /api/v1/ksef/qr-verify */
    public function verifyQrCode(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $gate = $this->requireAuthAndDto($request, $ctx, KsefQrVerifyRequestDto::class);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        /** @var KsefQrVerifyRequestDto $dto */
        $dto = $gate;
        $integ = $this->ksefConfigReader->findKsefIntegration();
        $structure = $this->ksefConfigReader->findIssuingStructure();
        $buyerNip = is_array($structure)
            ? (string) preg_replace('/\D/', '', (string) ($structure['tax_identifier'] ?? $structure['nip'] ?? ''))
            : '';
        return $this->tryJson(fn (): array => $this->qrLookupService->verifyAndResolve(
            $dto->qrCodeIUrl, $ctx, $dto->qrCodeIIUrl, $integ, $dto->registerOfflineStub, $buyerNip
        ));
    }

    /** @return array<string, mixed> */
    private function inspectAuthorizedReadiness(string $module, ?int $sid, PermissionContext $ctx): array
    {
        InvoiceRecordAuthorizationGuard::assertStructureAuthorized($sid, $ctx, $this->permissionGuard);
        $readiness = $this->readinessInspector->inspect($module, $sid);
        $effectiveSid = isset($readiness['structure_id']) && (int) $readiness['structure_id'] > 0
            ? (int) $readiness['structure_id'] : null;
        if ($sid === null && $effectiveSid !== null) {
            InvoiceRecordAuthorizationGuard::assertStructureAuthorized($effectiveSid, $ctx, $this->permissionGuard);
        }
        return $readiness;
    }

    private function dispatchValidatedSync(KsefSyncRequestDto $dto, PermissionContext $ctx): ResponseInterface
    {
        $readiness = $this->inspectAuthorizedReadiness($dto->module, $dto->structureId, $ctx);
        if (!$readiness['is_ready']) {
            return $this->json([
                'success' => false, 'error' => 'KSeF configuration is incomplete.', 'readiness' => $readiness,
            ], 409);
        }
        $integ = $this->ksefConfigReader->findKsefIntegration($readiness['structure_id']) ?? [];
        $env = (string) $readiness['environment'];
        if ($dto->module === 'cost_invoices') {
            $roles = $dto->includeSubject3 ? ['Subject2', 'Subject3'] : ['Subject2'];
            $res = $this->ksefOrchestrator->syncInboundPurchaseInvoices(
                (string) $readiness['seller_nip'], $integ, $ctx, $this->permissionGuard, $roles
            );
            return $this->json(['success' => true, 'data' => $res + ['environment' => $env]], 200);
        }
        return $this->executeOutboundSalesSync($dto, $integ, $env, $ctx);
    }

    /** @param array<string, mixed> $integ */
    private function executeOutboundSalesSync(
        KsefSyncRequestDto $dto,
        array $integ,
        string $env,
        PermissionContext $ctx,
    ): ResponseInterface {
        $canSync = $this->permissionGuard?->canAction($ctx, 'ksef_sync', 'invoices') === true
            || $this->permissionGuard?->canAction($ctx, 'submit_ksef_invoice', 'invoices') === true;
        if (!$canSync) {
            return $this->json(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        if ($dto->invoiceId !== null && $dto->invoiceId > 0) {
            $single = $this->ksefOrchestrator->submitAcceptedInvoice(
                $dto->invoiceId, $integ, $ctx, $this->permissionGuard
            );
            return $this->json(['success' => true, 'data' => $single + ['environment' => $env]], 200);
        }

        $pending = $this->ksefConfigReader->findPendingSalesInvoices($dto->structureId, 25);
        $submitted = [];
        $failed = 0;
        foreach ($pending as $row) {
            $invId = (int) ($row['id'] ?? 0);
            if ($invId <= 0) {
                continue;
            }
            try {
                $submitted[] = $this->ksefOrchestrator->submitAcceptedInvoice(
                    $invId, $integ, $ctx, $this->permissionGuard
                );
            } catch (InvoiceDomainException | KsefIntegrationException | PermissionDeniedException) {
                $failed++;
            }
        }
        $data = [
            'environment' => $env, 'processed_count' => count($submitted) + $failed,
            'accepted_count' => count($submitted), 'failed_count' => $failed,
            'items' => $submitted, 'progress_percent' => 100,
        ];

        return $this->json(['success' => true, 'data' => $data], 200);
    }

    private function requireAuthAndPositiveId(
        ServerRequestInterface $req, PermissionContext $ctx, string $idErr
    ): int|ResponseInterface {
        $err = $this->requireAuthAndGuard($ctx);
        $id = (int) ($req->getAttribute('id') ?? 0);

        return $err ?? ($id > 0 ? $id : $this->json(['success' => false, 'error' => $idErr], 400));
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return T|ResponseInterface
     */
    private function requireAuthAndDto(
        ServerRequestInterface $req, PermissionContext $ctx, string $dtoClass
    ): object {
        $err = $this->requireAuthAndGuard($ctx);
        if ($err !== null) {
            return $err;
        }
        $val = $this->validationService->validateRequest($req, $dtoClass);

        return ($val->isValid() && $val->dto instanceof $dtoClass)
            ? $val->dto : $this->json(['success' => false, 'errors' => $val->getErrors()], 422);
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return array{0: int, 1: T}|ResponseInterface
     */
    private function requireAuthIdAndDto(
        ServerRequestInterface $req, PermissionContext $ctx, string $dtoClass, string $idErr
    ): array|ResponseInterface {
        $id = $this->requireAuthAndPositiveId($req, $ctx, $idErr);
        if ($id instanceof ResponseInterface) {
            return $id;
        }
        $dto = $this->requireAuthAndDto($req, $ctx, $dtoClass);

        return $dto instanceof $dtoClass ? [$id, $dto] : $dto;
    }

    private function resolveLocale(ServerRequestInterface $request): string
    {
        $lang = $request->getQueryParams()['lang'] ?? 'pl';

        return in_array($lang, ['pl', 'en'], true) ? (string) $lang : 'pl';
    }

    private function requireAuthAndGuard(PermissionContext $ctx): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            return $this->json(['success' => false, 'error' => 'Authentication required.'], 401);
        }

        return $this->permissionGuard === null
            ? $this->json(['success' => false, 'error' => self::ERR_DENIED], 403) : null;
    }

    private function resolveContext(ServerRequestInterface $request): PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return $this->contextFactory !== null ? $this->contextFactory->createFromRequest($request)
            : new PermissionContext(actorUserId: 0, actorIp: '127.0.0.1', isSuperuser: false, ownerScopeEnabled: true);
    }

    private function mapError(
        PermissionDeniedException | RecordNotFoundException | InvoiceDomainException | KsefIntegrationException $e,
    ): ResponseInterface {
        if ($e instanceof PermissionDeniedException) {
            return $this->json(['success' => false, 'error' => self::ERR_DENIED], 403);
        }
        if ($e instanceof RecordNotFoundException) {
            return $this->json(['success' => false, 'error' => 'Requested resource was not found.'], 404);
        }
        error_log('[AccountingKsefApiController] ' . $e::class . ': ' . $e->getMessage());
        $rawCode = (int) $e->getCode();
        $defaultStatus = $e instanceof KsefIntegrationException ? 502 : 422;
        $status = ($rawCode >= 400 && $rawCode <= 599) ? $rawCode : $defaultStatus;
        $payload = $e instanceof KsefIntegrationException
            ? ['success' => false, 'error' => 'KSeF integration request failed.']
            : ['success' => false, 'error' => 'Accounting operation could not be completed.', 'codes' => $e->errors];

        return $this->json($payload, $status);
    }

    /** @param callable(): array<string, mixed> $op */
    private function tryJson(callable $op, int $status = 200): ResponseInterface
    {
        try {
            return $this->json(['success' => true, 'data' => $op()], $status);
        } catch (
            PermissionDeniedException | RecordNotFoundException | InvoiceDomainException | KsefIntegrationException $e
        ) {
            return $this->mapError($e);
        }
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $payload, $status);
    }
}
