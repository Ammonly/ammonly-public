<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Logistics\Warehouses\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\CatalogWarehouseStockQueryDto;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\WarehouseCatalogItemsQueryDto;
use App\Modules\Workspace\Logistics\Warehouses\Application\Dto\WarehouseDocumentConversionDto;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\WarehouseDocumentConversionService;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\WarehouseStockQueryService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * HTMX fragment controller rendering `/htmx/logistics/*` interactive warehouse stock trees,
 * Warehouse 360° center-column assortment tables, and WZ/PZ conversion redirects.
 */
final readonly class LogisticsHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';

    public function __construct(
        private WarehouseStockQueryService $queryService,
        private WarehouseDocumentConversionService $conversionService,
        private ?TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private RequestValidationService $validationService = new RequestValidationService(),
    ) {
    }

    public function catalogWarehouseStock(
        ServerRequestInterface $request,
        string $itemType,
        int $itemId,
        PermissionContext $context,
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, CatalogWarehouseStockQueryDto::class);
        if ($this->twig === null || !$validated->isValid() || $validated->dto === null) {
            return $this->twig === null
                ? $this->alertResponse(503, 'Template renderer unavailable.')
                : $this->alertResponse(422, 'Invalid filter parameters.');
        }

        try {
            $overview = $this->queryService->getCatalogItemStockOverview($itemType, $itemId, $validated->dto, $context);
            $html = $this->twig->render('engine/partials/catalog_warehouse_stock_panel.twig', [
                'overview'  => $overview,
                'base_path' => $this->resolveBasePath($request),
            ]);

            return $this->htmlResponse(200, $html);
        } catch (Exception $e) {
            return $this->mapHtmlException($e);
        }
    }

    public function warehouseStockItems(
        ServerRequestInterface $request,
        int $warehouseId,
        PermissionContext $context,
    ): ResponseInterface {
        $validated = $this->validationService->validateRequest($request, WarehouseCatalogItemsQueryDto::class);
        if ($this->twig === null || !$validated->isValid() || $validated->dto === null) {
            return $this->twig === null
                ? $this->alertResponse(503, 'Template renderer unavailable.')
                : $this->alertResponse(422, 'Invalid filter parameters.');
        }

        try {
            $result = $this->queryService->getWarehouseCatalogItems($warehouseId, $validated->dto, $context);
            $html = $this->twig->render('engine/partials/warehouse_360_stock_items_table.twig', [
                'warehouse_id' => $warehouseId,
                'stock_data'   => $result,
                'base_path'    => $this->resolveBasePath($request),
            ]);

            return $this->htmlResponse(200, $html);
        } catch (Exception $e) {
            return $this->mapHtmlException($e);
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
            return $this->alertResponse(422, 'Invalid warehouse conversion payload.');
        }

        try {
            $result = $this->conversionService->convert(
                $sourceModule,
                $sourceId,
                $validated->dto,
                $context,
                $targetModule
            );
            $basePath = $this->resolveBasePath($request);
            $targetUrl = ($basePath !== '' && !str_starts_with($result['redirect_url'], $basePath))
                ? ($basePath . $result['redirect_url'])
                : $result['redirect_url'];

            return $request->hasHeader('HX-Request')
                ? $this->responseFactory->createResponse(200)->withHeader('HX-Redirect', $targetUrl)
                : $this->responseFactory->createResponse(303)->withHeader('Location', $targetUrl);
        } catch (Exception $e) {
            return $this->mapHtmlException($e);
        }
    }

    private function mapHtmlException(Exception $e): ResponseInterface
    {
        if (!$e instanceof ValidationException
            && !$e instanceof PermissionDeniedException
            && !$e instanceof RecordNotFoundException
        ) {
            error_log('[LogisticsHtmxController] Error: ' . $e->getMessage());
        }

        return match (true) {
            $e instanceof ValidationException => $this->alertResponse(422, $e->getMessage()),
            $e instanceof PermissionDeniedException => $this->alertResponse(403, 'Access denied.'),
            $e instanceof RecordNotFoundException => $this->alertResponse(404, 'Record not found.'),
            default => $this->alertResponse(500, 'Failed to process warehouse operation.'),
        };
    }

    private function resolveBasePath(ServerRequestInterface $request): string
    {
        $raw = $request->getAttribute('tier_base_path') ?? $request->getAttribute('base_path') ?? '';

        return is_string($raw) ? rtrim(trim($raw), '/') : '';
    }

    private function alertResponse(int $status, string $message): ResponseInterface
    {
        $escaped = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        return $this->htmlResponse($status, "<div class='alert alert-danger m-3'>{$escaped}</div>");
    }

    private function htmlResponse(int $status, string $html): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
