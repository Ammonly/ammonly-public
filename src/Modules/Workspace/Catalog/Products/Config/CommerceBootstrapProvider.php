<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Catalog\Products\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Bootstrap\Provider\SalesWorkflowBootstrapProvider;
use App\Core\Bootstrap\Support\LazyServiceProxyFactory as LazyProxy;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\DataMappingApplicationService;
use App\Core\Engine\Application\Service\LineItemsApplicationService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlDataMappingRepository;
use App\Core\Engine\Presentation\Api\LineItemFieldsApiController;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Instance\Application\Service\RemoteInstanceEngineGatewayInterface;
use App\Modules\Panel\Finance\Currencies\Application\DataSource\CurrenciesDynamicDataProvider;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencySyncService;
use App\Modules\Panel\Finance\Currencies\Application\Service\CurrencyTierScopeResolver;
use App\Modules\Panel\Finance\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Panel\Finance\Currencies\Infrastructure\Repository\SqlCurrencyRepository;
use App\Modules\Panel\Finance\Currencies\Presentation\Api\CurrenciesApiController;
use App\Modules\Panel\Finance\Currencies\Presentation\Web\CurrenciesWebController;
use App\Modules\Panel\System\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\Panel\System\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Panel\Finance\Discounts\Presentation\Api\DiscountRatesApiController;
use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use App\Modules\Workspace\Start\LineItems\Presentation\Api\LineItemsApiController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Web\LineItemsSettingsWebController;
use App\Modules\Workspace\Sales\Quotes\Application\Service\QuoteConversionApplicationService;
use App\Modules\Workspace\Sales\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Panel\Finance\Taxes\Config\TaxAndDiscountBootstrapProvider;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxCalculateApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxGroupsApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxRatesApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxRulesApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Modular Bootstrap provider encapsulating instantiations of all Commerce subsystems.
 *
 * @package App\Modules\Workspace\Start\Users\Products\Config
 */
