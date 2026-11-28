<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\BlockCompiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Template\Domain\Model\TemplateBlock;

/**
 * Table and record listing block compiler for document templates.
 *
 * Compiles tabular data layouts, line items tables, and records listings into HTML/Twig markup.
 * Delegates financial summaries and KPI metrics to specialized compilers.
 */
final class TemplateTableBlockCompiler
{
    private const string PAGE_BREAK_AVOID_CLOSE = 'page-break-inside:avoid;">';
    private const string TWIG_IF_TAX_ENABLED = '{% if record.tax_mode|default("") != "disabled" %}';
    private const string TWIG_ENDIF = '{% endif %}';
    private const string THEAD_OPEN = '<thead style="display:table-header-group;page-break-inside:avoid;">';
    private const string TD_PAD5_RIGHT = '<td style="border:1px solid #cbd5e1;padding:5px;text-align:right;">';
    private const string TD_PAD4_RIGHT = '<td style="border:1px solid #cbd5e1;padding:4px 8px;text-align:right;">';
    private const string CURRENCY_TD_CLOSE = ') }}</td>';
    private const string TR_CLOSE = '</tr>';

    public function __construct(
        private readonly TemplateFinancialSummaryCompiler $financialSummaryCompiler
            = new TemplateFinancialSummaryCompiler(),
        private readonly TemplateKpiMetricsCompiler $kpiMetricsCompiler = new TemplateKpiMetricsCompiler(),
    ) {
    }

    /** Compiles standard data table primitive with headers. */
    public function compileTableStandard(TemplateBlock $block): string
    {
        $props = $block->props;
        $collection = TemplateBlockSanitizer::sanitizeDottedIdentifier(
            (string)($props['collection'] ?? 'records'),
            'records'
        );
        $title = TemplateBlockSanitizer::escapeStaticText((string)($props['title'] ?? ''));

        /** @var array<int, array<string, string>> $cols */
        $cols = !empty($props['columns']) && is_array($props['columns'])
            ? $props['columns']
            : [
                ['key' => 'id', 'label' => 'ID', 'width' => '50px'],
                ['key' => 'name', 'label' => 'Name / Description', 'width' => 'auto'],
                ['key' => 'created_at', 'label' => 'Date', 'width' => '100px'],
            ];

        $html = '<div class="template-table-standard" style="margin:10px 0;width:100%;page-break-inside:avoid;">';
        if ($title !== '') {
            $html .= sprintf(
                '<div style="font-size:10pt;font-weight:bold;margin-bottom:6px;color:#1e293b;">%s</div>',
                $title
            );
        }

        $html .= '<table style="width:100%;border-collapse:collapse;font-size:8.5pt;">'
            . self::THEAD_OPEN
            . '<tr style="background:#f1f5f9;page-break-inside:avoid;">';
        foreach ($cols as $c) {
            $lbl = TemplateBlockSanitizer::escapeStaticText((string)($c['label'] ?? $c['key'] ?? ''));
            $w = TemplateBlockSanitizer::sanitizeCssLength((string)($c['width'] ?? 'auto'), 'auto', true);
            $html .= sprintf(
                '<th style="border:1px solid #cbd5e1;padding:6px;text-align:left;width:%s;">%s</th>',
                $w,
                $lbl
            );
        }
        $html .= '</tr></thead><tbody>{% for row in ' . $collection
            . '|default([]) %}<tr style="page-break-inside:avoid;">';
        foreach ($cols as $c) {
            $k = TemplateBlockSanitizer::sanitizeIdentifier((string)($c['key'] ?? 'name'), 'name');
            $html .= sprintf(
                '<td style="border:1px solid #cbd5e1;padding:5px 6px;">{{ row.%s|default(\'\')|e }}</td>',
                $k
            );
        }
        $html .= '</tr>{% endfor %}</tbody>';

        if (!empty($props['show_summary'])) {
            $colspan = max(1, count($cols) - 1);
            $html .= '<tfoot style="display:table-footer-group;page-break-inside:avoid;">'
                . '<tr style="background:#f8fafc;font-weight:bold;border-top:2px solid #cbd5e1;'
                . self::PAGE_BREAK_AVOID_CLOSE
                . sprintf(
                    '<td colspan="%d" style="border:1px solid #cbd5e1;padding:6px;text-align:right;">Total:</td>',
                    $colspan
                )
                . '<td style="border:1px solid #cbd5e1;padding:6px;text-align:right;">'
                . '{{ record.amount_gross|default(record.total|default(\'0,00\'))|format_currency }}</td>'
                . '</tr></tfoot>';
        }

        $html .= '</table></div>';

        return $html;
    }

