<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Application\Service\DefaultCurrencyResolver;

/**
 * Renders structured and accessible HTML line-item tables for PDF documents and emails.
 *
 * Enforces Chromium and W3C print pagination compliance (table-header-group and avoid page breaks).
 */
final readonly class TemplateTableRenderer
{
    private const string CELL_STYLE = 'overflow: hidden; word-break: break-word; box-sizing: border-box;">';

    private TemplateTableSummaryRenderer $summaryRenderer;

    /**
     * @param (callable(float|int|string|null, string): string)|null $currencyFormatter Optional formatter.
     * @param TemplateTableSummaryRenderer|null                     $summaryRenderer   Optional footer renderer.
     */
    public function __construct(
        private mixed $currencyFormatter = null,
        ?TemplateTableSummaryRenderer $summaryRenderer = null
    ) {
        $this->summaryRenderer = $summaryRenderer
            ?? new TemplateTableSummaryRenderer(
                new TemplateTableFinancialCalculator(),
                $this->currencyFormatter
            );
    }

    /**
     * Generates styled HTML table for related line items or child entities.
     *
     * @param string               $relationName Relation or dataset name.
     * @param array<int, string>   $columns      Column keys to display.
     * @param array<string, mixed> $options      Display options (title, show_total, record, items).
     * @return string Rendered HTML table markup.
     */
    public function render(string $relationName, array $columns = [], array $options = []): string
    {
        $title = (string)($options['title'] ?? ucfirst(str_replace('_', ' ', $relationName)));
        $showTotal = (bool)($options['show_total'] ?? false);
        $showFin = (bool)($options['show_financial_summary'] ?? false);
        $rawCurrency = trim((string)($options['currency'] ?? ''));
        $currency = $rawCurrency !== '' ? $rawCurrency : DefaultCurrencyResolver::resolveBootstrapDefault('');

        $record = is_array($options['record'] ?? null) ? $options['record'] : null;
        $isInternal = (bool)($options['is_internal'] ?? false)
            || (bool)($options['include_margin'] ?? false)
            || (bool)($options['show_cost_and_margin'] ?? false);

        $rawItems = $options['items'] ?? ($record['items'] ?? []);
        if (!is_array($rawItems)) {
            $rawItems = [];
        }

        $discountsEnabled = $this->resolveDiscountsEnabled($options, $record, $rawItems);
        $taxesEnabled = $this->resolveTaxesEnabled($options, $record);
        $effectiveCols = TemplateTableColumnSchema::resolveEffectiveColumns(
            $columns,
            $isInternal,
            $discountsEnabled,
            $taxesEnabled
        );

        $html = '<div class="template-table-wrapper" style="margin: 15px 0; width: 100%; max-width: 100%;">';
        if ($title !== '') {
            $html .= '<h4 style="margin: 0 0 8px 0; font-size: 11pt; color: #1e293b;">'
                . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h4>';
        }

        $html .= '<table class="template-data-table" style="width: 100%; max-width: 100%; table-layout: fixed; '
            . 'border-collapse: collapse; font-size: 8pt; box-sizing: border-box; '
            . 'border: 1px solid #cbd5e1; margin-bottom: 5px;">'
            . '<thead style="display: table-header-group;"><tr style="background-color: #0f172a; '
            . 'border-bottom: 2px solid #0284c7; page-break-inside: avoid;">';

        foreach ($effectiveCols as $col) {
            $colLabel = TemplateTableColumnSchema::resolveColumnLabel($col);
            $align = TemplateTableColumnSchema::resolveColumnAlign($col);
            $html .= '<th style="padding: 7px 8px; text-align: ' . $align . '; color: #ffffff; font-weight: 700; '
                . 'font-size: 7.5pt; text-transform: uppercase; letter-spacing: 0.5px; '
                . self::CELL_STYLE
                . htmlspecialchars($colLabel, ENT_QUOTES, 'UTF-8') . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        if ($rawItems !== []) {
            $html .= $this->renderTableRows($rawItems, $effectiveCols, $currency);
        } else {
            $html .= '<tr style="page-break-inside: avoid;"><td colspan="' . max(1, count($effectiveCols))
                . '" style="padding: 10px; text-align: center; color: #64748b; font-style: italic; '
                . self::CELL_STYLE
                . 'No related items to display'
                . '</td></tr>';
        }
        $html .= '</tbody>';

        if ($showFin) {
            $html .= $this->summaryRenderer->renderFinancialSummaryFooter(
                $effectiveCols,
                $currency,
                $taxesEnabled,
                $record,
                $rawItems
            );
        } elseif ($showTotal) {
            $html .= $this->summaryRenderer->renderTotalFooter(
                $effectiveCols,
                $currency,
                $record,
                $rawItems
            );
        }
        $html .= '</table></div>';

        return $html;
    }

    /**
     * Resolves whether discounts are enabled based on options, record state, and items.
     *
     * @param array<string, mixed>      $options Options array.
     * @param array<string, mixed>|null $record  Optional record dictionary.
     * @param array<int, mixed>         $items   Line items.
     */
    private function resolveDiscountsEnabled(array $options, ?array $record, array $items): bool
    {
        if (isset($options['enable_discounts'])) {
            return (bool)$options['enable_discounts'];
        }
        if (isset($options['discount_mode'])) {
            return $options['discount_mode'] !== 'disabled';
        }

        return $this->evaluateRecordAndItemDiscounts($options, $record, $items);
    }

    /**
     * @param array<string, mixed>      $options
     * @param array<string, mixed>|null $record
     * @param array<int, mixed>         $items
     */
    private function evaluateRecordAndItemDiscounts(array $options, ?array $record, array $items): bool
    {
        if ($this->isDiscountExplicitlyDisabled($record)) {
            return false;
        }

        if (empty($options['force_discounts']) && ($record['discount_mode'] ?? '') !== 'enabled') {
            return $this->hasAnyItemDiscount($items);
        }

        return true;
    }

    /**
     * @param array<string, mixed>|null $record
     */
    private function isDiscountExplicitlyDisabled(?array $record): bool
    {
        if ($record === null) {
            return false;
        }

        return ($record['discount_mode'] ?? '') === 'disabled'
            || (isset($record['enable_discounts']) && !$record['enable_discounts']);
    }

    /**
     * @param array<int, mixed> $items
     */
    private function hasAnyItemDiscount(array $items): bool
    {
        foreach ($items as $item) {
            if (is_array($item)) {
                $pct = (float)($item['discount_percent'] ?? 0);
                $amt = (float)($item['discount_amount'] ?? 0);
                if ($pct > 0.0 || $amt > 0.0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolves whether taxes are enabled based on options and record state.
     *
     * @param array<string, mixed>      $options Options array.
     * @param array<string, mixed>|null $record  Optional record dictionary.
     */
    private function resolveTaxesEnabled(array $options, ?array $record): bool
    {
        if (isset($options['enable_taxes'])) {
            return (bool)$options['enable_taxes'];
        }
        if (isset($options['tax_mode'])) {
            return $options['tax_mode'] !== 'disabled';
        }

        return $this->isTaxAllowedByRecord($record);
    }

    /**
     * @param array<string, mixed>|null $record
     */
    private function isTaxAllowedByRecord(?array $record): bool
    {
        if ($record === null) {
            return true;
        }
        if (($record['tax_mode'] ?? '') === 'disabled') {
            return false;
        }

        return !(isset($record['enable_taxes']) && !$record['enable_taxes']);
    }

    /**
     * Renders table rows for related line items.
     *
     * @param array<int, array<string, mixed>> $items
     * @param array<int, string>               $columns
     */
    private function renderTableRows(array $items, array $columns, string $currency): string
    {
        $html = '';
        $currentGroup = null;

        foreach ($items as $idx => $item) {
            $groupName = trim((string)($item['group_name'] ?? ''));
            if ($groupName !== '' && $groupName !== $currentGroup) {
                $currentGroup = $groupName;
                $html .= '<tr style="background:#f0f9ff;font-weight:bold;color:#0369a1;'
                    . 'border-top:1.5px solid #bae6fd;border-bottom:1px solid #bae6fd;page-break-inside:avoid;">'
                    . '<td colspan="' . count($columns) . '" style="padding:6px 8px;font-size:8.5pt;'
                    . self::CELL_STYLE
                    . htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8') . '</td></tr>';
            }

            $bg = $idx % 2 === 0 ? '#ffffff' : '#f8fafc';
            $html .= '<tr style="background:' . $bg . ';border-bottom:1px solid #e2e8f0;page-break-inside:avoid;">';

            foreach ($columns as $col) {
                $align = TemplateTableColumnSchema::resolveColumnAlign($col);
                $formattedVal = $this->formatItemCellValue($item, $col, $currency);
                $html .= '<td style="padding:6px 8px;text-align:' . $align . ';font-size:8pt;color:#1e293b;'
                    . self::CELL_STYLE
                    . $formattedVal . '</td>';
            }

            $html .= '</tr>';
        }

        return $html;
    }

    /**
     * Formats individual cell value for line item.
     *
     * @param array<string, mixed> $item Item row.
     * @param string               $col  Column key.
     * @param string               $currency Currency code.
     */
    private function formatItemCellValue(array $item, string $col, string $currency): string
    {
        return match ($col) {
            'name', 'item_name' => $this->formatItemNameCell($item),
            'quantity', 'qty' => number_format((float)($item['quantity'] ?? 1), 2, ',', ' ')
                . (!empty($item['unit']) ? ' ' . htmlspecialchars((string)$item['unit'], ENT_QUOTES, 'UTF-8') : ''),
            'price_net', 'unit_price' => $this->formatCurrency(
                (float)($item['unit_price'] ?? ($item['price_net'] ?? 0)),
                $currency
            ),
            'purchase_cost', 'cost', 'purchase_price' => $this->formatCurrency(
                (float)($item['purchase_cost'] ?? ($item['cost'] ?? 0)),
                $currency
            ),
            'margin_percent', 'margin' => number_format(
                (float)($item['margin_percent'] ?? 0),
                2,
                ',',
                ' '
            ) . '%',
            'margin_amount' => $this->formatCurrency(
                (float)($item['margin_amount'] ?? 0),
                $currency
            ),
            'discount', 'discount_percent' => (float)($item['discount_percent'] ?? 0) > 0
                ? number_format((float)$item['discount_percent'], 2, ',', ' ') . '%'
                : '-',
            'discount_amount' => $this->formatCurrency(
                (float)($item['discount_amount'] ?? 0),
                $currency
            ),
            'price_after_discount' => $this->formatCurrency(
                (float)($item['price_after_discount'] ?? ($item['unit_price'] ?? 0)),
                $currency
            ),
            'amount_net', 'net_amount' => $this->formatCurrency(
                (float)($item['net_amount'] ?? ($item['amount_net'] ?? 0)),
                $currency
            ),
            'vat_rate', 'tax_percent' => $this->formatVatRateCell($item),
            'amount_vat', 'tax_amount' => $this->formatCurrency(
                (float)($item['tax_amount'] ?? ($item['amount_vat'] ?? 0)),
                $currency
            ),
            'amount_gross', 'gross_amount' => '<strong>' . $this->formatCurrency(
                (float)($item['gross_amount'] ?? ($item['amount_gross'] ?? 0)),
                $currency
            ) . '</strong>',
            default => htmlspecialchars((string)($item[$col] ?? '-'), ENT_QUOTES, 'UTF-8'),
        };
    }

    /** @param array<string, mixed> $item */
    private function formatVatRateCell(array $item): string
    {
        $rawRate = trim((string)($item['tax_percent'] ?? ($item['vat_rate'] ?? '0')), '% ');
        $cleanRate = str_contains($rawRate, '.') ? rtrim(rtrim($rawRate, '0'), '.') : $rawRate;

        return htmlspecialchars(($cleanRate !== '' ? $cleanRate : '0') . '%', ENT_QUOTES, 'UTF-8');
    }

    private function formatCurrency(float $amount, string $currency): string
    {
        $trimmed = trim($currency);
        $fallback = number_format($amount, 2, ',', ' ') . ($trimmed !== '' ? ' ' . $trimmed : '');
        $raw = ($this->currencyFormatter !== null && is_callable($this->currencyFormatter))
            ? (string) ($this->currencyFormatter)($amount, $trimmed)
            : $fallback;

        return htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Formats name cell with optional comment or SKU.
     *
     * @param array<string, mixed> $item Item data.
     */
    private function formatItemNameCell(array $item): string
    {
        $name = '<div style="font-weight:600;color:#0f172a;">'
            . htmlspecialchars((string)($item['item_name'] ?? ($item['name'] ?? 'Item')), ENT_QUOTES, 'UTF-8')
            . '</div>';
        if (!empty($item['comment'])) {
            $name .= '<div style="font-size:7pt;color:#64748b;margin-top:2px;font-style:italic;line-height:1.2;">'
                . htmlspecialchars((string)$item['comment'], ENT_QUOTES, 'UTF-8') . '</div>';
        }
        return $name;
    }
}
