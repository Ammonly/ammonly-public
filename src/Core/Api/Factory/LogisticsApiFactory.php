<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Application\Service\LineItemsSchemaEngine;
use App\Core\Engine\Infrastructure\Repository\SqlLineItemFieldRepository;
use App\Core\Engine\Infrastructure\Repository\SqlLineItemRecordRepository;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Logistics\PurchaseOrders\Application\Service\CatalogPurchaseOrderCreatorService;
use App\Modules\Workspace\Logistics\PurchaseOrders\Infrastructure\Repository\SqlPurchaseOrderCatalogReadRepository;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\CommercialDocumentConversionBuilder;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\WarehouseDocumentConversionService;
use App\Modules\Workspace\Logistics\Warehouses\Application\Service\WarehouseStockQueryService;
use App\Modules\Workspace\Logistics\Warehouses\Infrastructure\Repository\SqlWarehouseStockReadRepository;
use App\Modules\Workspace\Logistics\Warehouses\Presentation\Api\LogisticsApiController;
use App\Modules\Workspace\Logistics\Warehouses\Presentation\Htmx\LogisticsHtmxController;
use Exception;
use PDO;
use Psr\Http\Message\ResponseFactoryInterface;
use ReflectionObject;
use Twig\Environment as TwigEnvironment;

/**
 * Infrastructure composition factory assembling PDO-backed Logistics services outside Presentation controllers.
 */
final readonly class LogisticsApiFactory
{
    public static function createApiController(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard = null,
    ): ?LogisticsApiController {
        $services = self::assembleServices($engineApi, $guard);

        return $services !== null
            ? new LogisticsApiController($services[0], $services[1], $factory, $services[2])
            : null;
    }

    public static function createHtmxController(
        ?CentralEngineApiController $engineApi,
        ?TwigEnvironment $twig,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard = null,
    ): ?LogisticsHtmxController {
        $services = self::assembleServices($engineApi, $guard);

        return $services !== null
            ? new LogisticsHtmxController($services[0], $services[1], $twig, $factory)
            : null;
    }

    /**
     * @return array{
     *     0: WarehouseStockQueryService,
     *     1: WarehouseDocumentConversionService,
     *     2: CatalogPurchaseOrderCreatorService
     * }|null
     */
    private static function assembleServices(
        ?CentralEngineApiController $engineApi,
        ?PermissionGuard $guard = null,
    ): ?array {
        $pdo = null;
        $crud = null;
        $effectiveGuard = null;
        if ($engineApi !== null && self::hasInitializedCrudService($engineApi)) {
            try {
                $crud = $engineApi->getCrudService();
                $pdo = $engineApi->getPdo();
                $effectiveGuard = $guard ?? $crud->getPermissionGuard();
            } catch (Exception $e) {
                error_log('[LogisticsApiFactory] Collaborator resolution error: ' . $e->getMessage());
            }
        }
        if ($crud === null || $effectiveGuard === null || !$pdo instanceof PDO) {
            return null;
        }

        $activePrefix = (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $prefix = $activePrefix === AppTier::panel()->prefix()
            ? AppTier::workspace()->prefix()
            : $activePrefix;
        $lineItemsService = new LineItemsApplicationService(
            new SqlLineItemFieldRepository($pdo, $prefix),
            $crud->getMetadataRepository(),
            new LineItemsSchemaEngine($pdo),
            new SqlLineItemRecordRepository($pdo),
            $effectiveGuard,
            $pdo
        );
        $readRepo = new SqlWarehouseStockReadRepository($pdo, $prefix);
        $poCatalogRepo = new SqlPurchaseOrderCatalogReadRepository($pdo, $prefix);
        $convBuilder = new CommercialDocumentConversionBuilder($crud->getMetadataRepository(), $poCatalogRepo);

        return [
            new WarehouseStockQueryService($readRepo, $crud, $effectiveGuard),
            new WarehouseDocumentConversionService($crud, $lineItemsService, $effectiveGuard, $readRepo, $convBuilder),
            new CatalogPurchaseOrderCreatorService(
                $crud,
                $lineItemsService,
                $effectiveGuard,
                $readRepo,
                $poCatalogRepo
            ),
        ];
    }

    private static function hasInitializedCrudService(CentralEngineApiController $engineApi): bool
    {
        $ref = new ReflectionObject($engineApi);

        return $ref->hasProperty('crudService')
            && $ref->getProperty('crudService')->isInitialized($engineApi);
    }
}
