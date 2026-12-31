<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Enricher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Template\Application\Service\TemplateRowSecurityFilter;
use App\Core\Template\Domain\Repository\TemplateEnrichmentReadRepositoryInterface;
use App\Core\Template\Infrastructure\Repository\SqlTemplateContextReadRepository;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Enriches template record data with line items, groups, and tax breakdowns.
 *
 * Enforces `SqlIdentifierValidator` on all dynamic table names and applies field-level CBAC
 * (`TemplateRowSecurityFilter::filterRowFields`) to strip purchase costs and profit margins
 * when unauthorized.
 */
final class TemplateLineItemsEnricher implements ResettableCacheInterface
{
    private const array INVENTORY_COLUMNS = [
        'id', 'record_id', 'item_id', 'sku', 'group_name', 'item_type', 'item_name', 'unit',
        'quantity', 'unit_price', 'net_amount', 'discount_percent', 'discount_amount',
        'price_after_discount', 'purchase_cost', 'margin_percent', 'margin_amount',
        'tax_percent', 'tax_amount', 'gross_amount', 'comment', 'sort_order',
    ];

    private const array COST_MARGIN_FIELDS = [
        'purchase_cost', 'margin_percent', 'margin_amount',
    ];

    /** @var array<string, string|null> */
    private static array $resolvedInventoryTables = [];

    private readonly ?TemplateEnrichmentReadRepositoryInterface $repository;

