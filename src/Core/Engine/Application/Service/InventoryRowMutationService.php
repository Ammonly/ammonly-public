<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;

/**
 * Service handling inventory line item row lifecycle, mutation, ordering, and group structuring.
 */
final class InventoryRowMutationService
{
    private const string DEFAULT_PRODUCT_UNIT = 'pcs';
    private const string DEFAULT_SERVICE_UNIT = 'h';
    private const string DEFAULT_GROUP_PREFIX = 'Group ';

    public function __construct(
        private readonly ?string $defaultCurrency = null,
    ) {
    }

    /**
     * Handles adding new product/service/group rows or deleting existing rows.
     *
     * @param array<string, mixed>             $body
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, array<string, mixed>>
     */
    public function processRowMutations(array $body, array $rawItems): array
    {
        if (isset($body['remove_index'])) {
            $removeIndex = (int) $body['remove_index'];
            unset($rawItems[$removeIndex]);
            return $this->reindexSortOrders(array_values($rawItems));
        }

        if (isset($body['delete_row'])) {
            $deleteIdx = (int) $body['delete_row'];
            unset($rawItems[$deleteIdx]);
            return $this->reindexSortOrders(array_values($rawItems));
        }

        $targetGroup = isset($body['add_to_group']) ? trim((string) $body['add_to_group']) : '';

        if (isset($body['add_product']) || isset($body['add_row'])) {
            $newRow = $this->createDefaultItemRow(0, 'product');
            $rawItems = $this->insertRowWithGroup($rawItems, $newRow, $targetGroup);
        } elseif (isset($body['add_service'])) {
            $newRow = $this->createDefaultItemRow(0, 'service');
            $rawItems = $this->insertRowWithGroup($rawItems, $newRow, $targetGroup);
        } elseif (isset($body['add_digital'])) {
            $newRow = $this->createDefaultItemRow(0, 'digital');
            $rawItems = $this->insertRowWithGroup($rawItems, $newRow, $targetGroup);
        } elseif (isset($body['add_group'])) {
            $rawItems = $this->addNewGroupRow($rawItems);
        }

        return $rawItems;
    }

    /**
     * Creates default line item row structure using canonical English unit defaults and configured currency.
     *
     * @param int         $sortOrder
     * @param string      $type
     * @param string|null $currency
     * @return array<string, mixed>
     */
    public function createDefaultItemRow(
        int $sortOrder = 10,
        string $type = 'product',
        ?string $currency = null
    ): array {
        $defaultUnit = $this->resolveDefaultUnit($type);
        $resolvedCurrency = InventoryExchangeRateResolver::resolveConfiguredBaseCurrency(
            $currency ?? $this->defaultCurrency
        );

        return [
            'id' => null,
            'item_id' => null,
            'sort_order' => $sortOrder,
            'item_type' => $type,
            'item_name' => '',
            'sku' => '',
            'description' => '',
            'unit' => $defaultUnit,
            'quantity_format' => $type === 'service' ? 'decimal_2' : 'integer',
            'quantity' => 1.0,
            'unit_price' => 0.0,
            'purchase_cost' => 0.0,
            'discount_percent' => 0.0,
            'discount_amount' => 0.0,
            'discount_type' => 'percentage',
            'discount_snapshot_json' => null,
            'tax_percent' => 23.0,
            'tax_amount' => 0.0,
            'tax_rate_id' => null,
            'tax_code' => null,
            'net_amount' => 0.0,
            'price_after_discount' => 0.0,
            'margin_amount' => 0.0,
            'margin_percent' => 0.0,
            'gross_amount' => 0.0,
            'currency' => $resolvedCurrency,
            'exchange_rate' => 1.0,
            'currency_rate_date' => null,
            'currency_table_no' => null,
            'discount_mode' => 'individual',
            'tax_mode' => 'individual',
            'comment' => '',
            'group_name' => '',
        ];
    }

    /**
     * Inserts new row directly after the last row of the target group, or appends to table end.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @param array<string, mixed>             $newRow
     * @param string                           $targetGroup
     * @return array<int, array<string, mixed>>
     */
    public function insertRowWithGroup(array $rawItems, array $newRow, string $targetGroup): array
    {
        if ($targetGroup !== '') {
            $newRow['group_name'] = $targetGroup;
            $insertIndex = $this->findLastGroupIndex($rawItems, $targetGroup);
            if ($insertIndex >= 0) {
                array_splice($rawItems, $insertIndex + 1, 0, [$newRow]);
                return $this->reindexSortOrders($rawItems);
            }
        } else {
            $newRow['group_name'] = $this->resolveFallbackGroupName($rawItems);
        }

        $rawItems[] = $newRow;
        return $this->reindexSortOrders($rawItems);
    }

