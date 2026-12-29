<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Format\Application\Service\UserNumberFormatService;
use App\Modules\Workspace\Start\LineItems\Domain\Service\UnitQuantityFormatPolicy;

/**
 * Service for hydrating and normalizing raw HTTP request inputs for inventory rows.
 */
final readonly class LineItemRowHydrator
{
    private SqlPicklistSemanticsRepository $picklistSemantics;

    public function __construct(?SqlPicklistSemanticsRepository $picklistSemantics = null)
    {
        $this->picklistSemantics = $picklistSemantics ?? SqlPicklistSemanticsRepository::fromActiveConnection();
    }

    /**
     * Normalizes submitted item row numeric strings into strict floats.
     *
     * @param array<int, array<string, mixed>> $rawItems
     * @param list<array<string, mixed>>       $catalogItems
     * @return array<int, array<string, mixed>>
     */
    public function hydrateItemsFromRequest(array $rawItems, array $catalogItems = []): array
    {
        $catalogById = $this->buildCatalogIndex($catalogItems);
        $hydrated = [];

        foreach ($rawItems as $item) {
            $item = $this->hydrateItemNumerics($item);
            $itemId = (!empty($item['item_id']) && (int) $item['item_id'] > 0)
                ? (int) $item['item_id']
                : null;

            $itemType = (string) ($item['item_type'] ?? 'product');
            $compositeKey = "{$itemType}:{$itemId}";
            if ($itemId !== null) {
                $catEntry = $catalogById[$compositeKey] ?? $catalogById[$itemId] ?? null;
                if (is_array($catEntry)) {
                    $item = $this->enrichItemFromCatalog($item, $catEntry);
                }
            }

            $item = $this->resolveQuantityAndFormat($item);
            $item = $this->sanitizeTaxAndDiscounts($item, $itemId);

            $hydrated[] = $item;
        }

        return $hydrated;
    }

    /**
     * Resolves feature toggle state from request body and system module availability.
     *
     * @param array<string, mixed> $body
     */
    public function resolveFeatureToggle(array $body, string $key, bool $hasModule): bool
    {
        if (!$hasModule) {
            return false;
        }

        if (!array_key_exists($key, $body)) {
            return true;
        }

        return $this->evaluateToggleValue($body[$key]);
    }

    /**
     * Ensures all items have an assigned group_name.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function ensureGroupNames(array $items): array
    {
        $hasAnyGroup = false;
        foreach ($items as $it) {
            if (!empty(trim((string) ($it['group_name'] ?? '')))) {
                $hasAnyGroup = true;
                break;
            }
        }

        if (!$hasAnyGroup) {
            foreach ($items as &$it) {
                $it['group_name'] = 'Group 1';
            }
            unset($it);
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $catalogItems
     * @return array<int|string, array<string, mixed>>
     */
    private function buildCatalogIndex(array $catalogItems): array
    {
        $catalogById = [];
        foreach ($catalogItems as $cat) {
            $catId = (int) ($cat['id'] ?? 0);
            $catType = (string) ($cat['type'] ?? 'product');
            if ($catId > 0) {
                $catalogById["{$catType}:{$catId}"] = $cat;
                $catalogById[$catId] = $cat;
            }
        }

        return $catalogById;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function hydrateItemNumerics(array $item): array
    {
        $numericFields = [
            'unit_price',
            'purchase_cost',
            'discount_percent',
            'discount_amount',
            'tax_percent',
            'exchange_rate',
        ];

        foreach ($numericFields as $field) {
            if (isset($item[$field])) {
                $item[$field] = UserNumberFormatService::parseToFloat($item[$field]);
            }
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $catData
     * @return array<string, mixed>
     */
    private function enrichItemFromCatalog(array $item, array $catData): array
    {
        if (trim((string) ($item['item_name'] ?? '')) === '' && !empty($catData['name'])) {
            $item['item_name'] = (string) $catData['name'];
        }
        if (empty($item['item_type']) && !empty($catData['type'])) {
            $item['item_type'] = (string) $catData['type'];
        }
        if (!empty($catData['unit'])) {
            $item['unit'] = (string) $catData['unit'];
        }
        if (!empty($catData['quantity_format'])) {
            $item['quantity_format'] = (string) $catData['quantity_format'];
        }
        foreach (['sku', 'pkwiu', 'cn_code', 'gtu_code'] as $field) {
            if (trim((string) ($item[$field] ?? '')) === '' && !empty($catData[$field])) {
                $item[$field] = (string) $catData[$field];
            }
        }
        if (trim((string) ($item['gtin_ean'] ?? '')) === '' && !empty($catData['barcode'])) {
            $item['gtin_ean'] = (string) $catData['barcode'];
        }
        if (!isset($item['is_mpp_annex15']) && !empty($catData['is_mpp_annex15'])) {
            $item['is_mpp_annex15'] = 1;
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function resolveQuantityAndFormat(array $item): array
    {
        $resolvedUnit = (string) ($item['unit'] ?? 'pcs');
        if (!empty($item['quantity_format'])) {
            $resolvedFormat = (string) $item['quantity_format'];
        } else {
            $dbFormat = $this->picklistSemantics->getMetaString('unit', $resolvedUnit, 'quantity_format', '');
            $overrides = $dbFormat !== '' ? [mb_strtolower(trim($resolvedUnit)) => $dbFormat] : null;
            $resolvedFormat = UnitQuantityFormatPolicy::getDefaultFormatForUnit($resolvedUnit, $overrides);
        }

        $item['unit'] = $resolvedUnit;
        $item['quantity_format'] = $resolvedFormat;

        if (isset($item['quantity'])) {
            $rawQty = UserNumberFormatService::parseToFloat($item['quantity']);
            $item['quantity'] = UnitQuantityFormatPolicy::normalizeQuantity($rawQty, $resolvedFormat);
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function sanitizeTaxAndDiscounts(array $item, ?int $itemId): array
    {
        $item['item_id'] = $itemId;
        if (isset($item['tax_rate_id'])) {
            $item['tax_rate_id'] = (!empty($item['tax_rate_id']) && (int) $item['tax_rate_id'] > 0)
                ? (int) $item['tax_rate_id']
                : null;
        }
        if (isset($item['tax_code'])) {
            $item['tax_code'] = !empty($item['tax_code']) ? (string) $item['tax_code'] : null;
        }
        if (isset($item['discount_type'])) {
            $item['discount_type'] = (string) $item['discount_type'];
        }
        if (isset($item['discount_snapshot_json'])) {
            $item['discount_snapshot_json'] = !empty($item['discount_snapshot_json'])
                ? $item['discount_snapshot_json']
                : null;
        }

        return $item;
    }

    private function evaluateToggleValue(mixed $val): bool
    {
        if (is_array($val)) {
            return in_array('1', $val, true) || in_array(1, $val, true);
        }
        if (is_bool($val)) {
            return $val;
        }

        $str = strtolower(trim((string) $val));

        return !in_array($str, ['0', 'false', 'off', 'no', ''], true);
    }
}
