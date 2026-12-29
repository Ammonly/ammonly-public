<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service\Renderer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Renders HTML table footers (financial summaries and simple totals) for document tables.
 */
final readonly class TemplateTableSummaryRenderer
{
    private const string CELL_STYLE = 'overflow: hidden; word-break: break-word; box-sizing: border-box;';
    private const string STYLE_PRIMARY_TOTAL = ' style="padding: 8px 10px; text-align: right; color: #0f172a; ';
    private const string STYLE_SECONDARY_TOTAL = ' style="padding: 6px 10px; text-align: right; color: #64748b; ';
    private const string TFOOT_OPEN = '<tfoot style="display: table-footer-group; page-break-inside: avoid;">';
    private const string TR_PRIMARY_TOTAL
        = '<tr style="border-top: 2px solid #0f172a; font-weight: bold; background: #f1f5f9;">';
    private const string TD_COLSPAN_OPEN = '<td colspan="';
    private const string TD_PRIMARY_VAL_OPEN
        = '<td style="padding: 8px 10px; text-align: right; color: #2563eb; font-size: 11pt; ';
    private const string TD_SECONDARY_VAL_OPEN = '<td style="padding: 6px 10px; text-align: right; font-weight: 600; ';
    private const string TD_CLOSE = '</td>';
    private const string TR_CLOSE = '</tr>';
    private const string TFOOT_CLOSE = '</tr></tfoot>';

    public function __construct(
        private TemplateTableFinancialCalculator $calculator = new TemplateTableFinancialCalculator(),
        private mixed $currencyFormatter = null
    ) {
    }

    /**
     * Renders financial summary footer (Net, Tax, Gross) for related table.
     *
     * @param array<int, string>        $columns      Column definitions.
     * @param string                    $currency     Currency string.
     * @param bool                      $taxesEnabled Whether taxes are enabled on record.
     * @param array<string, mixed>|null $record       Optional record dictionary.
     * @param array<int, mixed>         $rawItems     Raw item rows.
     */
    public function renderFinancialSummaryFooter(
        array $columns,
        string $currency,
        bool $taxesEnabled = true,
        ?array $record = null,
        array $rawItems = []
    ): string {
        $colspan = max(1, count($columns) - 1);

        if ($record === null && $rawItems === []) {
            return $this->renderEmptyFinancialSummary($colspan, $currency, $taxesEnabled);
        }

        [$net, $vat, $gross] = $this->calculator->calculateTotals($record, $rawItems, $taxesEnabled);

        $netFormatted = htmlspecialchars($this->formatCurrency($net, $currency), ENT_QUOTES, 'UTF-8');
        $vatFormatted = htmlspecialchars($this->formatCurrency($vat, $currency), ENT_QUOTES, 'UTF-8');
        $grossFormatted = htmlspecialchars($this->formatCurrency($gross, $currency), ENT_QUOTES, 'UTF-8');

        if (!$taxesEnabled) {
            return self::TFOOT_OPEN
                . self::TR_PRIMARY_TOTAL
                . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_PRIMARY_TOTAL
                . self::CELL_STYLE
                . 'Total (Net):</td>'
                . self::TD_PRIMARY_VAL_OPEN
                . self::CELL_STYLE
                . $netFormatted . self::TD_CLOSE
                . self::TFOOT_CLOSE;
        }

        return self::TFOOT_OPEN
            . '<tr style="border-top: 2px solid #cbd5e1; background: #f8fafc;">'
            . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_SECONDARY_TOTAL
            . self::CELL_STYLE
            . 'Total Net:</td>'
            . self::TD_SECONDARY_VAL_OPEN
            . self::CELL_STYLE
            . $netFormatted . self::TD_CLOSE
            . self::TR_CLOSE
            . '<tr style="background: #f8fafc;">'
            . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_SECONDARY_TOTAL
            . self::CELL_STYLE
            . 'Tax Amount:</td>'
            . self::TD_SECONDARY_VAL_OPEN
            . self::CELL_STYLE
            . $vatFormatted . self::TD_CLOSE
            . self::TR_CLOSE
            . self::TR_PRIMARY_TOTAL
            . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_PRIMARY_TOTAL
            . self::CELL_STYLE
            . 'Total Gross (Due):</td>'
            . self::TD_PRIMARY_VAL_OPEN
            . self::CELL_STYLE
            . $grossFormatted . self::TD_CLOSE
            . self::TFOOT_CLOSE;
    }

    /**
     * Renders simple total footer for related table.
     *
     * @param array<int, string>        $columns  Column definitions.
     * @param string                    $currency Currency string.
     * @param array<string, mixed>|null $record   Optional record.
     * @param array<int, mixed>         $rawItems Raw items.
     */
    public function renderTotalFooter(
        array $columns,
        string $currency,
        ?array $record = null,
        array $rawItems = []
    ): string {
        $colspan = max(1, count($columns) - 1);

        if ($record === null && $rawItems === []) {
            return self::TFOOT_OPEN
                . self::TR_PRIMARY_TOTAL
                . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_PRIMARY_TOTAL
                . self::CELL_STYLE
                . 'Total:</td>'
                . self::TD_PRIMARY_VAL_OPEN
                . self::CELL_STYLE
                . '0.00</td>'
                . self::TFOOT_CLOSE;
        }

        [$net, , $gross] = $this->calculator->calculateTotals($record, $rawItems, false);
        $total = $gross > 0.0 ? $gross : $net;
        $totalFormatted = htmlspecialchars($this->formatCurrency($total, $currency), ENT_QUOTES, 'UTF-8');

        return self::TFOOT_OPEN
            . self::TR_PRIMARY_TOTAL
            . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_PRIMARY_TOTAL
            . self::CELL_STYLE
            . 'Total:</td>'
            . self::TD_PRIMARY_VAL_OPEN
            . self::CELL_STYLE
            . $totalFormatted . self::TD_CLOSE
            . self::TFOOT_CLOSE;
    }

    /**
     * Renders fallback numeric 0,00 markup when no record or items are present (zero raw Twig).
     */
    private function renderEmptyFinancialSummary(int $colspan, string $currency, bool $taxesEnabled): string
    {
        $zeroFormatted = htmlspecialchars($this->formatCurrency(0.0, $currency), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if (!$taxesEnabled) {
            return self::TFOOT_OPEN
                . self::TR_PRIMARY_TOTAL
                . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_PRIMARY_TOTAL
                . self::CELL_STYLE
                . 'Total (Net):</td>'
                . self::TD_PRIMARY_VAL_OPEN
                . self::CELL_STYLE
                . $zeroFormatted . self::TD_CLOSE
                . self::TFOOT_CLOSE;
        }

        return self::TFOOT_OPEN
            . '<tr style="border-top: 2px solid #cbd5e1; background: #f8fafc;">'
            . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_SECONDARY_TOTAL
            . self::CELL_STYLE
            . 'Total Net:</td>'
            . self::TD_SECONDARY_VAL_OPEN
            . self::CELL_STYLE
            . $zeroFormatted . self::TD_CLOSE
            . self::TR_CLOSE
            . '<tr style="background: #f8fafc;">'
            . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_SECONDARY_TOTAL
            . self::CELL_STYLE
            . 'Tax Amount:</td>'
            . self::TD_SECONDARY_VAL_OPEN
            . self::CELL_STYLE
            . $zeroFormatted . self::TD_CLOSE
            . self::TR_CLOSE
            . self::TR_PRIMARY_TOTAL
            . self::TD_COLSPAN_OPEN . $colspan . '"' . self::STYLE_PRIMARY_TOTAL
            . self::CELL_STYLE
            . 'Total Gross (Due):</td>'
            . self::TD_PRIMARY_VAL_OPEN
            . self::CELL_STYLE
            . $zeroFormatted . self::TD_CLOSE
            . self::TFOOT_CLOSE;
    }

    private function formatCurrency(float $amount, string $currency): string
    {
        $trimmed = trim($currency);
        if ($this->currencyFormatter !== null && is_callable($this->currencyFormatter)) {
            return (string) ($this->currencyFormatter)($amount, $trimmed);
        }
        $formatted = number_format($amount, 2, ',', ' ');

        return $trimmed !== '' ? ($formatted . ' ' . $trimmed) : $formatted;
    }
}