    /** Compiles table primitive with full financial summary footer (Net, VAT, Gross). */
    public function compileTableSummary(TemplateBlock $block): string
    {
        $props = $block->props;
        $title = TemplateBlockSanitizer::escapeStaticText((string)($props['title'] ?? 'Summary Statement'));
        $currency = TemplateBlockSanitizer::sanitizeCurrency((string)($props['currency'] ?? 'PLN'));
        $showTax = !isset($props['show_tax_breakdown']) || (bool)$props['show_tax_breakdown'];
        $collection = TemplateBlockSanitizer::sanitizeDottedIdentifier(
            (string)($props['collection'] ?? 'record.items'),
            'record.items'
        );

        $html = '<div class="template-table-summary" style="margin:12px 0;width:100%;page-break-inside:avoid;">';
        if ($title !== '') {
            $html .= sprintf(
                '<div style="font-size:10.5pt;font-weight:bold;margin-bottom:6px;color:#1e293b;">%s</div>',
                $title
            );
        }

        $currExport = TemplateBlockSanitizer::twigStringLiteral($currency);
        $html .= '<table style="width:100%;border-collapse:collapse;font-size:8.5pt;border:1px solid #cbd5e1;">'
            . self::THEAD_OPEN
            . '<tr style="background:#f1f5f9;border-bottom:2px solid #cbd5e1;font-weight:600;'
            . 'color:#334155;' . self::PAGE_BREAK_AVOID_CLOSE
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:center;width:35px;">#</th>'
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:left;">Item / Description</th>'
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:center;width:55px;">Qty</th>'
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:right;width:80px;">Net Price</th>'
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:right;width:85px;">Net Value</th>'
            . self::TWIG_IF_TAX_ENABLED
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:center;width:55px;">Tax %</th>'
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:right;width:75px;">Tax Amount</th>'
            . '<th style="border:1px solid #cbd5e1;padding:6px;text-align:right;width:95px;">Gross Value</th>'
            . self::TWIG_ENDIF
            . '</tr></thead><tbody>'
            . '{% for row in ' . $collection . '|default([]) %}'
            . '<tr style="border-bottom:1px solid #e2e8f0;page-break-inside:avoid;background:'
            . '{% if loop.index is odd %}#ffffff{% else %}#f8fafc{% endif %};">'
            . '<td style="border:1px solid #cbd5e1;padding:5px;text-align:center;color:#64748b;">{{ loop.index }}</td>'
            . '<td style="border:1px solid #cbd5e1;padding:5px;">'
            . '{{ row.name|default(row.description|default("Item"))|e }}</td>'
            . '<td style="border:1px solid #cbd5e1;padding:5px;text-align:center;">'
            . '{{ row.quantity|default(1) }} {{ row.unit|default("pcs") }}</td>'
            . self::TD_PAD5_RIGHT
            . '{{ row.price_net|default(row.price|default(0))|format_currency(' . $currExport . self::CURRENCY_TD_CLOSE
            . self::TD_PAD5_RIGHT
            . '{{ row.amount_net|default(row.total_net|default(0))|format_currency(' . $currExport
            . self::CURRENCY_TD_CLOSE
            . self::TWIG_IF_TAX_ENABLED
            . '<td style="border:1px solid #cbd5e1;padding:5px;text-align:center;">'
            . '{{ row.vat_rate|default("23%") }}</td>'
            . self::TD_PAD5_RIGHT
            . '{{ row.amount_vat|default(0)|format_currency(' . $currExport . self::CURRENCY_TD_CLOSE
            . '<td style="border:1px solid #cbd5e1;padding:5px;text-align:right;font-weight:600;">'
            . '{{ row.amount_gross|default(row.total_gross|default(0))|format_currency(' . $currExport
            . self::CURRENCY_TD_CLOSE
            . self::TWIG_ENDIF
            . '</tr>{% else %}'
            . '<tr><td colspan="{% if record.tax_mode|default(\'\') != \'disabled\' %}8{% else %}5{% endif %}" '
            . 'style="padding:12px;text-align:center;color:#94a3b8;font-style:italic;">'
            . 'No items to display</td></tr>'
            . '{% endfor %}</tbody>'
            . '<tfoot style="display:table-footer-group;page-break-inside:avoid;">'
            . self::TWIG_IF_TAX_ENABLED
            . '<tr style="background:#f8fafc;font-weight:bold;border-top:2px solid #cbd5e1;'
            . self::PAGE_BREAK_AVOID_CLOSE
            . '<td colspan="4" style="border:1px solid #cbd5e1;padding:6px 8px;text-align:right;">Total:</td>'
            . '<td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:right;">'
            . '{{ record.amount_net|default(sum_net|default("0,00"))|format_currency(' . $currExport
            . self::CURRENCY_TD_CLOSE
            . '<td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:center;">-</td>'
            . '<td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:right;">'
            . '{{ record.amount_vat|default(sum_vat|default("0,00"))|format_currency(' . $currExport
            . self::CURRENCY_TD_CLOSE
            . '<td style="border:1px solid #cbd5e1;padding:6px 8px;text-align:right;color:#0f172a;">'
            . '{{ record.amount_gross|default(sum_gross|default("0,00"))|format_currency(' . $currExport
            . self::CURRENCY_TD_CLOSE
            . self::TR_CLOSE
            . self::TWIG_ENDIF;

        if ($showTax) {
            $html .= self::TWIG_IF_TAX_ENABLED
                . '<tr style="background:#ffffff;font-size:8pt;color:#475569;'
                . self::PAGE_BREAK_AVOID_CLOSE
                . '<td colspan="4" style="border:1px solid #cbd5e1;padding:4px 8px;text-align:right;">'
                . 'Including tax rate {{ record.vat_rate|default("23%") }}:</td>'
                . self::TD_PAD4_RIGHT
                . '{{ record.amount_net|default("0,00")|format_currency(' . $currExport . self::CURRENCY_TD_CLOSE
                . '<td style="border:1px solid #cbd5e1;padding:4px 8px;text-align:center;">'
                . '{{ record.vat_rate|default("23%") }}</td>'
                . self::TD_PAD4_RIGHT
                . '{{ record.amount_vat|default("0,00")|format_currency(' . $currExport . self::CURRENCY_TD_CLOSE
                . self::TD_PAD4_RIGHT
                . '{{ record.amount_gross|default("0,00")|format_currency(' . $currExport . self::CURRENCY_TD_CLOSE
                . self::TR_CLOSE
                . self::TWIG_ENDIF;
        }

        $html .= '<tr style="background:#f1f5f9;font-size:9.5pt;font-weight:bold;border-top:2px solid #0f172a;'
            . self::PAGE_BREAK_AVOID_CLOSE
            . '<td colspan="{% if record.tax_mode|default(\'\') != \'disabled\' %}7{% else %}4{% endif %}" '
            . 'style="border:1px solid #cbd5e1;padding:8px 10px;text-align:right;'
            . 'text-transform:uppercase;color:#0f172a;">Total due:</td>'
            . '<td style="border:1px solid #cbd5e1;padding:8px 10px;text-align:right;color:#2563eb;font-size:10.5pt;">'
            . '{{ (record.tax_mode|default(\'\') == \'disabled\' ? record.amount_net : record.amount_gross)'
            . '|default("0,00")|format_currency(' . $currExport . ') }}'
            . '</td></tr></tfoot></table></div>';

        return $html;
    }