final readonly class CommerceBootstrapProvider
{
    private TaxAndDiscountBootstrapProvider $taxAndDiscountProvider;
    private LineItemsBootstrapProvider $inventoryProvider;

    public function __construct(
        private Psr17Factory $psr17Factory
    ) {
        $this->taxAndDiscountProvider = new TaxAndDiscountBootstrapProvider($this->psr17Factory);
        $this->inventoryProvider = new LineItemsBootstrapProvider($this->psr17Factory);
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
     *     inventory_service: LineItemsApplicationService,
     *     inventory_web: LineItemsSettingsWebController,
     *     inventory_htmx: LineItemsSettingsHtmxController,
     *     inventory_items_htmx: LineItemsHtmxController,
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
        $resolvedGuard = $this->resolvePermissionGuard($sec, $crudService);

        /** @var \ArrayObject<string, array<string, mixed>> $memo */
        $memo = new \ArrayObject();
        $rTax = fn(): array => $memo['tax'] ??= $this->initializeTaxControllers(
            $pdo, $prefix, $sec, $instanceContextManager, $userPdo
        );
        $rDisc = fn(): array => $memo['disc'] ??= $this->initializeDiscountControllers(
            $pdo, $prefix, $sec, $instanceContextManager, $userPdo
        );
        $rCurr = fn(): array => $memo['curr'] ??= $this->initializeCurrenciesControllers(
            $pdo, $prefix, $sec, $instanceContextManager, $userPdo
        );
        $rInv = fn(): array => $memo['inv'] ??= $this->inventoryProvider->initializeInventoryControllers(
            $pdo, $prefix, $sec, $metadataRepo,
            [
                'instanceContextManager' => $instanceContextManager, 'userPdo' => $userPdo,
                'currencyRepo' => $rCurr()['currency_repo'] ?? null, 'remoteGateway' => $remoteGateway,
                'crudService' => $crudService, 'contextFactory' => $contextFactory,
            ]
        );
        $rMap = fn(): array => $memo['map'] ??= $this->initializeDataMappingControllers(
            $pdo, $prefix, $sec, $metadataRepo, $instanceContextManager, $userPdo
        );

        $invSvcProxy = LazyProxy::proxy(
            LineItemsApplicationService::class,
            static fn(): LineItemsApplicationService => $rInv()['inventory_service']
        );
        $mapSvcProxy = LazyProxy::proxy(
            DataMappingApplicationService::class,
            static fn(): DataMappingApplicationService => $rMap()['mapping_service']
        );
        $rQuotes = fn(): array => $memo['quotes'] ??= $this->initializeQuotesControllers(
            $crudService, $metadataRepo, $mapSvcProxy, $invSvcProxy, $contextFactory,
            [
                'pdo' => $pdo, 'instanceContextManager' => $instanceContextManager,
                'userPdo' => $userPdo, 'permissionGuard' => $resolvedGuard,
            ]
        );
        $sales = (new SalesWorkflowBootstrapProvider($this->psr17Factory))->initialize(
            $pdo, $sec, $metadataRepo, $crudService, $invSvcProxy, $contextFactory,
            ['mapping_service' => $mapSvcProxy, 'permission_guard' => $resolvedGuard]
        );
        $currApiProxy = LazyProxy::proxy(
            CurrenciesApiController::class, static fn(): CurrenciesApiController => $rCurr()['currencies_api']
        );

        return [
            'apis' => array_merge([
                'tax_rates' => LazyProxy::proxy(
                    TaxRatesApiController::class, static fn(): object => $rTax()['apis']['tax_rates']
                ),
                'tax_groups' => LazyProxy::proxy(
                    TaxGroupsApiController::class, static fn(): object => $rTax()['apis']['tax_groups']
                ),
                'tax_rules' => LazyProxy::proxy(
                    TaxRulesApiController::class, static fn(): object => $rTax()['apis']['tax_rules']
                ),
                'tax_calculate' => LazyProxy::proxy(
                    TaxCalculateApiController::class, static fn(): object => $rTax()['apis']['tax_calculate']
                ),
                'discounts' => LazyProxy::proxy(
                    DiscountRatesApiController::class, static fn(): object => $rDisc()['apis']['discounts']
                ),
                'currencies' => $currApiProxy,
                'inventory_fields' => LazyProxy::proxy(
                    LineItemFieldsApiController::class, static fn(): object => $rInv()['apis']['inventory_fields']
                ),
                'inventory_items' => LazyProxy::proxy(
                    LineItemsApiController::class, static fn(): object => $rInv()['apis']['inventory_items']
                ),
            ], $sales['apis']),
            'tax_web' => LazyProxy::proxy(TaxSettingsWebController::class, static fn() => $rTax()['tax_web']),
            'tax_htmx' => LazyProxy::proxy(TaxHtmxController::class, static fn() => $rTax()['tax_htmx']),
            'discount_web' => LazyProxy::proxy(
                DiscountSettingsWebController::class, static fn() => $rDisc()['discount_web']
            ),
            'discount_htmx' => LazyProxy::proxy(
                DiscountHtmxController::class, static fn() => $rDisc()['discount_htmx']
            ),
            'currencies_web' => LazyProxy::proxy(
                CurrenciesWebController::class, static fn() => $rCurr()['currencies_web']
            ),
            'currencies_api' => $currApiProxy,
            'currencies_data_provider' => LazyProxy::proxy(
                CurrenciesDynamicDataProvider::class, static fn() => $rCurr()['currencies_data_provider']
            ),
            'inventory_service' => $invSvcProxy,
            'inventory_web' => LazyProxy::proxy(
                LineItemsSettingsWebController::class, static fn() => $rInv()['inventory_web']
            ),
            'inventory_htmx' => LazyProxy::proxy(
                LineItemsSettingsHtmxController::class, static fn() => $rInv()['inventory_htmx']
            ),
            'inventory_items_htmx' => LazyProxy::proxy(
                LineItemsHtmxController::class, static fn() => $rInv()['inventory_items_htmx']
            ),
            'mapping_service' => $mapSvcProxy,
            'mapping_web' => LazyProxy::proxy(DataMappingWebController::class, static fn() => $rMap()['mapping_web']),
            'mapping_htmx' => LazyProxy::proxy(
                DataMappingHtmxController::class, static fn() => $rMap()['mapping_htmx']
            ),
            'quote_conversion_web' => LazyProxy::proxy(
                QuoteConversionWebController::class, static fn() => $rQuotes()['quote_conversion_web']
            ),
            'sales_workflow' => $sales,
        ];
    }

    /** @return array{apis: array<string, object>, tax_web: TaxSettingsWebController, tax_htmx: TaxHtmxController} */
    public function initializeTaxControllers(
        ?PDO $pdo, string $prefix, SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null, ?PDO $userPdo = null
    ): array {
        return $this->taxAndDiscountProvider->initializeTaxControllers(
            $pdo, $prefix, $sec, $instanceContextManager, $userPdo
        );
    }

    /**
     * @return array{apis: array<string, object>, discount_web: DiscountSettingsWebController,
     *     discount_htmx: DiscountHtmxController}
     */
    public function initializeDiscountControllers(
        ?PDO $pdo, string $prefix, SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null, ?PDO $userPdo = null
    ): array {
        return $this->taxAndDiscountProvider->initializeDiscountControllers(
            $pdo, $prefix, $sec, $instanceContextManager, $userPdo
        );
    }

    /**
     * @param array<string, mixed> $options
     * @return array{apis: array<string, object>, inventory_service: LineItemsApplicationService,
     *     inventory_web: LineItemsSettingsWebController, inventory_htmx: LineItemsSettingsHtmxController,
     *     inventory_items_htmx: LineItemsHtmxController}
     */
    public function initializeInventoryControllers(
        ?PDO $pdo, string $prefix, SecurityAndTemplateConfigurator $sec,
        MetadataRepositoryInterface $metadataRepo, array $options = []
    ): array {
        return $this->inventoryProvider->initializeInventoryControllers($pdo, $prefix, $sec, $metadataRepo, $options);
    }

    /**
     * @return array{currency_repo: CurrencyRepositoryInterface, currency_sync: CurrencySyncService,
     *     currencies_web: CurrenciesWebController, currencies_api: CurrenciesApiController,
     *     currencies_data_provider: CurrenciesDynamicDataProvider, apis: array<string, object>}
     */
    public function initializeCurrenciesControllers(
        ?PDO $pdo, string $prefix, SecurityAndTemplateConfigurator $sec,
        ?InstanceContextManagerInterface $instanceContextManager = null, ?PDO $userPdo = null
    ): array {
        $currencyRepo = new SqlCurrencyRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $syncService = new CurrencySyncService(new TierExchangeRatesProviderResolver($pdo, $prefix), $currencyRepo);
        $scopeResolver = new CurrencyTierScopeResolver($currencyRepo, $syncService, $pdo, $prefix);
        $permissionGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $session = isset($sec->session) ? $sec->session : null;
        $currenciesWeb = new CurrenciesWebController(
            $scopeResolver, $sec->twig, $this->psr17Factory, $instanceContextManager,
            $sec->activeProfile->name, $permissionGuard, $session
        );
        $currenciesApi = new CurrenciesApiController(
            $currencyRepo, $syncService, $this->psr17Factory, null, $permissionGuard, $scopeResolver
        );

        return [
            'currency_repo' => $currencyRepo,
            'currency_sync' => $syncService,
            'currencies_web' => $currenciesWeb,
            'currencies_api' => $currenciesApi,
            'currencies_data_provider' => new CurrenciesDynamicDataProvider($currencyRepo),
            'apis' => ['currencies' => $currenciesApi],
        ];
    }

    /**
     * @return array{mapping_service: DataMappingApplicationService, mapping_web: DataMappingWebController,
     *     mapping_htmx: DataMappingHtmxController}
     */
    public function initializeDataMappingControllers(
        ?PDO $pdo, string $prefix, SecurityAndTemplateConfigurator $sec,
        MetadataRepositoryInterface $metadataRepo, ?InstanceContextManagerInterface $instanceContextManager = null,
        ?PDO $userPdo = null
    ): array {
        $dataMappingRepo = new SqlDataMappingRepository($pdo, $prefix, $instanceContextManager, $userPdo);
        $dataMappingService = new DataMappingApplicationService($dataMappingRepo, $metadataRepo);
        $permissionGuard = isset($sec->permissionGuard) ? $sec->permissionGuard : null;
        $session = isset($sec->session) ? $sec->session : null;

        return [
            'mapping_service' => $dataMappingService,
            'mapping_web' => new DataMappingWebController(
                $dataMappingService, $sec->twig, $this->psr17Factory, $instanceContextManager,
                $sec->activeProfile->name, $permissionGuard, $session
            ),
            'mapping_htmx' => new DataMappingHtmxController(
                $dataMappingService, $sec->twig, $this->psr17Factory, $permissionGuard, $session
            ),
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
        LineItemsApplicationService $inventoryService,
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