    /**
     * Generates a new auto-incremented group header row and appends it to table end.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, array<string, mixed>>
     */
    public function addNewGroupRow(array $rawItems): array
    {
        $groupNum = 1;
        foreach ($rawItems as $item) {
            $groupName = trim((string) ($item['group_name'] ?? ''));
            if ($groupName !== '' && preg_match('/^Group (\d+)$/i', $groupName, $m) === 1) {
                $groupNum = max($groupNum, ((int) $m[1]) + 1);
            }
        }
        $newRow = $this->createDefaultItemRow(0, 'product');
        $newRow['group_name'] = self::DEFAULT_GROUP_PREFIX . $groupNum;
        $rawItems[] = $newRow;

        return $this->reindexSortOrders($rawItems);
    }

    /**
     * Reindexes sort_order sequentially by 10s.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, array<string, mixed>>
     */
    public function reindexSortOrders(array $rawItems): array
    {
        $reindexed = [];
        $sort = 10;
        foreach ($rawItems as $item) {
            $item['sort_order'] = $sort;
            $reindexed[] = $item;
            $sort += 10;
        }

        return $reindexed;
    }

    /**
     * Converts unit prices, purchase costs, and discount amounts of line items
     * to a new currency using exchange rates.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @param string                           $previousCurrency
     * @param string                           $newCurrency
     * @param array<string, float>             $currencyRates
     * @return array<int, array<string, mixed>>
     */
    public function convertItemPricesForCurrency(
        array $rawItems,
        string $previousCurrency,
        string $newCurrency,
        array $currencyRates
    ): array {
        $prevCode = strtoupper(trim($previousCurrency));
        $newCode = strtoupper(trim($newCurrency));
        if ($prevCode === '' || $prevCode === $newCode) {
            return $rawItems;
        }

        $prevRate = (float) ($currencyRates[$prevCode] ?? 1.0);
        $newRate = (float) ($currencyRates[$newCode] ?? 1.0);
        if ($prevRate <= 0.0 || $newRate <= 0.0) {
            return $rawItems;
        }

        $factor = $prevRate / $newRate;
        foreach ($rawItems as &$item) {
            $oldPrice = (float) ($item['unit_price'] ?? 0.0);
            $item['unit_price'] = round($oldPrice * $factor, 2);

            $oldPurchase = (float) ($item['purchase_cost'] ?? 0.0);
            if ($oldPurchase > 0.0) {
                $item['purchase_cost'] = round($oldPurchase * $factor, 2);
            }

            $oldDiscount = (float) ($item['discount_amount'] ?? 0.0);
            if ($oldDiscount > 0.0) {
                $item['discount_amount'] = round($oldDiscount * $factor, 2);
            }

            $item['currency'] = $newCode;
            $item['exchange_rate'] = $newRate;
        }
        unset($item);

        return $rawItems;
    }

    private function resolveDefaultUnit(string $type): string
    {
        if ($type === 'service') {
            return RuntimeSettingResolver::getString('default_service_unit', null, null, self::DEFAULT_SERVICE_UNIT);
        }

        return RuntimeSettingResolver::getString('default_product_unit', null, null, self::DEFAULT_PRODUCT_UNIT);
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     */
    private function findLastGroupIndex(array $rawItems, string $targetGroup): int
    {
        $insertIndex = -1;
        foreach ($rawItems as $idx => $item) {
            if (trim((string) ($item['group_name'] ?? '')) === $targetGroup) {
                $insertIndex = $idx;
            }
        }

        return $insertIndex;
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     */
    private function resolveFallbackGroupName(array $rawItems): string
    {
        $lastGroup = '';
        foreach ($rawItems as $item) {
            $trimmed = trim((string) ($item['group_name'] ?? ''));
            if ($trimmed !== '') {
                $lastGroup = $trimmed;
            }
        }

        return $lastGroup !== '' ? $lastGroup : self::DEFAULT_GROUP_PREFIX . '1';
    }
}