    /** Compiles simple matrix table without heavy headers. */
    public function compileTableSimple(TemplateBlock $block): string
    {
        $props = $block->props;
        $content = (string)($props['content'] ?? '');
        if ($content !== '') {
            $safeContent = HtmlSanitizerService::sanitizeRichText($content);
            return '<div class="template-table-simple" style="margin:8px 0;page-break-inside:avoid;">'
                . $safeContent . '</div>';
        }

        return '<table class="template-table-simple" style="width:100%;border-collapse:collapse;font-size:9pt;'
            . 'page-break-inside:avoid;">'
            . '<tr style="page-break-inside:avoid;">'
            . '<td style="border:1px solid #e2e8f0;padding:6px;background:#f8fafc;width:30%;">'
            . '<strong>Document</strong></td>'
            . '<td style="border:1px solid #e2e8f0;padding:6px;">{{ record.prefix_number|default(\'FV/2026\') }}</td>'
            . '</tr><tr style="page-break-inside:avoid;">'
            . '<td style="border:1px solid #e2e8f0;padding:6px;background:#f8fafc;">'
            . '<strong>Status</strong></td>'
            . '<td style="border:1px solid #e2e8f0;padding:6px;">{{ record.status|default(\'Approved\') }}</td>'
            . '</tr></table>';
    }

