<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Products\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Bootstrap\Provider\SalesWorkflowBootstrapProvider;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\DataMappingApplicationService;
use App\Core\Engine\Application\Service\InventoryApplicationService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlDataMappingRepository;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Modules\Tax\Config\TaxAndDiscountBootstrapProvider;
use App\Modules\Currencies\Application\DataSource\CurrenciesDynamicDataProvider;
use App\Modules\Currencies\Application\Service\CurrencySyncService;
use App\Modules\Currencies\Application\Service\CurrencyTierScopeResolver;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Currencies\Infrastructure\Repository\SqlCurrencyRepository;
use App\Modules\Currencies\Presentation\Api\CurrenciesApiController;
use App\Modules\Currencies\Presentation\Web\CurrenciesWebController;
use App\Modules\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Discount\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Discount\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use App\Modules\Inventory\Presentation\Htmx\InventoryItemsHtmxController;
use App\Modules\Inventory\Presentation\Htmx\InventorySettingsHtmxController;
use App\Modules\Inventory\Presentation\Web\InventorySettingsWebController;
use App\Modules\Quotes\Application\Service\QuoteConversionApplicationService;
use App\Modules\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Tax\Presentation\Htmx\TaxHtmxController;
use App\Modules\Tax\Presentation\Web\TaxSettingsWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Modular Bootstrap provider encapsulating instantiations of all Commerce subsystems.
 *
 * @package App\Modules\User\Products\Config
 */
