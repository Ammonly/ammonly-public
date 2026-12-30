<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Presentation\Api\CostInvoiceImportApiController;
use App\Modules\Workspace\Accounting\Invoices\Application\DTO\CreateInvoiceCorrectionDto;
use App\Modules\Workspace\Accounting\Invoices\Application\DTO\GenerateInvoiceFromOrderDto;
use App\Modules\Workspace\Accounting\Invoices\Application\DTO\InvoiceStatusTransitionDto;
use App\Modules\Workspace\Accounting\Invoices\Application\Security\InvoiceRecordAuthorizationGuard;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoiceApprovalAndIssuanceService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoiceCorrectionCreatorService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\InvoiceVisualizationService;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\OrderToInvoiceConversionService;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceStatus;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Service\KsefV2SynchronizationOrchestrator;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Versioned REST API v1 controller for CRM Order-to-Invoice conversion, 5-stage approval,
 * corrections, KSeF 2.0 submission, and Invoice Visualization.
 */
final readonly class InvoicesApiController
{
    use ApiResponseTrait;

    private const string MODULE_INVOICES = 'invoices';
    private const string ERROR_INVALID_INVOICE_ID = 'Invalid invoice ID.';
    private const string ERROR_ACCESS_DENIED = 'Access denied.';
    private ResponseFactoryInterface $responseFactory;

    public function __construct(
        private OrderToInvoiceConversionService $conversionService,
        private InvoiceApprovalAndIssuanceService $approvalService,
        private InvoiceCorrectionCreatorService $correctionService,
        private InvoiceVisualizationService $visualizationService,
        private ?KsefV2SynchronizationOrchestrator $ksefOrchestrator = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        ?ResponseFactoryInterface $responseFactory = null,
        private ?AccountingKsefApiController $accountingApi = null,
        private ?CostInvoiceImportApiController $costImportApi = null,
    ) {
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    public function accounting(): ?AccountingKsefApiController
    {
        return $this->accountingApi;
    }

    public function costImport(): ?CostInvoiceImportApiController
    {
        return $this->costImportApi;
    }

    /** POST /api/v1/orders/{id}/generate-invoice */
    public function generateFromOrder(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolveContext($request);
        $gate = $this->checkGenerateFromOrderGate($request, $context);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        [$orderId, $dto, $tier] = $gate;
        $options = $dto instanceof GenerateInvoiceFromOrderDto ? $dto->toOptionsArray() : [];

        try {
            $result = $this->conversionService->generateFromCrmOrder($orderId, $context, $options, $tier);

            return $this->json(['success' => true, 'data' => $result], 201);
        } catch (PermissionDeniedException | RecordNotFoundException | InvoiceDomainException $e) {
            return $this->mapDomainError($e);
        }
    }

    /** POST /api/v1/invoices/{id}/status */
    public function transitionStatus(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolveContext($request);
        $gate = $this->checkWriteActionGate(
            $request,
            $context,
            ['edit', 'approve_invoice'],
            InvoiceStatusTransitionDto::class,
            self::ERROR_INVALID_INVOICE_ID
        );
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        /** @var array{0: int, 1: InvoiceStatusTransitionDto} $gate */
        [$invoiceId, $dto] = $gate;

        try {
            $target = InvoiceStatus::tryFrom($dto->targetStatus)
                ?? throw new InvoiceDomainException('Unsupported target status.', ['invalid_target_status'], 422);
            $updated = $this->approvalService->transitionStatus($invoiceId, $target, $context);
            $projected = InvoiceRecordAuthorizationGuard::projectStatusTransitionResult($updated);

            return $this->json(['success' => true, 'data' => $projected], 200);
        } catch (PermissionDeniedException | RecordNotFoundException | InvoiceDomainException $e) {
            return $this->mapDomainError($e);
        }
    }

    /** POST /api/v1/invoices/{id}/corrections */
    public function createCorrection(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolveContext($request);
        $gate = $this->checkWriteActionGate(
            $request,
            $context,
            ['create', 'create_invoice_correction'],
            CreateInvoiceCorrectionDto::class,
            'Invalid source invoice ID.'
        );
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }

        /** @var array{0: int, 1: CreateInvoiceCorrectionDto} $gate */
        [$invoiceId, $dto] = $gate;

        try {
            $result = $this->correctionService->createCorrectionDraft(
                $invoiceId,
                $dto->correctionReason,
                $dto->lines,
                $context,
                $dto->correctionType,
            );

            return $this->json(['success' => true, 'data' => $result], 201);
        } catch (PermissionDeniedException | RecordNotFoundException | InvoiceDomainException $e) {
            return $this->mapDomainError($e);
        }
    }

    /** GET /api/v1/invoices/{id}/visualization */
    public function visualize(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolveContext($request);
        $invoiceId = (int) ($request->getAttribute('id') ?? 0);
        $guardError = $this->requireAuthAndGuard($context) ?? $this->checkVisualizeGuard($invoiceId, $context);
        if ($guardError !== null) {
            return $guardError;
        }

        $query = $request->getQueryParams();
        $locale = isset($query['lang']) && in_array($query['lang'], ['pl', 'en'], true)
            ? (string) $query['lang']
            : 'pl';

        try {
            $visualization = $this->visualizationService->buildSalesInvoiceVisualization(
                $invoiceId,
                $locale,
                [],
                $context,
                $this->permissionGuard
            );

            return $this->json(['success' => true, 'data' => $visualization], 200);
        } catch (PermissionDeniedException | RecordNotFoundException | InvoiceDomainException $e) {
            return $this->mapDomainError($e);
        }
    }

    /** POST /api/v1/invoices/{id}/ksef-submit */
    public function submitToKsef(ServerRequestInterface $request): ResponseInterface
    {
        $context = $this->resolveContext($request);
        $invoiceId = (int) ($request->getAttribute('id') ?? 0);
        $guardError = $this->requireAuthAndGuard($context) ?? $this->checkKsefSubmitGuard($invoiceId, $context);
        if ($guardError !== null) {
            return $guardError;
        }

        try {
            /** @var KsefV2SynchronizationOrchestrator $orchestrator */
            $orchestrator = $this->ksefOrchestrator;
            $result = $orchestrator->submitAcceptedInvoice(
                $invoiceId,
                null,
                $context,
                $this->permissionGuard
            );

            return $this->json(['success' => true, 'data' => $result], 200);
        } catch (
            PermissionDeniedException | RecordNotFoundException | InvoiceDomainException | KsefIntegrationException $e
        ) {
            return $this->mapDomainError($e);
        }
    }

    /** @return array{0: int, 1: object, 2: AppTier}|ResponseInterface */
    private function checkGenerateFromOrderGate(
        ServerRequestInterface $request,
        PermissionContext $context,
    ): array|ResponseInterface {
        $authError = $this->requireAuthAndGuard($context);
        if ($authError !== null) {
            return $authError;
        }
        $tier = AppTier::tryFromTierId($context->actorTierId);
        $allowed = $tier !== null && $tier->hasCapability('workspace') && (
            $this->permissionGuard?->canAction($context, 'create', self::MODULE_INVOICES) === true
            || $this->permissionGuard?->canAction($context, 'generate_invoice_from_order', 'orders') === true
        );
        if (!$allowed || $tier === null) {
            return $this->json(['success' => false, 'error' => 'Access denied for invoice generation.'], 403);
        }
        $resolved = $this->validateIdAndDto($request, GenerateInvoiceFromOrderDto::class, 'Invalid order ID.');

        return $resolved instanceof ResponseInterface ? $resolved : [$resolved[0], $resolved[1], $tier];
    }

    /**
     * @template T of object
     * @param list<string>    $actions
     * @param class-string<T> $dtoClass
     * @return array{0: int, 1: object}|ResponseInterface
     */
    private function checkWriteActionGate(
        ServerRequestInterface $request,
        PermissionContext $context,
        array $actions,
        string $dtoClass,
        string $invalidIdError,
    ): array|ResponseInterface {
        $authError = $this->requireAuthAndGuard($context);
        if ($authError !== null) {
            return $authError;
        }
        $allowed = array_any(
            $actions,
            fn(string $act): bool => $this->permissionGuard?->canAction($context, $act, self::MODULE_INVOICES) === true
        );
        if (!$allowed) {
            return $this->json(['success' => false, 'error' => self::ERROR_ACCESS_DENIED], 403);
        }

        return $this->validateIdAndDto($request, $dtoClass, $invalidIdError);
    }

    private function requireAuthAndGuard(PermissionContext $context): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->json(['success' => false, 'error' => 'Authentication required.'], 401);
        }

        return $this->permissionGuard === null
            ? $this->json(['success' => false, 'error' => self::ERROR_ACCESS_DENIED], 403)
            : null;
    }

    /**
     * @template T of object
     * @param class-string<T> $dtoClass
     * @return array{0: int, 1: object}|ResponseInterface
     */
    private function validateIdAndDto(
        ServerRequestInterface $request,
        string $dtoClass,
        string $invalidIdError,
    ): array|ResponseInterface {
        $id = (int) ($request->getAttribute('id') ?? 0);
        if ($id <= 0) {
            return $this->json(['success' => false, 'error' => $invalidIdError], 400);
        }

        $validation = $this->validationService->validateRequest($request, $dtoClass);
        if (!$validation->isValid()) {
            return $this->json(['success' => false, 'errors' => $validation->getErrors()], 422);
        }

        return [$id, (object) $validation->getDto()];
    }

    private function checkVisualizeGuard(int $invoiceId, PermissionContext $context): ?ResponseInterface
    {
        if ($invoiceId <= 0) {
            return $this->json(['success' => false, 'error' => self::ERROR_INVALID_INVOICE_ID], 400);
        }
        $allowed = $this->permissionGuard?->canView($context, self::MODULE_INVOICES) === true
            || $this->permissionGuard?->canAction($context, 'visualize_invoice', self::MODULE_INVOICES) === true;

        return $allowed
            ? null
            : $this->json(['success' => false, 'error' => 'Access denied to invoice visualization.'], 403);
    }

    private function checkKsefSubmitGuard(int $invoiceId, PermissionContext $context): ?ResponseInterface
    {
        if ($invoiceId <= 0) {
            return $this->json(['success' => false, 'error' => self::ERROR_INVALID_INVOICE_ID], 400);
        }
        if ($this->ksefOrchestrator === null) {
            return $this->json(['success' => false, 'error' => 'KSeF orchestrator is not configured.'], 409);
        }
        $allowed = $this->permissionGuard?->canAction($context, 'submit_ksef_invoice', self::MODULE_INVOICES) === true
            || $this->permissionGuard?->canAction($context, 'ksef_sync', self::MODULE_INVOICES) === true;

        return $allowed
            ? null
            : $this->json(['success' => false, 'error' => 'Access denied for KSeF submission.'], 403);
    }

    private function resolveContext(ServerRequestInterface $request): PermissionContext
    {
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }
        if ($this->contextFactory !== null) {
            return $this->contextFactory->createFromRequest($request);
        }

        return new PermissionContext(actorUserId: 0, actorIp: '127.0.0.1', isSuperuser: false, ownerScopeEnabled: true);
    }

    private function mapDomainError(
        PermissionDeniedException | RecordNotFoundException | InvoiceDomainException | KsefIntegrationException $e,
    ): ResponseInterface {
        if ($e instanceof PermissionDeniedException) {
            return $this->json(['success' => false, 'error' => self::ERROR_ACCESS_DENIED], 403);
        }
        if ($e instanceof RecordNotFoundException) {
            return $this->json(['success' => false, 'error' => 'Requested resource was not found.'], 404);
        }

        error_log('[InvoicesApiController] ' . $e::class . ': ' . $e->getMessage());
        $rawCode = (int) $e->getCode();
        $defaultStatus = $e instanceof KsefIntegrationException ? 502 : 422;
        $status = ($rawCode >= 400 && $rawCode <= 599) ? $rawCode : $defaultStatus;
        $payload = $e instanceof KsefIntegrationException
            ? ['success' => false, 'error' => 'KSeF integration request failed.']
            : ['success' => false, 'error' => 'Invoice operation could not be completed.', 'codes' => $e->errors];

        return $this->json($payload, $status);
    }

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $payload, $status);
    }
}