    /** Compiles Records Table block for list scope templates ({% for row in records %}). */
    public function compileRecordsTable(TemplateBlock $block): string
    {
        $columns = isset($block->props['columns']) && is_array($block->props['columns'])
            ? $block->props['columns']
            : [
                ['key' => 'id', 'label' => 'ID', 'width' => '60px'],
                ['key' => 'name', 'label' => 'Name / Title', 'width' => 'auto'],
                ['key' => 'created_at', 'label' => 'Date', 'width' => '110px'],
                ['key' => 'status', 'label' => 'Status', 'width' => '90px'],
            ];

        $html = '<table class="template-records-table" style="width:100%;border-collapse:collapse;'
            . 'margin:12px 0;font-size:9pt;border:1px solid #cbd5e1;page-break-inside:avoid;">' . "\n"
            . self::THEAD_OPEN
            . '<tr style="background:#f1f5f9;font-weight:600;color:#334155;'
            . 'border-bottom:2px solid #cbd5e1;page-break-inside:avoid;">' . "\n"
            . '<th style="padding:6px 8px;border:1px solid #cbd5e1;width:35px;text-align:center;">#</th>' . "\n";

        foreach ($columns as $col) {
            $colLabel = TemplateBlockSanitizer::escapeStaticText((string)($col['label'] ?? $col['key'] ?? ''));
            $safeWidth = isset($col['width'])
                ? TemplateBlockSanitizer::sanitizeCssLength((string)$col['width'], 'auto', true)
                : '';
            $widthStyle = $safeWidth !== '' ? 'width:' . $safeWidth . ';' : '';
            $html .= '<th style="padding:6px 8px;border:1px solid #cbd5e1;' . $widthStyle . '">'
                . $colLabel . '</th>' . "\n";
        }
        $html .= '</tr></thead>' . "\n"
            . '<tbody>' . "\n"
            . '{% for row in records %}' . "\n"
            . '<tr style="border-bottom:1px solid #e2e8f0;page-break-inside:avoid;background:'
            . '{% if loop.index is odd %}#ffffff{% else %}#f8fafc{% endif %};">' . "\n"
            . '<td style="padding:6px 8px;border:1px solid #cbd5e1;text-align:center;color:#64748b;">'
            . '{{ loop.index }}</td>' . "\n";

        foreach ($columns as $col) {
            $key = TemplateBlockSanitizer::sanitizeIdentifier((string)($col['key'] ?? 'id'), 'id');
            $html .= '<td style="padding:6px 8px;border:1px solid #cbd5e1;">'
                . '{{ attribute(row, ' . TemplateBlockSanitizer::twigStringLiteral($key) . ')|default("-") }}</td>'
                . "\n";
        }

        $colSpan = count($columns) + 1;
        $html .= self::TR_CLOSE . "\n"
            . '{% else %}' . "\n"
            . '<tr><td colspan="' . $colSpan . '" style="padding:16px;text-align:center;color:#94a3b8;">'
            . 'No records to display</td></tr>' . "\n"
            . '{% endfor %}' . "\n"
            . '</tbody></table>';

        return $html;
    }

