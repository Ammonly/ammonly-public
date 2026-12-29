<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Renders HTML document, line tables, per-rate VAT summary, and statutory Art. 106e notices
 * for `InvoiceVisualizationService` (preliminary FA(3) visualization draft skeleton).
 */
final readonly class InvoiceVisualizationHtmlRenderer
{
    private const string TR_OPEN = '<tr><td>';
    private const string TD_SEP = '</td><td>';
    private const string TR_CLOSE = '</td></tr>';
    private const string TABLE_CLOSE = '</tbody></table>';

    /** @param array<string, mixed> $ctx */
    public function renderDocument(array $ctx, string $locale): string
    {
        $heading = !empty($ctx['custom_heading'])
            ? $this->esc((string) $ctx['custom_heading'])
            : $this->esc(
                InvoiceTranslationResolver::translate('Invoice Visualization', 'Invoice Visualization', $locale)
            );
        $subtitle = !empty($ctx['custom_subtitle'])
            ? $this->esc((string) $ctx['custom_subtitle'])
            : $this->esc(
                InvoiceTranslationResolver::translate(
                    'invoice_visualization_subtitle',
                    'Structured e-Invoice FA(3)',
                    $locale
                )
            );
        $watermark = !empty($ctx['is_draft'])
            ? sprintf(
                '<p class="invoice-draft-banner">%s</p>',
                $this->esc(InvoiceTranslationResolver::translate('invoice_draft_watermark', 'DRAFT', $locale))
            )
            : '';

        $sellerTitle = InvoiceTranslationResolver::translate('invoice_seller_heading', 'Seller', $locale);
        $buyerTitle = InvoiceTranslationResolver::translate('invoice_buyer_heading', 'Buyer', $locale);
        $sellerHtml = $this->renderPartyBox($sellerTitle, (array) ($ctx['seller'] ?? []));
        $buyerHtml = $this->renderPartyBox($buyerTitle, (array) ($ctx['buyer'] ?? []));
        $recipient = is_array($ctx['recipient'] ?? null) ? $ctx['recipient'] : [];
        $payer = is_array($ctx['payer'] ?? null) ? $ctx['payer'] : [];
        $recipientHtml = !empty($recipient['name'])
            ? $this->renderPartyBox(
                InvoiceTranslationResolver::translate('invoice_recipient_heading', 'Recipient', $locale),
                $recipient
            )
            : '';
        $payerHtml = !empty($payer['name'])
            ? $this->renderPartyBox(
                InvoiceTranslationResolver::translate('invoice_payer_heading', 'Payer', $locale),
                $payer
            )
            : '';
        $lines = (array) ($ctx['lines'] ?? []);
        $isMargin = (bool) ($ctx['is_margin'] ?? false);
        $currency = (string) ($ctx['currency'] ?? '');
        $corrSections = is_array($ctx['correction_sections'] ?? null) ? $ctx['correction_sections'] : null;
        $tableHtml = $corrSections !== null
            ? $this->renderCorrectionThreeSections($corrSections, $isMargin, $currency, $locale)
            : $this->renderLinesTable($lines, $isMargin, $currency, $locale);
        $rateSummaryHtml = $isMargin ? '' : $this->renderRateSummaryTable($lines, $currency, $locale);
        $notices = $this->renderStatutoryNotices($ctx, $locale);
        $issueDate = (string) ($ctx['issue_date'] ?? '');
        $saleDate = trim((string) ($ctx['sale_date'] ?? ''));
        $saleMeta = ($saleDate !== '' && $saleDate !== $issueDate)
            ? ' | <span class="invoice-vis-sale-date">' . $this->esc($saleDate) . '</span>'
            : '';

        return sprintf(
            '<article class="ammonly-invoice-visualization">%s'
            . '<header class="invoice-vis-header">'
            . '<section class="invoice-vis-title"><h1>%s</h1><p>%s</p></section>'
            . '<section class="invoice-vis-meta"><strong>%s</strong><span>%s | %s%s</span></section>'
            . '</header><section class="invoice-vis-parties">%s%s%s%s</section>%s%s'
            . '<footer class="invoice-vis-total">%s %s</footer>%s%s</article>',
            $watermark,
            $heading,
            $subtitle,
            $this->esc((string) ($ctx['invoice_number'] ?? '')),
            $this->esc((string) ($ctx['invoice_kind'] ?? 'VAT')),
            $this->esc($issueDate),
            $saleMeta,
            $sellerHtml,
            $buyerHtml,
            $recipientHtml,
            $payerHtml,
            $tableHtml,
            $rateSummaryHtml,
            $this->esc((string) ($ctx['grand_total'] ?? '0.00')),
            $this->esc($currency),
            $notices,
            (string) ($ctx['qr_html'] ?? '')
        );
    }

    /** @param array<string, mixed> $party */
    private function renderPartyBox(string $roleTitle, array $party): string
    {
        $nipLine = !empty($party['nip'])
            ? '<span class="invoice-vis-nip">NIP: ' . $this->esc((string) $party['nip']) . '</span>'
            : '';
        $addr = trim(((string) ($party['address_line_1'] ?? '')) . ' ' . ((string) ($party['address_line_2'] ?? '')));

        return sprintf(
            '<section class="invoice-vis-party-card">'
            . '<h2 class="invoice-vis-party-role">%s</h2>'
            . '<p class="invoice-vis-party-name">%s</p>%s'
            . '<p class="invoice-vis-party-addr">%s</p></section>',
            $this->esc($roleTitle),
            $this->esc((string) ($party['name'] ?? '-')),
            $nipLine,
            $this->esc($addr)
        );
    }

    /** @param array<string, mixed> $sections */
    private function renderCorrectionThreeSections(
        array $sections,
        bool $isMargin,
        string $currency,
        string $locale,
    ): string {
        $beforeTitle = $this->tr('invoice_section_before_correction', '1. Before Correction', $locale);
        $afterTitle = $this->tr('invoice_section_after_correction', '2. After Correction', $locale);
        $changeTitle = $this->tr('invoice_section_correction_change', '3. Change (Difference)', $locale);

        $beforeHtml = $this->renderLinesTable((array) ($sections['before_lines'] ?? []), $isMargin, $currency, $locale);
        $afterHtml = $this->renderLinesTable((array) ($sections['after_lines'] ?? []), $isMargin, $currency, $locale);
        $changes = (array) ($sections['change_lines'] ?? []);
        $safeCurr = $this->esc($currency);
        $changeRows = '';
        foreach ($changes as $idx => $ch) {
            if (!is_array($ch)) {
                continue;
            }
            $cells = [
                (string) ($idx + 1),
                $this->esc((string) ($ch['item_name'] ?? '')),
                $this->esc((string) ($ch['delta_quantity'] ?? '0')),
                $this->esc((string) ($ch['unit'] ?? 'pcs')),
                $this->esc((string) ($ch['delta_net'] ?? '0.00')),
                $this->esc((string) ($ch['tax_code'] ?? '')),
                $this->esc((string) ($ch['delta_tax'] ?? '0.00')),
                $this->esc((string) ($ch['delta_gross'] ?? '0.00')),
            ];
            $changeRows .= self::TR_OPEN . implode(self::TD_SEP, $cells) . self::TR_CLOSE;
        }
        $grossLbl = $this->tr('invoice_col_gross', 'Delta Gross', $locale) . ($safeCurr !== '' ? " ({$safeCurr})" : '');
        $hdrCells = [
            '#',
            $this->tr('invoice_col_item', 'Item', $locale),
            $this->tr('invoice_col_qty', 'Delta Qty', $locale),
            $this->tr('invoice_col_unit', 'Unit', $locale),
            $this->tr('invoice_col_net', 'Delta Net', $locale),
            $this->tr('invoice_col_vat', 'VAT', $locale),
            $this->tr('invoice_col_vat_amount', 'Delta VAT', $locale),
            $grossLbl,
        ];
        $changeTable = '<table class="invoice-vis-table invoice-vis-change-table"><thead><tr><th>'
            . implode('</th><th>', $hdrCells) . '</th></tr></thead><tbody>'
            . $changeRows . self::TABLE_CLOSE;

        return "<section class=\"invoice-vis-corr-section\"><h3>{$beforeTitle}</h3>{$beforeHtml}</section>"
            . "<section class=\"invoice-vis-corr-section\"><h3>{$afterTitle}</h3>{$afterHtml}</section>"
            . "<section class=\"invoice-vis-corr-section\"><h3>{$changeTitle}</h3>{$changeTable}</section>";
    }

    /** @param list<array<string, mixed>> $lines */
    private function renderLinesTable(array $lines, bool $isMargin, string $currency, string $locale): string
    {
        $safeCurr = $this->esc($currency);
        $lblItem = $this->tr('invoice_col_item', 'Item', $locale);
        $lblQty = $this->tr('invoice_col_qty', 'Qty', $locale);
        $lblUnit = $this->tr('invoice_col_unit', 'Unit', $locale);
        $lblUnitNet = $this->tr('invoice_col_unit_net', 'Unit Net', $locale);
        $lblDiscount = $this->tr('invoice_col_discount', 'Discount', $locale);
        $lblNet = $this->tr('invoice_col_net', 'Net', $locale);
        $lblVat = $this->tr('invoice_col_vat', 'VAT', $locale);
        $lblVatAmt = $this->tr('invoice_col_vat_amount', 'VAT Amt', $locale);
        $lblGross = $this->tr('invoice_col_gross', 'Gross', $locale);
        $grossHdr = $safeCurr !== '' ? "{$lblGross} ({$safeCurr})" : $lblGross;
        $hasDiscounts = !$isMargin && $this->hasAnyDiscount($lines);
        $discTh = $hasDiscounts ? "<th>{$lblDiscount}</th>" : '';
        $headers = $isMargin
            ? "<th>#</th><th>{$lblItem}</th><th>{$lblQty}</th><th>{$lblUnit}</th><th>{$grossHdr}</th>"
            : "<th>#</th><th>{$lblItem}</th><th>{$lblQty}</th><th>{$lblUnit}</th><th>{$lblUnitNet}</th>{$discTh}"
                . "<th>{$lblNet}</th><th>{$lblVat}</th><th>{$lblVatAmt}</th><th>{$grossHdr}</th>";

        $beforePrefix = InvoiceTranslationResolver::translate('invoice_before_correction_prefix', '[Before]', $locale);
        $rowsHtml = '';
        foreach ($lines as $idx => $line) {
            $rowsHtml .= $this->renderSingleLineRow($idx + 1, $line, $isMargin, $hasDiscounts, $beforePrefix);
        }

        return '<table class="invoice-vis-table"><thead><tr>' . $headers . '</tr></thead>'
            . '<tbody>' . $rowsHtml . self::TABLE_CLOSE;
    }

    /** @param array<string, mixed> $line */
    private function renderSingleLineRow(
        int $rowNum,
        array $line,
        bool $isMargin,
        bool $hasDiscounts,
        string $beforePrefix,
    ): string {
        $prefix = !empty($line['is_before_correction']) ? ($beforePrefix . ' ') : '';
        $name = $this->esc($prefix . (string) ($line['item_name'] ?? ''));
        $qtyRaw = (string) ($line['quantity'] ?? '1');
        $qty = $this->esc($qtyRaw);
        $unit = $this->esc((string) ($line['unit'] ?? 'pcs'));
        [$unitNetDec, $netDec, $vatDec, $grossDec] = $this->resolveLineAmounts($line, $qtyRaw);

        if ($isMargin) {
            $gross = $this->esc((string) ($line['gross_amount'] ?? $grossDec));

            return self::TR_OPEN . implode(self::TD_SEP, [(string) $rowNum, $name, $qty, $unit, $gross])
                . self::TR_CLOSE;
        }

        $cells = [(string) $rowNum, $name, $qty, $unit, $this->esc($unitNetDec)];
        if ($hasDiscounts) {
            $cells[] = $this->esc((string) ($line['discount_percent'] ?? '0.00')) . '%';
        }
        $cells[] = $this->esc($netDec);
        $cells[] = $this->esc((string) ($line['tax_code'] ?? ''));
        $cells[] = $this->esc($vatDec);
        $cells[] = $this->esc($grossDec);

        return self::TR_OPEN . implode(self::TD_SEP, $cells) . self::TR_CLOSE;
    }

    /** @param list<array<string, mixed>> $lines */
    private function hasAnyDiscount(array $lines): bool
    {
        foreach ($lines as $line) {
            if ((float) ($line['discount_percent'] ?? $line['discount_amount'] ?? 0) > 0.0) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $lines */
    private function renderRateSummaryTable(array $lines, string $currency, string $locale = 'en'): string
    {
        if ($lines === []) {
            return '';
        }
        $buckets = [];
        foreach ($lines as $line) {
            $sign = !empty($line['is_before_correction']) ? -1 : 1;
            $rateKey = trim((string) ($line['tax_code'] ?? '')) ?: '0';
            [, $netStr, $vatStr, $grossStr] = $this->resolveLineAmounts($line, (string) ($line['quantity'] ?? '1'));
            $cur = $buckets[$rateKey] ?? [BigDecimal::zero(), BigDecimal::zero(), BigDecimal::zero()];
            $buckets[$rateKey] = [
                $cur[0]->plus(BigDecimal::of($netStr)->multipliedBy($sign)),
                $cur[1]->plus(BigDecimal::of($vatStr)->multipliedBy($sign)),
                $cur[2]->plus(BigDecimal::of($grossStr)->multipliedBy($sign)),
            ];
        }
        $safeCurr = $this->esc($currency);
        $currSuffix = $safeCurr !== '' ? " ({$safeCurr})" : '';
        $rows = '';
        foreach ($buckets as $rateLabel => [$netSum, $vatSum, $grossSum]) {
            $cells = [
                $this->esc((string) $rateLabel),
                $this->esc($netSum->toScale(2, RoundingMode::HalfUp)->__toString()),
                $this->esc($vatSum->toScale(2, RoundingMode::HalfUp)->__toString()),
                $this->esc($grossSum->toScale(2, RoundingMode::HalfUp)->__toString()),
            ];
            $rows .= self::TR_OPEN . implode(self::TD_SEP, $cells) . self::TR_CLOSE;
        }
        $lblRate = $this->tr('invoice_col_vat_rate', 'VAT Rate', $locale);
        $lblNet = $this->tr('invoice_col_net', 'Net', $locale);
        $lblVat = $this->tr('invoice_col_vat', 'VAT', $locale);
        $lblGross = $this->tr('invoice_col_gross', 'Gross', $locale);

        return "<table class=\"invoice-vis-rate-summary\"><thead><tr><th>{$lblRate}</th>"
            . "<th>{$lblNet}{$currSuffix}</th><th>{$lblVat}{$currSuffix}</th><th>{$lblGross}{$currSuffix}</th>"
            . '</tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    /**
     * @param array<string, mixed> $line
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function resolveLineAmounts(array $line, string $qtyRaw): array
    {
        $qty = is_numeric($qtyRaw) && (float) $qtyRaw > 0 ? BigDecimal::of($qtyRaw) : BigDecimal::one();
        $net = BigDecimal::of(is_numeric($line['net_amount'] ?? null) ? (string) $line['net_amount'] : '0.00')
            ->toScale(2, RoundingMode::HalfUp);
        $unitNet = $this->hasNumericValue($line, 'unit_price')
            ? BigDecimal::of((string) $line['unit_price'])->toScale(2, RoundingMode::HalfUp)
            : $net->dividedBy($qty, 2, RoundingMode::HalfUp);
        $vat = $this->resolveLineVat($line, $net);
        $gross = $this->hasNumericValue($line, 'gross_amount')
            ? BigDecimal::of((string) $line['gross_amount'])->toScale(2, RoundingMode::HalfUp)
            : $net->plus($vat)->toScale(2, RoundingMode::HalfUp);

        return [$unitNet->__toString(), $net->__toString(), $vat->__toString(), $gross->__toString()];
    }

    /** @param array<string, mixed> $line */
    private function resolveLineVat(array $line, BigDecimal $net): BigDecimal
    {
        if ($this->hasNumericValue($line, 'tax_amount')) {
            return BigDecimal::of((string) $line['tax_amount'])->toScale(2, RoundingMode::HalfUp);
        }
        if ($this->hasNumericValue($line, 'gross_amount')) {
            return BigDecimal::of((string) $line['gross_amount'])->minus($net)->toScale(2, RoundingMode::HalfUp);
        }
        $rateCode = trim((string) ($line['tax_percent'] ?? $line['tax_code'] ?? '0'));
        $pct = is_numeric($rateCode) ? BigDecimal::of($rateCode) : BigDecimal::zero();

        return $net->multipliedBy($pct)->dividedBy(BigDecimal::of('100'), 2, RoundingMode::HalfUp);
    }

    /** @param array<string, mixed> $line */
    private function hasNumericValue(array $line, string $key): bool
    {
        return isset($line[$key]) && (string) $line[$key] !== '' && is_numeric($line[$key]);
    }

    /** @param array<string, mixed> $ctx */
    private function renderStatutoryNotices(array $ctx, string $locale): string
    {
        $notes = [];
        $flagMap = [
            'is_split_payment'  => ['split_payment_notice', 'Split payment mechanism'],
            'is_reverse_charge' => ['reverse_charge_notice', 'Reverse charge'],
            'is_cash_method'    => ['cash_method_notice', 'Cash accounting'],
            'is_self_billing'   => ['self_billing_notice', 'Self-billing'],
        ];
        foreach ($flagMap as $flagKey => [$transKey, $fallback]) {
            if (!empty($ctx[$flagKey])) {
                $notes[] = InvoiceTranslationResolver::translate($transKey, $fallback, $locale);
            }
        }
        if (!empty($ctx['is_margin'])) {
            $key = match ((string) ($ctx['margin_procedure'] ?? 'used_goods')) {
                'tourism'   => 'margin_tourism_notice',
                'art_works' => 'margin_art_works_notice',
                'antiques'  => 'margin_antiques_notice',
                default     => 'margin_used_goods_notice',
            };
            $notes[] = InvoiceTranslationResolver::translate($key, 'Margin scheme', $locale);
        }
        if (!empty($ctx['exemption_basis'])) {
            $notes[] = (string) $ctx['exemption_basis'];
        }

        return $notes === [] ? '' : '<p class="invoice-vis-notices">' . $this->esc(implode(' | ', $notes)) . '</p>';
    }

    private function tr(string $key, string $fallback, string $locale): string
    {
        return $this->esc(InvoiceTranslationResolver::translate($key, $fallback, $locale));
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
