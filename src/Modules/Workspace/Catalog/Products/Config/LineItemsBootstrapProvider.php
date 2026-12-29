<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Catalog\Products\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Application\Service\LineItemsCalculationService;
use App\Core\Engine\Application\Service\LineItemsSchemaEngine;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlLineItemFieldRepository;
use App\Core\Engine\Infrastructure\Repository\SqlLineItemRecordRepository;
use App\Core\Engine\Presentation\Api\LineItemFieldsApiController;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Modules\Panel\Finance\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Workspace\Start\LineItems\Application\Service\LineItemCurrencyResolver;
use App\Modules\Workspace\Start\LineItems\Presentation\Api\LineItemsApiController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Web\LineItemsSettingsWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Modular Bootstrap provider for Dynamic Inventory tables, fields, calculations, and controllers.
 *
 * @package App\Modules\Workspace\Start\Users\Products\Config
 */
final readonly class LineItemsBootstrapProvider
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
     *     inventory_service: LineItemsApplicationService,
     *     inventory_web: LineItemsSettingsWebController,
     *     inventory_htmx: LineItemsSettingsHtmxController,
     *     inventory_items_htmx: LineItemsHtmxController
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
        $fieldRepo = new SqlLineItemFieldRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $recordRepo = new SqlLineItemRecordRepository($pdo, $instanceContextManager, $userPdo);
        $schemaEngine = new LineItemsSchemaEngine($pdo, $instanceContextManager, $userPdo);
        $calculationService = new LineItemsCalculationService();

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
        $inventoryService = new LineItemsApplicationService(
            $fieldRepo,
            $metadataRepo,
            $schemaEngine,
            $recordRepo,
            $permissionGuard,
            $userPdo ?? $pdo
        );
        $profileName = isset($sec->activeProfile) ? $sec->activeProfile->name : 'workspace';
        $providedFactory = $options['contextFactory'] ?? null;
        $contextFactory = null;
        if ($providedFactory instanceof PermissionContextFactory) {
            $contextFactory = $providedFactory;
        } elseif (isset($sec->session)) {
            $contextFactory = new PermissionContextFactory($sec->session, $pdo, $profileName);
        }

        $inventoryWeb = new LineItemsSettingsWebController(
            $inventoryService,
            $sec->twig,
            $this->psr17Factory,
            $instanceContextManager,
            $profileName,
            $permissionGuard,
            $contextFactory
        );
        $inventoryHtmx = new LineItemsSettingsHtmxController(
            $inventoryService,
            $sec->twig,
            $this->psr17Factory,
            $permissionGuard,
            $contextFactory
        );
        $currencyResolver = new LineItemCurrencyResolver($currencyRepo, $pdo, $prefix);
        $inventoryItemsHtmx = new LineItemsHtmxController(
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
        $inventoryApi = new LineItemFieldsApiController(
            $fieldRepo,
            $inventoryService,
            $this->psr17Factory,
            $permissionGuard
        );
        $recordSynchronizer = new \App\Modules\Workspace\Start\LineItems\Application\Service\LineItemRecordSynchronizer(
            $metadataRepo,
            $remoteGateway,
            $pdo,
            $instanceContextManager,
            null,
            $permissionGuard,
            $crudService
        );
        $inventoryItemsApi = new LineItemsApiController(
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
