<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Products\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Application\Service\InventoryCalculationService;
use App\Core\Engine\Application\Service\InventorySchemaEngine;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlInventoryFieldRepository;
use App\Core\Engine\Infrastructure\Repository\SqlInventoryRecordRepository;
use App\Core\Engine\Presentation\Api\InventoryFieldsApiController;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Inventory\Application\Service\InventoryCurrencyResolver;
use App\Modules\Inventory\Presentation\Api\InventoryItemsApiController;
use App\Modules\Inventory\Presentation\Htmx\InventoryItemsHtmxController;
use App\Modules\Inventory\Presentation\Htmx\InventorySettingsHtmxController;
use App\Modules\Inventory\Presentation\Web\InventorySettingsWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Modular Bootstrap provider for Dynamic Inventory tables, fields, calculations, and controllers.
 *
 * @package App\Modules\User\Products\Config
 */
final readonly class InventoryBootstrapProvider
{
    public function __construct(
        private Psr17Factory $psr17Factory
    ) {
    }

    /**
     * @param array{
     *     instanceContextManager?: ?InstanceContextManagerInterface,
     *     userPdo?: ?PDO,
     *     currencyRepo?: ?CurrencyRepositoryInterface,
     *     remoteGateway?: ?RemoteInstanceEngineGatewayInterface,
     *     crudService?: ?UniversalCrudServiceInterface,
     *     contextFactory?: ?PermissionContextFactory
     * } $options
     * @return array{
     *     apis: array<string, object>,
     *     inventory_service: InventoryApplicationService,
     *     inventory_web: InventorySettingsWebController,
     *     inventory_htmx: InventorySettingsHtmxController,
     *     inventory_items_htmx: InventoryItemsHtmxController
     * }
     */
    public function initializeInventoryControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        MetadataRepositoryInterface $metadataRepo,
        array $options = []
    ): array {
        $instanceContextManager = $options['instanceContextManager'] ?? null;
        $userPdo = $options['userPdo'] ?? null;
        $currencyRepo = $options['currencyRepo'] ?? null;
        $remoteGateway = $options['remoteGateway'] ?? null;
        $fieldRepo = new SqlInventoryFieldRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $recordRepo = new SqlInventoryRecordRepository($pdo, $instanceContextManager, $userPdo);
        $schemaEngine = new InventorySchemaEngine($pdo, $instanceContextManager, $userPdo);
        $calculationService = new InventoryCalculationService();

        $crudService = ($options['crudService'] ?? null) instanceof UniversalCrudServiceInterface
            ? $options['crudService']
            : null;
        $fallbackGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $permissionGuard = $fallbackGuard;
        if ($crudService instanceof \App\Core\Engine\Application\Service\UniversalCrudService) {
            try {
                $permissionGuard = $crudService->getPermissionGuard();
            } catch (\RuntimeException) {
                $permissionGuard = $fallbackGuard;
            }
        }
        $inventoryService = new InventoryApplicationService(
            $fieldRepo,
            $metadataRepo,
            $schemaEngine,
            $recordRepo,
            $permissionGuard,
            $userPdo ?? $pdo
        );
        $profileName = isset($sec->activeProfile) ? $sec->activeProfile->name : 'crm';
        $providedFactory = $options['contextFactory'] ?? null;
        $contextFactory = null;
        if ($providedFactory instanceof PermissionContextFactory) {
            $contextFactory = $providedFactory;
        } elseif (isset($sec->session)) {
            $contextFactory = new PermissionContextFactory($sec->session, $pdo, $profileName);
        }

        $inventoryWeb = new InventorySettingsWebController(
            $inventoryService,
            $sec->twig,
            $this->psr17Factory,
            $instanceContextManager,
            $profileName,
            $permissionGuard,
            $contextFactory
        );
        $inventoryHtmx = new InventorySettingsHtmxController(
            $inventoryService,
            $sec->twig,
            $this->psr17Factory,
            $permissionGuard,
            $contextFactory
        );
        $currencyResolver = new InventoryCurrencyResolver($currencyRepo, $pdo, $prefix);
        $inventoryItemsHtmx = new InventoryItemsHtmxController(
            $inventoryService,
            $sec->twig,
            $this->psr17Factory,
            $currencyResolver,
            [
                'calculationService'     => $calculationService,
                'instanceContextManager' => $instanceContextManager,
                'remoteGateway'          => $remoteGateway,
                'pdo'                    => $pdo,
                'permissionGuard'        => $permissionGuard,
                'contextFactory'         => $contextFactory,
                'crudService'            => $crudService,
            ]
        );
        $inventoryApi = new InventoryFieldsApiController(
            $fieldRepo,
            $inventoryService,
            $this->psr17Factory,
            $permissionGuard
        );
        $recordSynchronizer = new \App\Modules\Inventory\Application\Service\InventoryRecordSynchronizer(
            $metadataRepo,
            $remoteGateway,
            $pdo,
            $instanceContextManager,
            null,
            $permissionGuard,
            $crudService
        );
        $inventoryItemsApi = new InventoryItemsApiController(
            $inventoryService,
            $metadataRepo,
            $calculationService,
            $this->psr17Factory,
            $instanceContextManager,
            $remoteGateway,
            $permissionGuard,
            $crudService,
            $recordSynchronizer
        );

        return [
            'apis' => [
                'inventory_fields' => $inventoryApi,
                'inventory_items' => $inventoryItemsApi,
            ],
            'inventory_service' => $inventoryService,
            'inventory_web' => $inventoryWeb,
            'inventory_htmx' => $inventoryHtmx,
            'inventory_items_htmx' => $inventoryItemsHtmx,
        ];
    }
}
