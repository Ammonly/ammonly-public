<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LineItemsCalculationService;
use App\Core\Engine\Application\Service\LineItemsSchemaEngine;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlLineItemRecordRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Hydrates a lightweight, CBAC- and BOLA-enforced read-only product line-items summary
 * for the middle column of Record 360° workspaces on commercial document modules (`has_line_items = 1`).
 */
final readonly class Record360LineItemsSummaryHydrator
{
    private const array ITEM_TYPE_MODULES = [
        'product' => ['module' => 'products', 'name_col' => 'product_name', 'route' => '/products'],
        'service' => ['module' => 'services', 'name_col' => 'service_name', 'route' => '/services'],
        'digital' => ['module' => 'digitals', 'name_col' => 'digital_name', 'route' => '/digitals'],
    ];

    private Relation360CatalogLoader $catalog;
    private Relation360RecordQueryHelper $queryHelper;
    private LineItemsCalculationService $calculator;

    public function __construct(
        ?Relation360CatalogLoader $catalog = null,
        ?Relation360RecordQueryHelper $queryHelper = null,
        ?LineItemsCalculationService $calculator = null,
    ) {
        $this->catalog = $catalog ?? new Relation360CatalogLoader();
        $this->queryHelper = $queryHelper ?? new Relation360RecordQueryHelper(null, $this->catalog);
        $this->calculator = $calculator ?? new LineItemsCalculationService();
    }

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null Null when the module does not support inventory or access is denied.
     */
    public function hydrate(
        ?PDO $pdo,
        string $prefix,
        string $moduleName,
        int $recordId,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
    ): ?array {
        $mod = strtolower(trim($moduleName));
        $safePrefix = TierRegistry::isValidPrefix(trim($prefix)) ? trim($prefix) : AppTier::workspace()->prefix();
        $lineTable = ($pdo !== null && $mod !== '' && $recordId > 0 && $context->isAuthenticated())
            ? $this->resolveAuthorizedLineItemsTable($pdo, $safePrefix, $mod, $record, $context, $guard)
            : null;
        if ($pdo === null || $lineTable === null) {
            return null;
        }

        try {
            $rawRows = (new SqlLineItemRecordRepository($pdo))->findItems($lineTable, $recordId);
        } catch (PDOException | InvalidArgumentException $e) {
            error_log('[Record360LineItemsSummaryHydrator] ' . $e->getMessage());

            return null;
        }

        $docSpec = ['mod' => $mod, 'id' => $recordId, 'record' => $record];

        return $this->buildSummaryPayload($pdo, $safePrefix, $docSpec, $rawRows, $context, $guard);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function resolveAuthorizedLineItemsTable(
        PDO $pdo,
        string $prefix,
        string $mod,
        array $record,
        PermissionContext $context,
        PermissionGuard $guard,
    ): ?string {
        $modRow = $guard->canView($context, 'module', $mod)
            ? $this->catalog->findActiveModuleRow($pdo, $prefix, $mod)
            : null;
        $supportsLineItems = ($modRow !== null && (int) ($modRow['has_line_items'] ?? 0) === 1)
            || ($guard->canView($context, 'module', $mod)
                && ModuleMetadata::matchesBootstrapCapability($mod, 'line_items'));
        $subject = $record + ['module_name' => $mod, 'module' => $mod];
        $recordAllowed = $supportsLineItems
            && $this->queryHelper->passesHelpdeskCompanyRow($prefix, $mod, $record, $context, $guard)
            && $guard->canRecord($context, $subject, 'read');
        if (!$recordAllowed) {
            return null;
        }
        $baseTable = $this->catalog->resolvePhysicalTable($pdo, $prefix, $mod, $modRow)
            ?? ($prefix . 'mod_' . $mod . '_records');
        try {
            $lineTable = LineItemsSchemaEngine::deriveLineItemsTableName($baseTable);
        } catch (InvalidArgumentException) {
            return null;
        }

        return SqlTableSchemaHelper::tableExists($pdo, $lineTable) ? $lineTable : null;
    }

    /**
     * @param array{mod: string, id: int, record: array<string, mixed>} $docSpec
     * @param list<array<string, mixed>>                                $rawRows
     * @return array<string, mixed>
     */
    private function buildSummaryPayload(
        PDO $pdo,
        string $prefix,
        array $docSpec,
        array $rawRows,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $record = $docSpec['record'];
        $currency = $this->resolveDocumentCurrency($pdo, $prefix, $record, $rawRows);
        $activeRows = array_values(array_filter(
            $rawRows,
            static fn(array $r): bool => (int) ($r['is_before_correction'] ?? 0) !== 1
        ));
        $catalogMeta = $this->resolveCatalogNamesAndLinks($pdo, $prefix, $activeRows, $context, $guard);
        $calculated = $activeRows !== []
            ? $this->calculator->calculateItemsSummary($activeRows, $currency, 1.0, true, true, false)
            : ['items' => [], 'summary' => []];

        $items = [];
        $hasDiscounts = false;
        foreach ($calculated['items'] ?? [] as $idx => $item) {
            [$projected, $lineHasDiscount] = $this->projectCalculatedItem((int) $idx, $item, $catalogMeta);
            $items[] = $projected;
            $hasDiscounts = $hasDiscounts || $lineHasDiscount;
        }

        $sum = is_array($calculated['summary'] ?? null) ? $calculated['summary'] : [];
        $netTotal = (float) ($sum['total_after_discount'] ?? $sum['total_net'] ?? $record['subtotal'] ?? 0.0);
        $taxTotal = (float) ($sum['total_tax'] ?? $record['tax_total'] ?? 0.0);
        $discTotal = (float) ($sum['total_discount'] ?? $record['discount_total'] ?? 0.0);
        $grossTotal = (float) ($sum['total_gross'] ?? $record['grand_total'] ?? 0.0);

        return [
            'items'              => $items,
            'items_count'        => count($items),
            'currency'           => $currency,
            'has_discounts'      => $hasDiscounts || abs($discTotal) > 0.0001,
            'subtotal_net'       => $netTotal,
            'discount_total'     => $discTotal,
            'tax_total'          => $taxTotal,
            'grand_total'        => $grossTotal,
            'conversion_actions' => $this->resolveConversionActions($docSpec['mod'], $docSpec['id'], $context, $guard),
        ];
    }

    /**
     * @param array<string, mixed>                           $item
     * @param array<string, array{name: string, url: string}> $catalogMeta
     * @return array{0: array<string, mixed>, 1: bool}
     */
    private function projectCalculatedItem(int $idx, array $item, array $catalogMeta): array
    {
        $type = strtolower(trim((string) ($item['item_type'] ?? 'product')));
        $itemId = (int) ($item['item_id'] ?? 0);
        $catEntry = $itemId > 0 ? ($catalogMeta["{$type}:{$itemId}"] ?? null) : null;
        $name = trim((string) ($item['item_name'] ?? ''));
        if ($name === '' && $catEntry !== null) {
            $name = $catEntry['name'];
        }
        $fallbackNo = $itemId > 0 ? $itemId : ($idx + 1);
        $discAmt = (float) ($item['discount_amount'] ?? 0.0);
        $discPct = (float) ($item['discount_percent'] ?? 0.0);
        $hasDiscount = abs($discAmt) > 0.0001 || abs($discPct) > 0.0001;

        return [[
            'line_no'          => $idx + 1,
            'item_name'        => $name !== '' ? $name : ('#' . $fallbackNo),
            'item_url'         => $catEntry['url'] ?? '',
            'sku'              => trim((string) ($item['sku'] ?? '')),
            'comment'          => trim((string) ($item['comment'] ?? '')),
            'group_name'       => trim((string) ($item['group_name'] ?? '')),
            'quantity'         => (float) ($item['quantity'] ?? 1.0),
            'unit'             => trim((string) ($item['unit'] ?? '')),
            'unit_price'       => (float) ($item['unit_price'] ?? 0.0),
            'discount_percent' => $discPct,
            'discount_amount'  => $discAmt,
            'net_amount'       => (float) ($item['price_after_discount'] ?? $item['net_amount'] ?? 0.0),
            'tax_percent'      => (float) ($item['tax_percent'] ?? 0.0),
            'tax_code'         => trim((string) ($item['tax_code'] ?? '')),
            'tax_amount'       => (float) ($item['tax_amount'] ?? 0.0),
            'gross_amount'     => (float) ($item['gross_amount'] ?? 0.0),
        ], $hasDiscount];
    }

    /**
     * @return list<array{url: string, label: string, domain: string, icon: string, btn_class: string, confirm: string}>
     */
    private function resolveConversionActions(
        string $mod,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        if ($recordId <= 0 || !in_array($mod, ['quotes', 'carts'], true)) {
            return [];
        }
        if ($mod === 'quotes') {
            return $guard->canAction($context, 'create', 'orders')
                ? [[
                    'url'       => "/quotes/{$recordId}/convert-to-order",
                    'label'     => 'Convert to Order',
                    'domain'    => 'quotes',
                    'icon'      => 'bi bi-cart-check',
                    'btn_class' => 'btn-success',
                    'confirm'   => '',
                ]]
                : [];
        }
        $specs = [
            ['orders', 'order', 'Convert to Order', 'bi bi-bag-check', 'btn-success',
                'Convert this cart into an Order with current prices?'],
            ['quotes', 'quote', 'Convert to Quote', 'bi bi-file-earmark-richtext', 'btn-outline-primary',
                'Convert this cart into a Quote with current prices?'],
            ['opportunities', 'opportunity', 'Convert to Opportunity', 'bi bi-bullseye', 'btn-outline-info',
                'Create a new Sales Opportunity from this cart?'],
        ];
        $actions = [];
        foreach ($specs as [$targetMod, $slug, $label, $icon, $cls, $confirm]) {
            if ($guard->canAction($context, 'create', $targetMod)) {
                $actions[] = [
                    'url'       => "/carts/{$recordId}/convert/{$slug}",
                    'label'     => $label,
                    'domain'    => 'carts',
                    'icon'      => $icon,
                    'btn_class' => $cls,
                    'confirm'   => $confirm,
                ];
            }
        }

        return $actions;
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $rows
     */
    private function resolveDocumentCurrency(PDO $pdo, string $prefix, array $record, array $rows): string
    {
        $recCurr = strtoupper(trim((string) ($record['currency'] ?? '')));
        if ($recCurr !== '') {
            return $recCurr;
        }
        $rowCurr = strtoupper(trim((string) ($rows[0]['currency'] ?? '')));

        return $rowCurr !== ''
            ? $rowCurr
            : strtoupper(trim(RuntimeSettingResolver::getString('default_currency', $pdo, $prefix, '')));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array{name: string, url: string}>
     */
    private function resolveCatalogNamesAndLinks(
        PDO $pdo,
        string $prefix,
        array $rows,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $idsByType = [];
        foreach ($rows as $r) {
            $id = (int) ($r['item_id'] ?? 0);
            $type = strtolower(trim((string) ($r['item_type'] ?? 'product')));
            if ($id > 0 && isset(self::ITEM_TYPE_MODULES[$type])) {
                $idsByType[$type][$id] = $id;
            }
        }
        $resolved = [];
        foreach ($idsByType as $type => $idMap) {
            foreach ($this->loadCatalogItemsForType($pdo, $prefix, $type, $idMap, $context, $guard) as $k => $entry) {
                $resolved[$k] = $entry;
            }
        }

        return $resolved;
    }

    /**
     * @param array<int, int> $idMap
     * @return array<string, array{name: string, url: string}>
     */
    private function loadCatalogItemsForType(
        PDO $pdo,
        string $prefix,
        string $type,
        array $idMap,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $spec = self::ITEM_TYPE_MODULES[$type];
        $catMod = $spec['module'];
        $table = $prefix . 'mod_' . $catMod . '_records';
        $cols = $guard->canView($context, 'module', $catMod)
            ? SqlTableSchemaHelper::getTableColumns($pdo, $table)
            : [];
        if ($cols === []) {
            return [];
        }
        $nameCol = $this->resolveCatalogNameColumn($cols, $spec['name_col']);
        $extra = $nameCol !== '' ? [$nameCol] : [];
        $reader = new RecordSecurityRowReader();
        $canReadName = $nameCol !== '' && $guard->canField($context, $catMod, $nameCol, 'read');
        $entries = [];

        foreach ($idMap as $cid) {
            $cRow = $reader->fetch($pdo, $table, $cid, $extra);
            if ($this->isCatalogRowAuthorized($cRow, $prefix, $catMod, $context, $guard)) {
                $entries["{$type}:{$cid}"] = [
                    'name' => $canReadName ? trim((string) ($cRow[$nameCol] ?? '')) : '',
                    'url'  => SqlIdentifierValidator::isValid($catMod) ? ($spec['route'] . '/' . $cid) : '',
                ];
            }
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $cols
     */
    private function resolveCatalogNameColumn(array $cols, string $preferred): string
    {
        if (isset($cols[$preferred])) {
            return $preferred;
        }

        return isset($cols['name']) ? 'name' : '';
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function isCatalogRowAuthorized(
        ?array $row,
        string $prefix,
        string $catMod,
        PermissionContext $context,
        PermissionGuard $guard,
    ): bool {
        return $row !== null
            && (int) ($row['special_access'] ?? 1) === 1
            && $this->queryHelper->passesHelpdeskCompanyRow($prefix, $catMod, $row, $context, $guard)
            && $guard->canRecord($context, $row + ['module_name' => $catMod], 'read');
    }
}
