<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Logistics\PurchaseOrders\Application\Dto\CatalogReorderPreviewQueryDto;
use App\Modules\Workspace\Logistics\PurchaseOrders\Application\Dto\CreatePurchaseOrderFromCatalogDto;
use App\Modules\Workspace\Logistics\PurchaseOrders\Application\Service\CatalogPurchaseOrderCreatorService;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\CatalogWarehouseStockQueryDto;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\WarehouseCatalogItemsQueryDto;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\WarehouseDocumentConversionDto;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\WarehouseDocumentConversionService;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\WarehouseStockQueryService;
use App\Shared\Infrastructure\Http\ApiJsonResponder;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Versioned REST API controller for warehouse stock overviews, Warehouse 360° stock listings,
 * catalog-to-purchase-order reorder creation, and document conversions (`/api/v1/logistics/*`).
 */
final readonly class LogisticsApiController
{
    private const string VALIDATION_FAILED_MSG = 'Validation failed';

    private ApiJsonResponder $responder;

    public function __construct(
        private WarehouseStockQueryService $queryService,
        private WarehouseDocumentConversionService $conversionService,
        ResponseFactoryInterface $responseFactory,
        private ?CatalogPurchaseOrderCreatorService $purchaseOrderCreator = null,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
        $this->responder = new ApiJsonResponder($responseFactory);
    }

    public function catalogWarehouseStock(
        ServerRequestInterface $request,
        string $itemType,
        int $itemId,
        PermissionContext $context,
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, CatalogWarehouseStockQueryDto::class);
        if (!$validated->isValid() || $validated->dto === null) {
            return $this->responder->validation($validated->errors, self::VALIDATION_FAILED_MSG, $request);
        }

        try {
            $data = $this->queryService->getCatalogItemStockOverview($itemType, $itemId, $validated->dto, $context);

            return $this->responder->success($data, 200);
        } catch (Exception $e) {
            return $this->responder->fromException($e, $request);
        }
    }

    public function warehouseStockItems(
        ServerRequestInterface $request,
        int $warehouseId,
        PermissionContext $context,
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, WarehouseCatalogItemsQueryDto::class);
        if (!$validated->isValid() || $validated->dto === null) {
            return $this->responder->validation($validated->errors, self::VALIDATION_FAILED_MSG, $request);
        }

        try {
            $res = $this->queryService->getWarehouseCatalogItems($warehouseId, $validated->dto, $context);

            return $this->responder->success([
                'warehouse_id' => $warehouseId,
                'items'        => $res['items'],
                'filters'      => $res['filters'],
                'page'         => $res['page'],
                'per_page'     => $res['per_page'],
                'total_count'  => $res['total_count'],
                'total_pages'  => $res['total_pages'],
            ], 200);
        } catch (Exception $e) {
            return $this->responder->fromException($e, $request);
        }
    }

    public function convertToWarehouseDocument(
        ServerRequestInterface $request,
        string $sourceModule,
        int $sourceId,
        PermissionContext $context,
        ?string $targetModule = null,
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, WarehouseDocumentConversionDto::class);
        if (!$validated->isValid() || $validated->dto === null) {
            return $this->responder->validation($validated->errors, self::VALIDATION_FAILED_MSG, $request);
        }

        try {
            $data = $this->conversionService->convert(
                $sourceModule,
                $sourceId,
                $validated->dto,
                $context,
                $targetModule
            );

            return $this->responder->success($data, 201);
        } catch (Exception $e) {
            return $this->responder->fromException($e, $request);
        }
    }

    public function reorderPreview(
        ServerRequestInterface $request,
        PermissionContext $context,
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, CatalogReorderPreviewQueryDto::class);
        if ($this->purchaseOrderCreator === null || !$validated->isValid() || $validated->dto === null) {
            return $this->purchaseOrderCreator === null
                ? $this->responder->error('Purchase Order service unavailable.', 503, null, 'UNAVAILABLE', $request)
                : $this->responder->validation($validated->errors, self::VALIDATION_FAILED_MSG, $request);
        }

        try {
            return $this->responder->success(
                $this->purchaseOrderCreator->previewReorder($validated->dto, $context),
                200
            );
        } catch (Exception $e) {
            return $this->responder->fromException($e, $request);
        }
    }

    public function createPurchaseOrderFromCatalog(
        ServerRequestInterface $request,
        PermissionContext $context,
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, CreatePurchaseOrderFromCatalogDto::class);
        if ($this->purchaseOrderCreator === null || !$validated->isValid() || $validated->dto === null) {
            return $this->purchaseOrderCreator === null
                ? $this->responder->error('Purchase Order service unavailable.', 503, null, 'UNAVAILABLE', $request)
                : $this->responder->validation($validated->errors, self::VALIDATION_FAILED_MSG, $request);
        }

        try {
            return $this->responder->success(
                $this->purchaseOrderCreator->createFromCatalog($validated->dto, $context),
                201
            );
        } catch (Exception $e) {
            return $this->responder->fromException($e, $request);
        }
    }
}