final readonly class CommerceBootstrapProvider
{
    private TaxAndDiscountBootstrapProvider $taxAndDiscountProvider;
    private InventoryBootstrapProvider $inventoryProvider;

    public function __construct(
        private Psr17Factory $psr17Factory
    ) {
        $this->taxAndDiscountProvider = new TaxAndDiscountBootstrapProvider($this->psr17Factory);
        $this->inventoryProvider = new InventoryBootstrapProvider($this->psr17Factory);
    }

    /**
     * @param array{
     *     instanceContextManager?: ?InstanceContextManagerInterface,
     *     userPdo?: ?PDO,
     *     remoteGateway?: ?RemoteInstanceEngineGatewayInterface
     * } $options
     * @return array{
     *     apis: array<string, object>,
     *     tax_web: TaxSettingsWebController,
     *     tax_htmx: TaxHtmxController,
     *     discount_web: DiscountSettingsWebController,
     *     discount_htmx: DiscountHtmxController,
     *     currencies_web: CurrenciesWebController,
     *     currencies_api: CurrenciesApiController,
     *     currencies_data_provider: CurrenciesDynamicDataProvider,
     *     inventory_service: InventoryApplicationService,
     *     inventory_web: InventorySettingsWebController,
     *     inventory_htmx: InventorySettingsHtmxController,
     *     inventory_items_htmx: InventoryItemsHtmxController,
     *     mapping_service: DataMappingApplicationService,
     *     mapping_web: DataMappingWebController,
     *     mapping_htmx: DataMappingHtmxController,
     *     quote_conversion_web: QuoteConversionWebController,
     *     sales_workflow: array<string, mixed>
     * }
     */
    public function registerAll(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        MetadataRepositoryInterface $metadataRepo,
        UniversalCrudServiceInterface $crudService,
        PermissionContextFactory $contextFactory,
        array $options = []
    ): array {
        $instanceContextManager = $options['instanceContextManager'] ?? null;
        $userPdo = $options['userPdo'] ?? null;
        $remoteGateway = $options['remoteGateway'] ?? null;

        $tax = $this->initializeTaxControllers($pdo, $prefix, $sec, $instanceContextManager, $userPdo);
        $discount = $this->initializeDiscountControllers($pdo, $prefix, $sec, $instanceContextManager, $userPdo);
        $currencies = $this->initializeCurrenciesControllers($pdo, $prefix, $sec, $instanceContextManager, $userPdo);
        $inventory = $this->inventoryProvider->initializeInventoryControllers(
            $pdo,
            $prefix,
            $sec,
            $metadataRepo,
            [
                'instanceContextManager' => $instanceContextManager,
                'userPdo' => $userPdo,
                'currencyRepo' => $currencies['currency_repo'] ?? null,
                'remoteGateway' => $remoteGateway,
                'crudService' => $crudService,
                'contextFactory' => $contextFactory,
            ]
        );
        $mapping = $this->initializeDataMappingControllers(
            $pdo,
            $prefix,
            $sec,
            $metadataRepo,
            $instanceContextManager,
            $userPdo
        );
        $resolvedGuard = $this->resolvePermissionGuard($sec, $crudService);
        $quotes = $this->initializeQuotesControllers(
            $crudService,
            $metadataRepo,
            $mapping['mapping_service'],
            $inventory['inventory_service'],
            $contextFactory,
            [
                'pdo' => $pdo,
                'instanceContextManager' => $instanceContextManager,
                'userPdo' => $userPdo,
                'permissionGuard' => $resolvedGuard,
            ]
        );
        $sales = (new SalesWorkflowBootstrapProvider($this->psr17Factory))->initialize(
            $pdo,
            $sec,
            $metadataRepo,
            $crudService,
            $inventory['inventory_service'],
            $contextFactory,
            ['mapping_service' => $mapping['mapping_service'], 'permission_guard' => $resolvedGuard]
        );

        return [
            'apis' => array_merge(
                $tax['apis'],
                $discount['apis'],
                $currencies['apis'],
                $inventory['apis'],
                $sales['apis']
            ),
            'tax_web' => $tax['tax_web'],
            'tax_htmx' => $tax['tax_htmx'],
            'discount_web' => $discount['discount_web'],
            'discount_htmx' => $discount['discount_htmx'],
            'currencies_web' => $currencies['currencies_web'],
            'currencies_api' => $currencies['currencies_api'],
            'currencies_data_provider' => $currencies['currencies_data_provider'],
            'inventory_service' => $inventory['inventory_service'],
            'inventory_web' => $inventory['inventory_web'],
            'inventory_htmx' => $inventory['inventory_htmx'],
            'inventory_items_htmx' => $inventory['inventory_items_htmx'],
            'mapping_service' => $mapping['mapping_service'],
            'mapping_web' => $mapping['mapping_web'],
            'mapping_htmx' => $mapping['mapping_htmx'],
            'quote_conversion_web' => $quotes['quote_conversion_web'],
            'sales_workflow' => $sales,
        ];
    }

    /** @return array{apis: array<string, object>, tax_web: TaxSettingsWebController, tax_htmx: TaxHtmxController} */
    public function initializeTaxControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        return $this->taxAndDiscountProvider->initializeTaxControllers(
            $pdo,
            $prefix,
            $sec,
            $instanceContextManager,
            $userPdo
        );
    }

    /**
     * @return array{
     *     apis: array<string, object>,
     *     discount_web: DiscountSettingsWebController,
     *     discount_htmx: DiscountHtmxController
     * }
     */
    public function initializeDiscountControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        return $this->taxAndDiscountProvider->initializeDiscountControllers(
            $pdo,
            $prefix,
            $sec,
            $instanceContextManager,
            $userPdo
        );
    }

    /**
     * @param array{
     *     instanceContextManager?: ?InstanceContextManagerInterface,
     *     userPdo?: ?PDO,
     *     currencyRepo?: ?CurrencyRepositoryInterface,
     *     remoteGateway?: ?RemoteInstanceEngineGatewayInterface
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
        return $this->inventoryProvider->initializeInventoryControllers($pdo, $prefix, $sec, $metadataRepo, $options);
    }

    /**
     * @return array{
     *     currency_repo: CurrencyRepositoryInterface,
     *     currency_sync: CurrencySyncService,
     *     currencies_web: CurrenciesWebController,
     *     currencies_api: CurrenciesApiController,
     *     currencies_data_provider: CurrenciesDynamicDataProvider,
     *     apis: array<string, object>
     * }
     */
    public function initializeCurrenciesControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        $currencyRepo = new SqlCurrencyRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $syncService = new CurrencySyncService(new TierExchangeRatesProviderResolver($pdo, $prefix), $currencyRepo);
        $scopeResolver = new CurrencyTierScopeResolver($currencyRepo, $syncService, $pdo, $prefix);

        $permissionGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $session = isset($sec->session) ? $sec->session : null;
        $currenciesWeb = new CurrenciesWebController(
            $currencyRepo, $sec->twig, $this->psr17Factory, $instanceContextManager,
            $sec->activeProfile->name, $permissionGuard, $session, $scopeResolver
        );
        $currenciesApi = new CurrenciesApiController(
            $currencyRepo, $syncService, $this->psr17Factory, null, $permissionGuard, $scopeResolver
        );
        $currenciesDataProvider = new CurrenciesDynamicDataProvider($currencyRepo);

        return [
            'currency_repo' => $currencyRepo,
            'currency_sync' => $syncService,
            'currencies_web' => $currenciesWeb,
            'currencies_api' => $currenciesApi,
            'currencies_data_provider' => $currenciesDataProvider,
            'apis' => [
                'currencies' => $currenciesApi,
            ],
        ];
    }

    /**
     * @return array{
     *     mapping_service: DataMappingApplicationService,
     *     mapping_web: DataMappingWebController,
     *     mapping_htmx: DataMappingHtmxController
     * }
     */
    public function initializeDataMappingControllers(
        ?PDO $pdo,
        string $prefix,
        SecurityAndTemplateConfigurator $sec,
        MetadataRepositoryInterface $metadataRepo,
        ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        $dataMappingRepo = new SqlDataMappingRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $dataMappingService = new DataMappingApplicationService($dataMappingRepo);
        $permissionGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $session = isset($sec->session) ? $sec->session : null;
        $dataMappingWeb = new DataMappingWebController(
            $dataMappingService,
            $metadataRepo,
            $sec->twig,
            $this->psr17Factory,
            $instanceContextManager,
            $sec->activeProfile->name,
            $permissionGuard,
            $session
        );
        $dataMappingHtmx = new DataMappingHtmxController(
            $dataMappingService,
            $metadataRepo,
            $sec->twig,
            $this->psr17Factory,
            $permissionGuard,
            $session
        );

        return [
            'mapping_service' => $dataMappingService,
            'mapping_web' => $dataMappingWeb,
            'mapping_htmx' => $dataMappingHtmx,
        ];
    }

    /**
     * @param array{
     *     pdo?: ?PDO,
     *     instanceContextManager?: ?InstanceContextManagerInterface,
     *     userPdo?: ?PDO,
     *     permissionGuard?: ?PermissionGuard
     * } $options
     * @return array{quote_conversion_web: QuoteConversionWebController}
     */
    public function initializeQuotesControllers(
        UniversalCrudServiceInterface $crudService,
        MetadataRepositoryInterface $metadataRepo,
        DataMappingApplicationService $dataMappingService,
        InventoryApplicationService $inventoryService,
        PermissionContextFactory $contextFactory,
        array $options = []
    ): array {
        $quoteConversionService = new QuoteConversionApplicationService(
            $crudService,
            $metadataRepo,
            $dataMappingService,
            $inventoryService,
            $options['pdo'] ?? null,
            $options['instanceContextManager'] ?? null,
            $options['userPdo'] ?? null,
            permissionGuard: $options['permissionGuard'] ?? null,
        );

        return [
            'quote_conversion_web' => new QuoteConversionWebController(
                $quoteConversionService,
                $contextFactory,
                $this->psr17Factory
            ),
        ];
    }

    private function resolvePermissionGuard(
        SecurityAndTemplateConfigurator $sec,
        UniversalCrudServiceInterface $crudService
    ): ?PermissionGuard {
        $resolvedGuard = $sec->permissionGuard ?? null;
        if ($crudService instanceof \App\Core\Engine\Application\Service\UniversalCrudService) {
            try {
                return $crudService->getPermissionGuard();
            } catch (\UnexpectedValueException) {
                return $resolvedGuard;
            }
        }

        return $resolvedGuard;
    }
}
