<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Resolves column definitions, alignments, and privacy filtering for line-item tables.
 */
final readonly class TemplateTableColumnSchema
{
    private const array INTERNAL_COLUMNS = [
        'purchase_cost', 'cost', 'purchase_price', 'unit_cost',
        'margin_percent', 'margin_amount', 'margin', 'markup',
    ];

    private const array DISCOUNT_COLUMNS = [
        'discount', 'discount_percent', 'discount_amount',
    ];

    private const array TAX_COLUMNS = [
        'vat_rate', 'tax_percent', 'amount_vat', 'tax_amount', 'amount_gross', 'gross_amount',
    ];

    /**
     * Resolves effective column list respecting record state and user privacy/security.
     *
     * @param array<int, string> $columns          Requested columns.
     * @param bool               $isInternal       Whether cost and margin are permitted.
     * @param bool               $discountsEnabled Whether discounts are visible.
     * @param bool               $taxesEnabled     Whether taxes are visible.
     * @return array<int, string> Filtered columns.
     */
    public static function resolveEffectiveColumns(
        array $columns,
        bool $isInternal,
        bool $discountsEnabled,
        bool $taxesEnabled
    ): array {
        if ($columns === []) {
            return self::buildDefaultColumns($isInternal, $discountsEnabled, $taxesEnabled);
        }

        return self::filterRequestedColumns($columns, $isInternal, $discountsEnabled, $taxesEnabled);
    }

    /**
     * @return array<int, string>
     */
    private static function buildDefaultColumns(
        bool $isInternal,
        bool $discountsEnabled,
        bool $taxesEnabled
    ): array {
        $effective = ['name', 'quantity', 'price_net'];
        if ($isInternal) {
            $effective[] = 'purchase_cost';
            $effective[] = 'margin_percent';
        }
        if ($discountsEnabled) {
            $effective[] = 'discount';
        }
        $effective[] = 'amount_net';
        if ($taxesEnabled) {
            $effective[] = 'vat_rate';
            $effective[] = 'amount_vat';
            $effective[] = 'amount_gross';
        }

        return $effective;
    }

    /**
     * @param array<int, string> $columns
     * @return array<int, string>
     */
    private static function filterRequestedColumns(
        array $columns,
        bool $isInternal,
        bool $discountsEnabled,
        bool $taxesEnabled
    ): array {
        $effective = [];
        foreach ($columns as $col) {
            if (!$isInternal && in_array($col, self::INTERNAL_COLUMNS, true)) {
                continue;
            }
            if (!$discountsEnabled && in_array($col, self::DISCOUNT_COLUMNS, true)) {
                continue;
            }
            if (!$taxesEnabled && in_array($col, self::TAX_COLUMNS, true)) {
                continue;
            }
            $effective[] = $col;
        }

        return $effective !== [] ? $effective : ['name', 'quantity', 'price_net', 'amount_net'];
    }

    /**
     * Resolves human-readable column label.
     */
    public static function resolveColumnLabel(string $col): string
    {
        return match ($col) {
            'name', 'item_name'                       => 'Item / Name',
            'quantity', 'qty'                         => 'Quantity',
            'price_net', 'unit_price'                 => 'Net Price',
            'purchase_cost', 'cost', 'purchase_price' => 'Purchase Cost',
            'margin_percent', 'margin'                => 'Margin %',
            'margin_amount'                           => 'Margin Amount',
            'discount', 'discount_percent'            => 'Discount',
            'discount_amount'                         => 'Discount Amount',
            'price_after_discount'                    => 'Discounted Price',
            'amount_net', 'net_amount'                => 'Net Amount',
            'vat_rate', 'tax_percent'                 => 'VAT',
            'amount_vat', 'tax_amount'                => 'VAT Amount',
            'amount_gross', 'gross_amount'            => 'Gross Amount',
            default                                   => ucfirst(str_replace('_', ' ', $col)),
        };
    }

    /**
     * Resolves column text alignment.
     */
    public static function resolveColumnAlign(string $col): string
    {
        if (in_array($col, ['quantity', 'qty', 'vat_rate', 'tax_percent', 'margin_percent'], true)) {
            return 'center';
        }
        if (in_array(
            $col,
            [
                'price_net', 'unit_price', 'purchase_cost', 'cost', 'purchase_price',
                'margin_amount', 'discount', 'discount_percent', 'discount_amount',
                'price_after_discount', 'amount_net', 'net_amount', 'amount_vat',
                'tax_amount', 'amount_gross', 'gross_amount',
            ],
            true
        )) {
            return 'right';
        }
        return 'left';
    }
}
