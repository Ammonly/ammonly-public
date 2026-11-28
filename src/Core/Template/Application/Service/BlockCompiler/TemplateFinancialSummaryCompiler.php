<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\BlockCompiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Domain\Model\TemplateBlock;

/**
 * Compiler for financial summary and tax breakdown blocks in document templates.
 */
final class TemplateFinancialSummaryCompiler
{
    private const string CURRENCY_CELL_CLOSE = ') }}</td></tr>';

    /** Compiles Financial Summary block with safe single-quoted Twig currency literals. */
    public function compileFinancialSummary(TemplateBlock $block): string
    {
        $currency = TemplateBlockSanitizer::sanitizeCurrency((string)($block->props['currency'] ?? 'PLN'));
        $width = TemplateBlockSanitizer::sanitizeCssLength((string)($block->props['width'] ?? '280px'), '280px', false);
        $currLit = TemplateBlockSanitizer::twigStringLiteral($currency);

        return '<div style="margin:16px 0;width:100%;text-align:right;page-break-inside:avoid;">'
            . '<table style="width:' . $width . ';margin-left:auto;border-collapse:collapse;">'
            . '<tr><td style="padding:4px 8px;color:#64748b;">Total Net:</td>'
            . '<td style="padding:4px 8px;font-weight:600;">{{ record.amount_net|format_currency('
            . $currLit . self::CURRENCY_CELL_CLOSE
            . '{% if record.tax_mode|default("") != "disabled" %}'
            . '<tr><td style="padding:4px 8px;color:#64748b;">VAT Amount:</td>'
            . '<td style="padding:4px 8px;font-weight:600;">{{ record.amount_vat|format_currency('
            . $currLit . self::CURRENCY_CELL_CLOSE
            . '<tr style="border-top:2px solid #0f172a;">'
            . '<td style="padding:6px 8px;font-weight:bold;">Total Gross:</td>'
            . '<td style="padding:6px 8px;font-weight:bold;font-size:12pt;color:#0f172a;">'
            . '{{ record.amount_gross|format_currency('
            . $currLit . self::CURRENCY_CELL_CLOSE
            . '{% endif %}'
            . '</table></div>';
    }

    /** Compiles VAT Tax Summary breakdown block. */
    public function compileTaxSummaryBox(TemplateBlock $block): string
    {
        $rate = TemplateBlockSanitizer::escapeStaticText((string)($block->props['rate'] ?? '23%'));

        return '{% if record.tax_mode|default("") != "disabled" %}'
            . '<div style="margin:16px 0;width:100%;page-break-inside:avoid;">'
            . '<table style="width:100%;border-collapse:collapse;font-size:9pt;border:1px solid #cbd5e1;">'
            . '<thead><tr style="background:#f1f5f9;font-weight:600;color:#334155;border-bottom:1px solid #cbd5e1;">'
            . '<th style="padding:6px;text-align:left;">Tax Rate</th>'
            . '<th style="padding:6px;text-align:right;">Net Value</th>'
            . '<th style="padding:6px;text-align:right;">Tax Amount</th>'
            . '<th style="padding:6px;text-align:right;">Gross Value</th>'
            . '</tr></thead><tbody>'
            . '<tr><td style="padding:6px;">' . $rate . '</td>'
            . '<td style="padding:6px;text-align:right;">{{ record.amount_net|format_currency }}</td>'
            . '<td style="padding:6px;text-align:right;">{{ record.amount_vat|format_currency }}</td>'
            . '<td style="padding:6px;text-align:right;">{{ record.amount_gross|format_currency }}</td></tr>'
            . '</tbody></table></div>'
            . '{% endif %}';
    }
}