    public static function clearCache(): void
    {
        self::$resolvedInventoryTables = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    public function __construct(PDO|TemplateEnrichmentReadRepositoryInterface|null $repositoryOrPdo = null)
    {
        RuntimeMemoryRegistry::register(self::class);
        $this->repository = match (true) {
            $repositoryOrPdo instanceof TemplateEnrichmentReadRepositoryInterface => $repositoryOrPdo,
            $repositoryOrPdo instanceof PDO => new SqlTemplateContextReadRepository($repositoryOrPdo),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $recordData
     * @return array<string, mixed>
     */
    public function enrich(
        string $baseTable,
        int $recordId,
        array $recordData,
        ?string $moduleName = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        $invTable = $this->resolveInventoryTable($baseTable);
        if ($invTable === null) {
            return $recordData;
        }

        $items = $this->fetchInventoryItems($invTable, $recordId, $moduleName, $context, $guard);
        $recordData['items'] = $items;
        $recordData['items_count'] = count($items);

        return $this->aggregateInventoryTotals($recordData, $items);
    }

    public function resolveInventoryTable(string $baseTable): ?string
    {
        if ($this->repository === null) {
            return null;
        }
        $cacheKey = spl_object_id($this->repository) . ':' . $baseTable;
        if (array_key_exists($cacheKey, self::$resolvedInventoryTables)) {
            return self::$resolvedInventoryTables[$cacheKey];
        }

        return self::$resolvedInventoryTables[$cacheKey] = $this->repository->resolveLineItemsTable($baseTable);
    }

    /**
     * Fetches and normalizes line items with validated table identifiers and CBAC field filtering.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchInventoryItems(
        string $invTable,
        int $recordId,
        ?string $moduleName = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
        bool $allowSystemContext = true,
    ): array {
        SqlIdentifierValidator::assertIdentifier($invTable);
        $isUnauthorized = ($context === null && !$allowSystemContext)
            || ($context !== null && (!$context->isAuthenticated() || $guard === null));
        if ($this->repository === null || $isUnauthorized) {
            return [];
        }

        $rows = $this->repository->fetchLineItemsForRecord($invTable, self::INVENTORY_COLUMNS, $recordId);
        $effectiveModule = $moduleName ?? $this->inferModuleName($invTable);
        $normalized = [];
        foreach ($rows as $row) {
            $item = $this->normalizeItemAliases($row);
            $normalized[] = $this->applyFieldSecurity($item, $effectiveModule, $context, $guard, $allowSystemContext);
        }

        return $normalized;
    }

    /**
     * Enforces field-level CBAC on line items; strips cost/margin fields without `purchase_cost` read.
     * A `null` context is permitted strictly for non-HTTP system/workflow callers (`$allowSystemContext = true`).
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function applyFieldSecurity(
        array $item,
        string $moduleName,
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        bool $allowSystemContext = true,
    ): array {
        if ($context === null) {
            return $allowSystemContext ? $item : [];
        }
        $filtered = TemplateRowSecurityFilter::filterRowFields($item, $moduleName, $context, $guard);
        $canCost = $guard !== null && $guard->canField($context, $moduleName, 'purchase_cost', 'read');
        if (!$canCost) {
            foreach (self::COST_MARGIN_FIELDS as $col) {
                unset($filtered[$col]);
            }
        }

        return $filtered;
    }

    private function inferModuleName(string $invTable): string
    {
        $parsed = TierRegistry::parseTableName($invTable);
        $bare = $parsed !== null ? $parsed['bare'] : $invTable;
        $clean = (string) preg_replace('/^mod_/', '', $bare);
        $clean = (string) preg_replace('/_line_items$/', '', $clean);

        return $clean !== '' ? $clean : 'invoices';
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function normalizeItemAliases(array $item): array
    {
        $name = (string) ($item['item_name'] ?? '');
        $comment = (string) ($item['comment'] ?? '');
        $qty = (float) ($item['quantity'] ?? 1.0);
        $unit = (string) ($item['unit'] ?? 'pcs');
        $unitPrice = (float) ($item['unit_price'] ?? 0.0);
        $net = (float) ($item['net_amount'] ?? 0.0);
        $taxPercent = (float) ($item['tax_percent'] ?? 0.0);
        $tax = (float) ($item['tax_amount'] ?? 0.0);
        $gross = (float) ($item['gross_amount'] ?? 0.0);

        $item['name'] = $name;
        $item['description'] = $comment !== '' ? $comment : $name;
        $item['price'] = $unitPrice;
        $item['price_net'] = $unitPrice;
        $item['unit_price'] = $unitPrice;
        $item['amount_net'] = $net;
        $item['total_net'] = $net;
        $item['vat_rate'] = $taxPercent . '%';
        $item['amount_vat'] = $tax;
        $item['total_vat'] = $tax;
        $item['amount_gross'] = $gross;
        $item['total_gross'] = $gross;
        $item['quantity'] = $qty;
        $item['unit'] = $unit;

        return $item;
    }

    /**
     * @param array<string, mixed>             $recordData
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function aggregateInventoryTotals(array $recordData, array $items): array
    {
        $subtotal = 0.0;
        $taxTotal = 0.0;
        $grandTotal = 0.0;
        $groups = [];
        $taxBreakdown = [];

        foreach ($items as $item) {
            $net = (float) ($item['net_amount'] ?? 0.0);
            $tax = (float) ($item['tax_amount'] ?? 0.0);
            $gross = (float) ($item['gross_amount'] ?? 0.0);
            $taxRate = (string) ($item['tax_percent'] ?? '0.00');

            $subtotal += $net;
            $taxTotal += $tax;
            $grandTotal += $gross;

            $groupName = trim((string) ($item['group_name'] ?? ''));
            $groups[$groupName] ??= [
                'group_name'  => $groupName,
                'items'       => [],
                'subtotal'    => 0.0,
                'grand_total' => 0.0,
            ];
            $groups[$groupName]['items'][] = $item;
            $groups[$groupName]['subtotal'] += $net;
            $groups[$groupName]['grand_total'] += $gross;

            $taxBreakdown[$taxRate] ??= [
                'tax_percent'  => (float) $taxRate,
                'tax_rate_lbl' => $taxRate . '%',
                'net_amount'   => 0.0,
                'tax_amount'   => 0.0,
                'gross_amount' => 0.0,
            ];
            $taxBreakdown[$taxRate]['net_amount'] += $net;
            $taxBreakdown[$taxRate]['tax_amount'] += $tax;
            $taxBreakdown[$taxRate]['gross_amount'] += $gross;
        }

        return $this->applySummaryFlags($recordData, $items, $subtotal, $taxTotal, $grandTotal, $groups, $taxBreakdown);
    }

    /**
     * @param array<string, mixed> $recordData @param array<int, array<string, mixed>> $items
     * @param array<string, mixed> $groups @param array<string, mixed> $taxBreakdown
     * @return array<string, mixed>
     */
    private function applySummaryFlags(
        array $recordData, array $items, float $subtotal, float $taxTotal,
        float $grandTotal, array $groups, array $taxBreakdown
    ): array {
        $discountsEnabled = ($recordData['discount_mode'] ?? '') !== 'disabled';
        $taxesEnabled = ($recordData['tax_mode'] ?? '') !== 'disabled';
        $recordData['enable_discounts'] = $discountsEnabled;
        $recordData['enable_taxes'] = $taxesEnabled;

        if (!$taxesEnabled) {
            $taxTotal = 0.0;
            $grandTotal = $subtotal;
            $taxBreakdown = [];
        }

        $recordData['items_grouped'] = array_values($groups);
        $recordData['tax_breakdown'] = array_values($taxBreakdown);
        $recordData['subtotal_calculated'] = $subtotal;
        $recordData['tax_total_calculated'] = $taxTotal;
        $recordData['grand_total_calculated'] = $grandTotal;
        $recordData = $this->resolveSummaryAmounts($recordData, $taxesEnabled, $subtotal, $taxTotal, $grandTotal);
        $recordData['items'] = $this->normalizeItemTaxAndDiscountFlags($items, $taxesEnabled, $discountsEnabled);

        return $recordData;
    }

    /** @param array<string, mixed> $recordData @return array<string, mixed> */
    private function resolveSummaryAmounts(
        array $recordData, bool $taxesEnabled, float $subtotal, float $taxTotal, float $grandTotal
    ): array {
        if (empty($recordData['subtotal']) || (float) $recordData['subtotal'] === 0.0) {
            $recordData['subtotal'] = $subtotal;
        }
        if (!$taxesEnabled) {
            $recordData['tax_total'] = 0.0;
            $recordData['grand_total'] = $recordData['subtotal'];
        } else {
            if (empty($recordData['tax_total']) || (float) $recordData['tax_total'] === 0.0) {
                $recordData['tax_total'] = $taxTotal;
            }
            if (empty($recordData['grand_total']) || (float) $recordData['grand_total'] === 0.0) {
                $recordData['grand_total'] = $grandTotal;
            }
        }

        $recordData['amount_net'] = $recordData['subtotal'];
        $recordData['amount_vat'] = $recordData['tax_total'];
        $recordData['amount_gross'] = $recordData['grand_total'];

        return $recordData;
    }

    /** @param array<int, array<string, mixed>> $items @return array<int, array<string, mixed>> */
    private function normalizeItemTaxAndDiscountFlags(
        array $items, bool $taxesEnabled, bool $discountsEnabled
    ): array {
        foreach ($items as &$it) {
            if (!$taxesEnabled) {
                $it['tax_percent'] = 0.0;
                $it['vat_rate'] = '0%';
                $it['tax_amount'] = 0.0;
                $it['amount_vat'] = 0.0;
                $it['gross_amount'] = $it['net_amount'] ?? 0.0;
                $it['amount_gross'] = $it['net_amount'] ?? 0.0;
            }
            if (!$discountsEnabled) {
                $it['discount_percent'] = 0.0;
                $it['discount_amount'] = 0.0;
                $it['price_after_discount'] = $it['unit_price'] ?? ($it['price_net'] ?? 0.0);
            }
        }
        unset($it);

        return $items;
    }
}