    /** Compiles Line Items Table block. */
    public function compileLineItemsTable(TemplateBlock $block): string
    {
        $relation = TemplateBlockSanitizer::sanitizeIdentifier(
            (string)($block->props['relation'] ?? 'invoice_lines'),
            'invoice_lines'
        );
        $title = (string)($block->props['title'] ?? 'Line Items Summary');
        $currency = TemplateBlockSanitizer::sanitizeCurrency((string)($block->props['currency'] ?? 'PLN'));
        $isInternal = !empty($block->props['include_cost_and_margin'])
            || !empty($block->props['internal']);

        $fn = $isInternal ? 'related_table_internal' : 'related_table';

        return sprintf(
            '{{ %s(%s, ["name", "quantity", "price_net", "amount_net", "vat_rate", '
            . '"amount_vat", "amount_gross"], {"title": %s, "show_total": true, '
            . '"show_financial_summary": true, "currency": %s, "items": record.items|default([])}) }}',
            $fn,
            TemplateBlockSanitizer::twigStringLiteral($relation),
            TemplateBlockSanitizer::twigStringLiteral($title),
            TemplateBlockSanitizer::twigStringLiteral($currency)
        );
    }

    /** Compiles Internal Line Items Table block with purchase cost and profit margins. */
    public function compileLineItemsTableInternal(TemplateBlock $block): string
    {
        $relation = TemplateBlockSanitizer::sanitizeIdentifier(
            (string)($block->props['relation'] ?? 'invoice_lines'),
            'invoice_lines'
        );
        $title = (string)($block->props['title'] ?? 'Line Items Summary (with Margin)');
        $currency = TemplateBlockSanitizer::sanitizeCurrency((string)($block->props['currency'] ?? 'PLN'));

        return sprintf(
            '{{ related_table_internal(%s, ["name", "quantity", "price_net", "purchase_cost", '
            . '"margin_percent", "amount_net", "vat_rate", "amount_vat", "amount_gross"], {"title": %s, '
            . '"show_total": true, "show_financial_summary": true, "currency": %s, '
            . '"items": record.items|default([])}) }}',
            TemplateBlockSanitizer::twigStringLiteral($relation),
            TemplateBlockSanitizer::twigStringLiteral($title),
            TemplateBlockSanitizer::twigStringLiteral($currency)
        );
    }

    /** @see TemplateFinancialSummaryCompiler::compileFinancialSummary() */
    public function compileFinancialSummary(TemplateBlock $block): string
    {
        return $this->financialSummaryCompiler->compileFinancialSummary($block);
    }

    /** @see TemplateFinancialSummaryCompiler::compileTaxSummaryBox() */
    public function compileTaxSummaryBox(TemplateBlock $block): string
    {
        return $this->financialSummaryCompiler->compileTaxSummaryBox($block);
    }

    /** @see TemplateKpiMetricsCompiler::compileListHeader() */
    public function compileListHeader(TemplateBlock $block): string
    {
        return $this->kpiMetricsCompiler->compileListHeader($block);
    }

    /** @see TemplateKpiMetricsCompiler::compileListSummary() */
    public function compileListSummary(TemplateBlock $block): string
    {
        return $this->kpiMetricsCompiler->compileListSummary($block);
    }

    /** @see TemplateKpiMetricsCompiler::compileListKpiBar() */
    public function compileListKpiBar(TemplateBlock $block): string
    {
        return $this->kpiMetricsCompiler->compileListKpiBar($block);
    }

    /** @see TemplateKpiMetricsCompiler::compileKpiMetric() */
    public function compileKpiMetric(TemplateBlock $block, callable $exprResolver): string
    {
        return $this->kpiMetricsCompiler->compileKpiMetric($block, $exprResolver);
    }
}
