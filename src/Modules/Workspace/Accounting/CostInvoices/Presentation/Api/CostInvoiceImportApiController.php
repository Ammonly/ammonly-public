<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Application\DTO\AllocatableOrdersQueryDto;
use App\Modules\Workspace\Accounting\CostInvoices\Application\DTO\AllocateCostInvoiceOrdersDto;
use App\Modules\Workspace\Accounting\CostInvoices\Application\DTO\CostInvoiceImportRequestDto;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\CostInvoiceIntakeOrchestrator;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\CostInvoiceOrderAllocationService;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Versioned REST API v1 controller for multi-file Cost Invoice import (`POST /api/v1/cost-invoices/import`)
 * and 1-click Supplier creation (`POST /api/v1/cost-invoices/{id}/create-supplier`).
 */
final readonly class CostInvoiceImportApiController
{
    use ApiResponseTrait;

    private const string MODULE_COST_INVOICES = 'cost_invoices';
    private const string ERR_ACCESS_DENIED = 'Access denied.';
    private const string ERR_AUTH_REQUIRED = 'Authentication required.';
    private const string ERR_UNAVAILABLE = 'Service unavailable.';
    private ResponseFactoryInterface $responseFactory;

    public function __construct(
        private CostInvoiceIntakeOrchestrator $intakeOrchestrator,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private RequestValidationService $validationService = new RequestValidationService(),
        ?ResponseFactoryInterface $responseFactory = null,
        private ?CostInvoiceOrderAllocationService $orderAllocationService = null,
    ) {
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    /** GET /api/v1/cost-invoices/{id}/allocatable-orders */
    public function listAllocatableOrders(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $invoiceId = (int) ($request->getAttribute('id') ?? 0);
        $preErr = $this->checkAllocationPrecondition($ctx, $invoiceId);
        if ($preErr !== null || $this->orderAllocationService === null) {
            return $preErr ?? $this->json(['success' => false, 'error' => self::ERR_UNAVAILABLE], 503);
        }
        $val = $this->validationService->validateRequest($request, AllocatableOrdersQueryDto::class);
        if (!$val->isValid() || !$val->dto instanceof AllocatableOrdersQueryDto) {
            return $this->json(['success' => false, 'errors' => $val->getErrors()], 422);
        }

        return $this->executeAllocationAction(
            fn (): array => $this->orderAllocationService->listAllocatableOrders($invoiceId, $val->dto, $ctx)
        );
    }

    /** POST /api/v1/cost-invoices/{id}/allocate-orders */
    public function allocateOrders(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $invoiceId = (int) ($request->getAttribute('id') ?? 0);
        $preErr = $this->checkAllocationPrecondition($ctx, $invoiceId);
        if ($preErr !== null || $this->orderAllocationService === null) {
            return $preErr ?? $this->json(['success' => false, 'error' => self::ERR_UNAVAILABLE], 503);
        }
        $val = $this->validationService->validateRequest($request, AllocateCostInvoiceOrdersDto::class);
        if (!$val->isValid() || !$val->dto instanceof AllocateCostInvoiceOrdersDto) {
            return $this->json(['success' => false, 'errors' => $val->getErrors()], 422);
        }

        return $this->executeAllocationAction(
            fn (): array => $this->orderAllocationService->allocateOrders($invoiceId, $val->dto, $ctx)
        );
    }

    private function checkAllocationPrecondition(PermissionContext $ctx, int $invoiceId): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            return $this->json(['success' => false, 'error' => self::ERR_AUTH_REQUIRED], 401);
        }
        if ($invoiceId <= 0) {
            return $this->json(['success' => false, 'error' => 'Invalid cost invoice ID.'], 400);
        }

        return $this->orderAllocationService === null
            ? $this->json(['success' => false, 'error' => self::ERR_UNAVAILABLE], 503)
            : null;
    }

    /** @param callable(): array<string, mixed> $op */
    private function executeAllocationAction(callable $op): ResponseInterface
    {
        try {
            $response = $this->json(['success' => true, 'data' => $op()], 200);
        } catch (PermissionDeniedException) {
            $response = $this->json(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        } catch (RecordNotFoundException) {
            $response = $this->json(['success' => false, 'error' => 'Requested record was not found.'], 404);
        } catch (InvoiceDomainException $e) {
            $response = $this->json(['success' => false, 'error' => $e->getMessage(), 'codes' => $e->errors], 422);
        }

        return $response;
    }

    /** POST /api/v1/cost-invoices/import */
    public function importBatch(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $gate = $this->prepareValidatedBatch($request, $ctx);
        if ($gate instanceof ResponseInterface) {
            return $gate;
        }
        [$stagedItems, $locale] = $gate;
        $tier = AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::workspace();
        $reqId = $ctx->requestId !== '' ? $ctx->requestId : bin2hex(random_bytes(8));

        return $this->executeBatchItems($tier, $ctx, $stagedItems, $locale, $reqId);
    }

    /** POST /api/v1/cost-invoices/{id}/create-supplier */
    public function createSupplier(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = $this->resolveContext($request);
        $invoiceId = (int) ($request->getAttribute('id') ?? 0);
        $guardErr = $this->checkCreateSupplierGate($ctx, $invoiceId);
        if ($guardErr !== null) {
            return $guardErr;
        }

        try {
            $result = $this->intakeOrchestrator->createAndLinkSupplier($invoiceId, $ctx);
            $response = $this->json(['success' => true, 'data' => $result], !empty($result['created_new']) ? 201 : 200);
        } catch (PermissionDeniedException) {
            $response = $this->json(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
        } catch (RecordNotFoundException) {
            $response = $this->json(['success' => false, 'error' => 'Cost invoice was not found.'], 404);
        }

        return $response;
    }

    /**
     * @return array{0: list<array{name: string, bytes: ?string, error: ?string}>, 1: string}|ResponseInterface
     */
    private function prepareValidatedBatch(
        ServerRequestInterface $request,
        PermissionContext $ctx,
    ): array|ResponseInterface {
        $authErr = $this->assertImportAccess($ctx);
        $validation = $this->validationService->validateRequest($request, CostInvoiceImportRequestDto::class);
        if ($authErr !== null || !$validation->isValid()) {
            return $authErr ?? $this->json(['success' => false, 'errors' => $validation->getErrors()], 422);
        }
        /** @var CostInvoiceImportRequestDto $dto */
        $dto = $validation->getDto();
        $staged = $this->collectUploadedAndDtoFiles($request->getUploadedFiles(), $dto);
        if ($staged === [] || count($staged) > CostInvoiceIntakeOrchestrator::MAX_BATCH_FILES) {
            $msg = $staged === []
                ? 'No invoice files provided for import.'
                : 'Maximum 20 files allowed per batch request.';

            return $this->json(['success' => false, 'error' => $msg], 422);
        }

        return [$staged, in_array($dto->locale, ['pl', 'en'], true) ? $dto->locale : 'en'];
    }

    private function checkCreateSupplierGate(PermissionContext $ctx, int $invoiceId): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            return $this->json(['success' => false, 'error' => self::ERR_AUTH_REQUIRED], 401);
        }
        if ($invoiceId <= 0) {
            return $this->json(['success' => false, 'error' => 'Invalid cost invoice ID.'], 400);
        }

        return $this->canCreateAndLinkSupplier($ctx)
            ? null
            : $this->json(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
    }

    private function assertImportAccess(PermissionContext $ctx): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            return $this->json(['success' => false, 'error' => self::ERR_AUTH_REQUIRED], 401);
        }
        $tier = AppTier::tryFromTierId($ctx->actorTierId);
        $allowed = $tier !== null
            && $tier->hasCapability('workspace')
            && $this->permissionGuard?->canAction($ctx, 'create', self::MODULE_COST_INVOICES) === true;

        return $allowed ? null : $this->json(['success' => false, 'error' => self::ERR_ACCESS_DENIED], 403);
    }

    private function canCreateAndLinkSupplier(PermissionContext $ctx): bool
    {
        if ($this->permissionGuard === null) {
            return false;
        }
        $canInv = $this->permissionGuard->canAction($ctx, 'edit', self::MODULE_COST_INVOICES)
            || $this->permissionGuard->canAction($ctx, 'create', self::MODULE_COST_INVOICES);

        return $canInv && $this->permissionGuard->canAction($ctx, 'create', 'suppliers');
    }

    /**
     * @param array<string, mixed> $uploadedTree
     * @return list<array{name: string, bytes: ?string, error: ?string}>
     */
    private function collectUploadedAndDtoFiles(array $uploadedTree, CostInvoiceImportRequestDto $dto): array
    {
        $items = [];
        foreach ($this->flattenUploadedFiles($uploadedTree) as $upFile) {
            if ($upFile->getError() !== UPLOAD_ERR_OK) {
                $items[] = [
                    'name' => $upFile->getClientFilename() ?: 'upload',
                    'bytes' => null,
                    'error' => 'File upload error code ' . $upFile->getError(),
                ];
                continue;
            }
            $stream = $upFile->getStream();
            $stream->rewind();
            $items[] = [
                'name' => $upFile->getClientFilename() ?: 'invoice.pdf',
                'bytes' => $stream->getContents(),
                'error' => null,
            ];
        }

        foreach ($dto->files as $entry) {
            $name = trim((string) ($entry['name'] ?? 'invoice.pdf'));
            $rawB64 = trim((string) ($entry['data_base64'] ?? ($entry['dataBase64'] ?? '')));
            if (str_starts_with($rawB64, 'data:')) {
                $comma = strpos($rawB64, ',');
                $rawB64 = $comma !== false ? substr($rawB64, $comma + 1) : '';
            }
            $decoded = base64_decode(preg_replace('/\s+/', '', $rawB64) ?? '', true);
            $items[] = is_string($decoded) && $decoded !== ''
                ? ['name' => $name, 'bytes' => $decoded, 'error' => null]
                : ['name' => $name, 'bytes' => null, 'error' => 'Malformed base64 file payload.'];
        }

        return $items;
    }

    /**
     * @param array<mixed> $tree
     * @return list<UploadedFileInterface>
     */
    private function flattenUploadedFiles(array $tree): array
    {
        $flat = [];
        foreach ($tree as $node) {
            if ($node instanceof UploadedFileInterface) {
                $flat[] = $node;
            } elseif (is_array($node)) {
                $flat = [...$flat, ...$this->flattenUploadedFiles($node)];
            }
        }

        return $flat;
    }

    /**
     * @param list<array{name: string, bytes: ?string, error: ?string}> $stagedItems
     */
    private function executeBatchItems(
        AppTier $tier,
        PermissionContext $ctx,
        array $stagedItems,
        string $locale,
        string $reqId,
    ): ResponseInterface {
        $results = [];
        $created = 0;
        $duplicates = 0;
        $failed = 0;

        foreach ($stagedItems as $idx => $item) {
            if ($item['bytes'] === null) {
                $failed++;
                $results[] = ['status' => 'failed', 'file_name' => $item['name'], 'error' => $item['error']];
                continue;
            }
            try {
                $res = $this->intakeOrchestrator->importRawBytes(
                    $tier, $ctx, $item['name'], $item['bytes'], $locale, $reqId . '-' . $idx
                );
                $res['status'] === 'created' ? $created++ : $duplicates++;
                $results[] = $res;
            } catch (InvoiceDomainException $e) {
                $failed++;
                $code = $e->errors[0] ?? 'validation_failed';
                $results[] = ['status' => 'failed', 'file_name' => $item['name'], 'error' => $code];
            } catch (AiCopilotException $e) {
                $failed++;
                $results[] = [
                    'status' => 'failed',
                    'file_name' => $item['name'],
                    'error' => $e->getMessage(),
                    'error_code' => $e->errorCode,
                ];
            }
        }

        $httpStatus = 422;
        if ($created > 0) {
            $httpStatus = 201;
        } elseif ($duplicates > 0) {
            $httpStatus = 200;
        }

        return $this->json([
            'success' => ($created + $duplicates) > 0,
            'data' => [
                'created_count' => $created,
                'duplicate_count' => $duplicates,
                'failed_count' => $failed,
                'items' => $results,
            ],
        ], $httpStatus);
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

    /** @param array<string, mixed> $payload */
    private function json(array $payload, int $status): ResponseInterface
    {
        return $this->buildJsonResponse($this->responseFactory, $payload, $status);
    }
}
