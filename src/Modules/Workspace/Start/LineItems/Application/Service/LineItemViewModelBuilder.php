<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsCalculationService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Modules\Workspace\Start\LineItems\Infrastructure\Repository\SqlLineItemCatalogRepository;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\CalculationBasis;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\CorrectionComparisonCalculator;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlInvoicePersistenceRepository;
use PDO;

/**
 * Builds view model parameters, modes, and collaborators for inventory HTMX views.
 */
final readonly class LineItemViewModelBuilder
{
    private SqlLineItemCatalogRepository $catalogRepository;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepository,
        private LineItemCatalogProvider $catalogProvider,
        private ?PDO $pdo = null,
        ?SqlLineItemCatalogRepository $catalogRepository = null,
    ) {
        $this->catalogRepository = $catalogRepository ?? new SqlLineItemCatalogRepository($this->pdo);
    }

    /**
     * Resolves PDO-backed collaborators from options without exposing PDO in HTMX controllers.
     *
     * @param array<string, mixed> $options
     * @return array{0: LineItemCatalogProvider, 1: LineItemRecordSynchronizer, 2: self}
     */
    public static function createCollaborators(
        MetadataRepositoryInterface $metadataRepository,
        ?PermissionGuard $permissionGuard,
        array $options
    ): array {
        $contextMgr = $options['instanceContextManager'] ?? null;
        $remoteGateway = $options['remoteGateway'] ?? null;
        $pdo = ($options['pdo'] ?? null) instanceof PDO ? $options['pdo'] : null;
        $crudService = ($options['crudService'] ?? null) instanceof UniversalCrudServiceInterface
            ? $options['crudService']
            : null;

        $catalogProvider = ($options['catalogProvider'] ?? null) instanceof LineItemCatalogProvider
            ? $options['catalogProvider']
            : new LineItemCatalogProvider(
                $contextMgr, $remoteGateway, $pdo, null, null, null, $permissionGuard
            );
        $synchronizer = ($options['recordSynchronizer'] ?? null) instanceof LineItemRecordSynchronizer
            ? $options['recordSynchronizer']
            : new LineItemRecordSynchronizer(
                $metadataRepository,
                $remoteGateway,
                $pdo,
                $contextMgr,
                null,
                $permissionGuard,
                $crudService
            );
        $builder = ($options['viewModelBuilder'] ?? null) instanceof self
            ? $options['viewModelBuilder']
            : new self($metadataRepository, $catalogProvider, $pdo);

        return [$catalogProvider, $synchronizer, $builder];
    }

    /**
     * @return array{discounts: bool, taxes: bool, currencies: bool, products: bool, services: bool, digitals: bool}
     */
    public function detectActiveFeatures(): array
    {
        $activeModules = $this->metadataRepository->findAllActiveModules();

        return [
            'discounts'  => isset($activeModules['discounts']),
            'taxes'      => isset($activeModules['taxes']),
            'currencies' => isset($activeModules['currencies']),
            'products'   => isset($activeModules['products']),
            'services'   => isset($activeModules['services']),
            'digitals'   => isset($activeModules['digitals']),
        ];
    }

    /**
     * @return array{discount_mode: string, tax_mode: string, currency_mode: string}
     */
    public function loadRecordModes(string $tableName, int $recordId): array
    {
        return $this->catalogRepository->fetchRecordModes($tableName, $recordId);
    }

    /**
     * @param array<string, mixed>             $body
     * @param array<string, bool>              $features
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<string, mixed>
     */
    public function resolveRequestModes(
        LineItemRowHydrator $rowHydrator,
        LineItemCurrencyResolver $currencyResolver,
        array $body,
        array $features,
        array $rawItems = []
    ): array {
        $enableDiscounts = $rowHydrator->resolveFeatureToggle($body, 'enable_discounts', $features['discounts']);
        $enableTaxes = $rowHydrator->resolveFeatureToggle($body, 'enable_taxes', $features['taxes']);
        $enableCurrencies = $rowHydrator->resolveFeatureToggle($body, 'enable_currencies', $features['currencies']);

        return [
            'discount_mode'     => $enableDiscounts ? (string) ($body['discount_mode'] ?? 'global') : 'disabled',
            'tax_mode'          => $enableTaxes ? (string) ($body['tax_mode'] ?? 'global') : 'disabled',
            'currency_mode'     => $currencyResolver->resolveCurrencyMode($body, $rawItems, $enableCurrencies),
            'enable_discounts'  => $enableDiscounts,
            'enable_taxes'      => $enableTaxes,
            'enable_currencies' => $enableCurrencies,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @param array<string, mixed>             $body
     * @param array<string, float>             $currencyRates
     * @return array<int, array<string, mixed>>
     */
    public function applyCurrencyPricing(
        LineItemsCalculationService $calculationService,
        array $rawItems,
        array $body,
        string $currencyCode,
        float $exchangeRate,
        array $currencyRates
    ): array {
        $recalculatePrices = ((string) ($body['recalculate_currency_prices'] ?? '0')) === '1';
        $prevCurrency = strtoupper(trim((string) ($body['previous_currency'] ?? '')));
        if ($recalculatePrices && $prevCurrency !== '' && $prevCurrency !== $currencyCode) {
            return $calculationService->convertItemPricesForCurrency(
                $rawItems,
                $prevCurrency,
                $currencyCode,
                $currencyRates
            );
        }
        foreach ($rawItems as &$item) {
            $item['currency'] = $currencyCode;
            $item['exchange_rate'] = $exchangeRate;
        }
        unset($item);

        return $rawItems;
    }

    /**
     * @param array<string, mixed>             $modes
     * @param array<int, array<string, mixed>> $currencies
     * @param array<string, bool>              $features
     * @return array<string, mixed>
     */
    public function buildContextEnvelope(
        array $modes,
        array $currencies,
        string $currencyCode,
        float $exchangeRate,
        array $features,
        ?string $baseCurrency = null
    ): array {
        $resolvedBase = $baseCurrency ?? $this->resolveBaseCurrencyFromList($currencies);

        return [
            'modes'    => $modes,
            'currency' => [
                'currencies'       => $currencies,
                'base_currency'    => $resolvedBase,
                'current_currency' => $currencyCode,
                'exchange_rate'    => $exchangeRate,
            ],
            'features' => $features,
        ];
    }

    /**
     * @param array<string, mixed> $calculated
     * @param array<string, mixed> $inventoryContext
     * @param array<string, mixed> $extraOptions
     * @return array<string, mixed>
     */
    public function buildViewParams(
        object $module,
        int $recordId,
        mixed $fields,
        array $calculated,
        array $inventoryContext,
        array $extraOptions = [],
    ): array {
        $actorContext = ($extraOptions['actor_context'] ?? null) instanceof PermissionContext
            ? $extraOptions['actor_context']
            : null;
        $guard = ($extraOptions['permission_guard'] ?? null) instanceof PermissionGuard
            ? $extraOptions['permission_guard']
            : null;
        unset($extraOptions['actor_context'], $extraOptions['permission_guard']);
        $modes = (array) ($inventoryContext['modes'] ?? []);
        $currencyContext = (array) ($inventoryContext['currency'] ?? []);
        $features = (array) ($inventoryContext['features'] ?? []);
        $currencies = is_array($currencyContext['currencies'] ?? null) ? $currencyContext['currencies'] : [];
        $rawBase = trim((string) ($currencyContext['base_currency'] ?? ''));
        $baseCurrency = $rawBase !== '' ? strtoupper($rawBase) : $this->resolveBaseCurrencyFromList($currencies);
        $defaultTax = $this->catalogRepository->fetchDefaultTaxRate();
        $activeTaxes = $this->catalogRepository->fetchActiveTaxRates();
        $itemsList = is_array($calculated['items'] ?? null) ? array_values($calculated['items']) : [];
        $corrSections = $this->resolveCorrectionViewSections($module, $recordId, $itemsList);

        return array_merge([
            'module'                => $module,
            'record_id'             => $recordId,
            'fields'                => $fields,
            'items'                 => $itemsList,
            'correction_sections'   => $corrSections,
            'summary'               => $calculated['summary'] ?? [],
            'discount_mode'         => $modes['discount_mode'] ?? 'global',
            'tax_mode'              => $modes['tax_mode'] ?? 'global',
            'currency_mode'         => $modes['currency_mode'] ?? 'global',
            'currencies'            => $currencies,
            'base_currency'         => $baseCurrency,
            'current_currency'      => $currencyContext['current_currency'] ?? $baseCurrency,
            'exchange_rate'         => $currencyContext['exchange_rate'] ?? 1.0,
            'available_taxes'       => $activeTaxes,
            'default_tax_percent'   => $defaultTax['rate_percent'],
            'has_discounts_module'  => $features['discounts'] ?? false,
            'has_taxes_module'      => $features['taxes'] ?? false,
            'has_currencies_module' => $features['currencies'] ?? false,
            'has_products_module'   => $features['products'] ?? false,
            'has_services_module'   => $features['services'] ?? false,
            'has_digitals_module'   => $features['digitals'] ?? false,
            'enable_discounts'      => $modes['enable_discounts'] ?? false,
            'enable_taxes'          => $modes['enable_taxes'] ?? false,
            'enable_currencies'     => $modes['enable_currencies'] ?? false,
            'read_only'             => false,
            'is_fullscreen'         => false,
            'catalog_items'         => $this->catalogProvider->getCatalogItems(
                $features['products'] ?? false,
                $features['services'] ?? false,
                $features['digitals'] ?? false,
                $actorContext,
                $guard
            ),
        ], $extraOptions);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @param array<string, bool>              $features
     * @return array<int, array<string, mixed>>
     */
    public function hydrateMissingCatalogNames(
        array $items,
        array $features,
        ?PermissionContext $actorContext = null,
        ?PermissionGuard $guard = null,
    ): array {
        if ($items === []) {
            return [];
        }
        $catalog = $this->catalogProvider->getCatalogItems(
            $features['products'] ?? false,
            $features['services'] ?? false,
            $features['digitals'] ?? false,
            $actorContext,
            $guard
        );
        $byId = [];
        foreach ($catalog as $cat) {
            $cid = (int) ($cat['id'] ?? 0);
            if ($cid > 0) {
                $byId[((string) ($cat['type'] ?? 'product')) . ':' . $cid] = (string) ($cat['name'] ?? '');
                $byId[$cid] = (string) ($cat['name'] ?? '');
            }
        }
        foreach ($items as &$row) {
            $iid = (int) ($row['item_id'] ?? 0);
            if (trim((string) ($row['item_name'] ?? '')) === '' && $iid > 0) {
                $itype = (string) ($row['item_type'] ?? 'product');
                $row['item_name'] = $byId["{$itype}:{$iid}"] ?? $byId[$iid] ?? '';
            }
        }
        unset($row);

        return $items;
    }

    /**
     * @param array<int, mixed> $currencies
     */
    private function resolveBaseCurrencyFromList(array $currencies): string
    {
        foreach ($currencies as $c) {
            if (is_array($c) && !empty($c['is_base']) && !empty($c['code'])) {
                return strtoupper((string) $c['code']);
            }
        }
        if (isset($currencies[0]) && is_array($currencies[0]) && !empty($currencies[0]['code'])) {
            return strtoupper((string) $currencies[0]['code']);
        }

        return DefaultCurrencyResolver::resolve($this->pdo);
    }

    /**
     * @param list<array<string, mixed>> $currentItems
     * @return array<string, mixed>|null
     */
    private function resolveCorrectionViewSections(object $module, int $recordId, array $currentItems): ?array
    {
        $modName = isset($module->name) ? (string) $module->name : '';
        if ($this->pdo === null || $recordId <= 0 || $modName !== 'invoices') {
            return null;
        }
        $repo = new SqlInvoicePersistenceRepository($this->pdo);
        $inv = $repo->findInvoiceById($recordId);
        $kind = $inv !== null
            ? (InvoiceKind::tryFrom((string) ($inv['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat)
            : InvoiceKind::Vat;
        $prevId = ($inv !== null && $kind->isCorrection())
            ? $repo->findPrecedingAcceptedStateInvoiceId($recordId, $inv)
            : null;
        $beforeLines = ($prevId !== null && $prevId > 0) ? $repo->findInvoiceLines($prevId) : [];
        if ($inv === null || $beforeLines === []) {
            return null;
        }
        $basis = CalculationBasis::tryFrom((string) ($inv['calculation_basis'] ?? 'net')) ?? CalculationBasis::Net;
        $margin = MarginProcedure::tryFrom((string) ($inv['margin_procedure'] ?? 'none')) ?? MarginProcedure::None;
        $comp = (new CorrectionComparisonCalculator())->compare(
            $beforeLines,
            $currentItems,
            $basis,
            (string) ($inv['currency'] ?? ''),
            (string) ($inv['exchange_rate'] ?? '1.000000'),
            $margin
        );

        return [
            'before_lines' => $comp['before_lines'],
            'change_lines' => $comp['change_lines'],
            'delta_gross'  => $comp['delta_summary']->grandTotalGross,
        ];
    }
}
