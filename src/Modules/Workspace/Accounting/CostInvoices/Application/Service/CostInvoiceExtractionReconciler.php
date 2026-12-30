<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Validation\{IbanValidator, KsefNumberValidator};
use Brick\Math\{BigDecimal, RoundingMode};
use App\Modules\Workspace\Accounting\CostInvoices\Domain\ValueObject\ExtractedCostInvoiceDraft;

/**
 * Normalizes and mathematically reconciles extracted cost invoice headers and line items using
 * `Brick\Math\BigDecimal` (handling multi-page summary vs detail tables, percentage fee lines such
 * as Hetzner Backup `%`, 4-decimal cloud unit prices, IBAN normalization, and date cross-checks).
 */
final readonly class CostInvoiceExtractionReconciler
{
    private const string ZERO_2 = '0.00';
    private const array CURRENCY_SYMBOLS = [
        '€' => 'EUR', 'EUR' => 'EUR', 'PLN' => 'PLN', 'ZL' => 'PLN',
        '$' => 'USD', 'USD' => 'USD', '£' => 'GBP', 'GBP' => 'GBP', 'CHF' => 'CHF', 'CZK' => 'CZK',
    ];

    public function reconcile(
        ExtractedCostInvoiceDraft $draft,
        string $defaultCurrency = '',
    ): ExtractedCostInvoiceDraft {
        $lowConf = $draft->lowConfidenceFields;
        $warnings = $draft->warnings;

        $currency = $this->normalizeCurrency($draft->currency, $defaultCurrency, $lowConf);
        [$issueDate, $saleDate, $dueDate] = $this->reconcileDates($draft, $lowConf, $warnings);
        [$sellerTaxId, $sellerCountry] = $this->normalizeTaxIdAndCountry(
            $draft->sellerTaxId,
            $draft->sellerCountryCode,
            $lowConf
        );
        $iban = $this->normalizeIban($draft->sellerIban, $sellerCountry, $lowConf);
        $ksefNo = ($draft->ksefNumber !== null && KsefNumberValidator::isValid($draft->ksefNumber))
            ? strtoupper(trim($draft->ksefNumber))
            : null;

        [$lines, $netStr, $vatStr, $grossStr] = $this->reconcileLinesAndTotals(
            $draft->lines,
            $currency,
            $this->toMoney($draft->subtotal, 2),
            $this->toMoney($draft->taxTotal, 2),
            $this->toMoney($draft->grandTotal, 2),
            $lowConf,
            $warnings
        );
        $this->flagMissingRequiredStrings($draft, $lowConf);

        return new ExtractedCostInvoiceDraft(
            invoiceNumber: trim($draft->invoiceNumber), invoiceKind: $this->normalizeKind($draft->invoiceKind),
            sellerTaxId: $sellerTaxId, sellerName: trim($draft->sellerName), issueDate: $issueDate,
            currency: $currency, subtotal: $netStr, taxTotal: $vatStr, grandTotal: $grossStr,
            extractionMethod: $draft->extractionMethod, acquisitionSource: $draft->acquisitionSource,
            ksefNumber: $ksefNo, sellerCountryCode: $sellerCountry !== '' ? $sellerCountry : null,
            sellerAddress: self::trimOrNull($draft->sellerAddress), sellerIban: $iban,
            sellerSwift: $draft->sellerSwift !== null ? strtoupper(trim($draft->sellerSwift)) : null,
            buyerTaxId: self::trimOrNull($draft->buyerTaxId), buyerName: self::trimOrNull($draft->buyerName),
            saleDate: $saleDate, paymentDueDate: $dueDate,
            exchangeRate: $this->normalizeExchangeRate($draft->exchangeRate), isSplitPayment: $draft->isSplitPayment,
            rawXml: $draft->rawXml, xmlSha256Hex: $draft->xmlSha256Hex, confidenceScore: $draft->confidenceScore,
            lowConfidenceFields: array_values(array_unique($lowConf)),
            warnings: array_values(array_unique($warnings)),
            lines: $lines, modelIdentifier: $draft->modelIdentifier,
        );
    }

    /**
     * @param list<string> $lowConf
     * @param list<string> $warnings
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function reconcileDates(ExtractedCostInvoiceDraft $draft, array &$lowConf, array &$warnings): array
    {
        $issueDate = $this->normalizeIsoDate($draft->issueDate, true, 'issue_date', $lowConf);
        $rawSale = self::trimOrNull($draft->saleDate);
        $saleNorm = $rawSale !== null ? $this->normalizeIsoDate($rawSale, false, 'sale_date', $lowConf) : '';
        $saleDate = self::trimOrNull($saleNorm);
        $rawDue = self::trimOrNull($draft->paymentDueDate);
        $dueNorm = $rawDue !== null ? $this->normalizeIsoDate($rawDue, false, 'payment_due_date', $lowConf) : '';
        $dueDate = self::trimOrNull($dueNorm);
        if ($dueDate !== null && $dueDate < $issueDate) {
            $lowConf[] = 'issue_date';
            $lowConf[] = 'payment_due_date';
            $warnings[] = 'due_date_precedes_issue_date';
        }

        return [$issueDate, $saleDate, $dueDate];
    }

    /** @param list<string> $lowConf */
    private function flagMissingRequiredStrings(ExtractedCostInvoiceDraft $draft, array &$lowConf): void
    {
        if (trim($draft->invoiceNumber) === '') {
            $lowConf[] = 'invoice_number';
        }
        if (trim($draft->sellerName) === '') {
            $lowConf[] = 'seller_name';
        }
    }

    /**
     * @param list<array<string, mixed>> $rawLines
     * @param list<string>               $lowConf
     * @param list<string>               $warnings
     * @return array{0: list<array<string, mixed>>, 1: string, 2: string, 3: string}
     */
    private function reconcileLinesAndTotals(
        array $rawLines,
        string $currency,
        BigDecimal $headerNet,
        BigDecimal $headerVat,
        BigDecimal $headerGross,
        array &$lowConf,
        array &$warnings,
    ): array {
        if ($headerGross->isZero() && (!$headerNet->isZero() || !$headerVat->isZero())) {
            $headerGross = $headerNet->plus($headerVat);
        } elseif ($headerVat->isZero() && !$headerGross->isZero() && !$headerNet->isZero()) {
            $headerVat = $headerGross->minus($headerNet);
        }
        if ($rawLines === []) {
            return [
                $this->buildFallbackSummaryLine($headerNet, $headerVat, $headerGross, $currency),
                $this->fmt2($headerNet), $this->fmt2($headerVat), $this->fmt2($headerGross),
            ];
        }

        [$normalized, $sumNet, $sumVat, $sumGross] = [[], BigDecimal::zero(), BigDecimal::zero(), BigDecimal::zero()];
        foreach ($rawLines as $idx => $raw) {
            $line = $this->normalizeSingleLine($raw, $idx, $currency);
            $sumNet = $sumNet->plus(BigDecimal::of((string) $line['net_amount']));
            $sumVat = $sumVat->plus(BigDecimal::of((string) $line['tax_amount']));
            $sumGross = $sumGross->plus(BigDecimal::of((string) $line['gross_amount']));
            $normalized[] = $line;
        }
        if ($headerGross->isZero() && !$sumGross->isZero()) {
            return [$normalized, $this->fmt2($sumNet), $this->fmt2($sumVat), $this->fmt2($sumGross)];
        }
        if ($sumGross->minus($headerGross)->abs()->compareTo(BigDecimal::of('0.05')) > 0) {
            $lowConf[] = 'grand_total';
            $warnings[] = sprintf(
                'line_items_total_mismatch:lines=%s,header=%s',
                $this->fmt2($sumGross),
                $this->fmt2($headerGross)
            );
        }

        return [
            $normalized,
            $this->fmt2($headerNet->isZero() ? $sumNet : $headerNet),
            $this->fmt2($headerVat->isZero() ? $sumVat : $headerVat),
            $this->fmt2($headerGross),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function normalizeSingleLine(array $raw, int $idx, string $currency): array
    {
        $unit = trim((string) ($raw['unit'] ?? 'pcs')) ?: 'pcs';
        $qty = $this->parseDecimal((string) ($raw['quantity'] ?? '1'), '1');
        $unitPrice = $this->parseDecimal((string) ($raw['unit_price'] ?? '0'), '0');
        $net = $this->resolveLineNet($raw, $unit, $qty, $unitPrice);
        [$rateDec, $taxCode] = $this->parseTaxRate((string) ($raw['tax_percent'] ?? ($raw['tax_code'] ?? '')));
        [$vat, $gross] = $this->resolveLineVatAndGross($raw, $net, $rateDec);

        if ($unitPrice->isZero() && !$net->isZero() && !$qty->isZero() && $unit !== '%') {
            $unitPrice = $net->dividedBy($qty, 4, RoundingMode::HalfUp);
        }

        return [
            'group_name' => self::trimOrNull((string) ($raw['group_name'] ?? '')),
            'item_name' => mb_substr(trim((string) ($raw['item_name'] ?? 'Item')) ?: 'Item', 0, 512, 'UTF-8'),
            'sku' => self::trimOrNull((string) ($raw['sku'] ?? '')), 'unit' => mb_substr($unit, 0, 32, 'UTF-8'),
            'quantity' => $qty->toScale(4, RoundingMode::HalfUp)->__toString(),
            'unit_price' => $unitPrice->toScale(8, RoundingMode::HalfUp)->__toString(),
            'discount_percent' => $this->toMoney($raw['discount_percent'] ?? self::ZERO_2, 2)->__toString(),
            'discount_amount' => $this->toMoney($raw['discount_amount'] ?? self::ZERO_2, 2)->__toString(),
            'net_amount' => $this->fmt2($net),
            'tax_percent' => $rateDec->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_code' => $taxCode, 'tax_amount' => $this->fmt2($vat), 'gross_amount' => $this->fmt2($gross),
            'pkwiu' => self::trimOrNull((string) ($raw['pkwiu'] ?? '')),
            'gtu_code' => self::trimOrNull((string) ($raw['gtu_code'] ?? '')),
            'is_mpp_annex15' => !empty($raw['is_mpp_annex15']) ? 1 : 0,
            'calculation_basis' => 'net', 'currency' => $currency, 'sort_order' => ($idx + 1) * 10,
        ];
    }

    /** @param array<string, mixed> $raw */
    private function resolveLineNet(array $raw, string $unit, BigDecimal $qty, BigDecimal $unitPrice): BigDecimal
    {
        if (trim((string) ($raw['net_amount'] ?? '')) !== '') {
            return $this->toMoney($raw['net_amount'], 2);
        }

        return $unit === '%'
            ? $qty->multipliedBy($unitPrice)->dividedBy('100', 2, RoundingMode::HalfUp)
            : $qty->multipliedBy($unitPrice)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    private function resolveLineVatAndGross(array $raw, BigDecimal $net, BigDecimal $rateDec): array
    {
        $hasVat = trim((string) ($raw['tax_amount'] ?? '')) !== '';
        $hasGross = trim((string) ($raw['gross_amount'] ?? '')) !== '';
        if ($hasVat) {
            $vat = $this->toMoney($raw['tax_amount'], 2);

            return [$vat, $hasGross ? $this->toMoney($raw['gross_amount'], 2) : $net->plus($vat)];
        }
        if ($hasGross) {
            $gross = $this->toMoney($raw['gross_amount'], 2);

            return [$gross->minus($net), $gross];
        }
        $vat = $net->multipliedBy($rateDec)->dividedBy('100', 2, RoundingMode::HalfUp);

        return [$vat, $net->plus($vat)];
    }

    /** @return list<array<string, mixed>> */
    private function buildFallbackSummaryLine(BigDecimal $net, BigDecimal $vat, BigDecimal $gross, string $curr): array
    {
        if ($gross->isZero() && $net->isZero()) {
            return [];
        }
        $rate = (!$net->isZero() && !$vat->isZero())
            ? $vat->multipliedBy('100')->dividedBy($net, 0, RoundingMode::HalfUp)->__toString()
            : '0';

        return [[
            'group_name' => null, 'item_name' => 'Purchase Invoice Summary', 'sku' => null,
            'unit' => 'pcs', 'quantity' => '1.0000',
            'unit_price' => $net->toScale(8, RoundingMode::HalfUp)->__toString(),
            'discount_percent' => self::ZERO_2, 'discount_amount' => self::ZERO_2,
            'net_amount' => $this->fmt2($net),
            'tax_percent' => BigDecimal::of($rate)->toScale(2, RoundingMode::HalfUp)->__toString(),
            'tax_code' => $rate . '%', 'tax_amount' => $this->fmt2($vat),
            'gross_amount' => $this->fmt2($gross), 'calculation_basis' => 'net',
            'currency' => $curr, 'sort_order' => 10,
        ]];
    }

    /** @return array{0: BigDecimal, 1: string} */
    private function parseTaxRate(string $rawRate): array
    {
        $clean = strtoupper(trim($rawRate));
        if ($clean === '' || in_array($clean, ['ZW', 'NP', 'NP I', 'NP II', 'OO', 'EXEMPT', 'RC'], true)) {
            return [BigDecimal::zero(), $clean !== '' ? $clean : '0%'];
        }
        if (preg_match('/(\d+(?:[.,]\d{1,2})?)/', $clean, $m) === 1) {
            $dec = BigDecimal::of(str_replace(',', '.', $m[1]));

            return [$dec, rtrim(rtrim($dec->toScale(2, RoundingMode::HalfUp)->__toString(), '0'), '.') . '%'];
        }

        return [BigDecimal::zero(), mb_substr($clean, 0, 16, 'UTF-8')];
    }

    /**
     * @param list<string> $lowConf
     * @return array{0: string, 1: string}
     */
    private function normalizeTaxIdAndCountry(string $rawTaxId, ?string $rawCountry, array &$lowConf): array
    {
        $country = strtoupper((string) preg_replace('/[^A-Za-z]/', '', (string) $rawCountry));
        $compact = strtoupper((string) preg_replace('/[^A-Za-z\d]/', '', $rawTaxId));
        if ($compact === '') {
            $lowConf[] = 'seller_nip';

            return ['', substr($country, 0, 2)];
        }
        if (preg_match('/^([A-Z]{2})([\dA-Z]{5,14})$/', $compact, $m) === 1) {
            $resCountry = $country !== '' ? $country : $m[1];
            $normId = ($m[1] === 'PL' && preg_match('/^\d{10}$/', $m[2]) === 1) ? $m[2] : $compact;

            return [$normId, substr($resCountry, 0, 2)];
        }
        if ($country === '' && preg_match('/^\d{10}$/', $compact) === 1) {
            $country = 'PL';
        }

        return [$compact, substr($country, 0, 2)];
    }

    /** @param list<string> $lowConf */
    private function normalizeIban(?string $rawIban, string $country, array &$lowConf): ?string
    {
        $normalized = IbanValidator::normalize((string) $rawIban, $country !== '' ? $country : null);
        if ($normalized === '') {
            return null;
        }
        if (!IbanValidator::isValid($normalized)) {
            $lowConf[] = 'seller_iban';
        }

        return mb_substr($normalized, 0, 48, 'UTF-8');
    }

    /** @param list<string> $lowConf */
    private function normalizeCurrency(string $raw, string $fallback, array &$lowConf): string
    {
        $ascii = str_replace(["\u{0141}", "\u{0142}"], 'L', mb_strtoupper(trim($raw), 'UTF-8'));
        if (isset(self::CURRENCY_SYMBOLS[$ascii])) {
            return self::CURRENCY_SYMBOLS[$ascii];
        }
        if (preg_match('/^[A-Z]{3}$/', $ascii) === 1) {
            return $ascii;
        }
        $lowConf[] = 'currency';
        $fb = strtoupper(trim($fallback));

        return preg_match('/^[A-Z]{3}$/', $fb) === 1 ? $fb : '';
    }

    /** @param list<string> $lowConf */
    private function normalizeIsoDate(string $raw, bool $fallbackToday, string $field, array &$lowConf): string
    {
        $t = trim($raw);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $t, $i) === 1) {
            if (checkdate((int) $i[2], (int) $i[3], (int) $i[1])) {
                return "{$i[1]}-{$i[2]}-{$i[3]}";
            }
        } elseif (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/', $t, $d) === 1) {
            if (checkdate((int) $d[2], (int) $d[1], (int) $d[3])) {
                return sprintf('%04d-%02d-%02d', (int) $d[3], (int) $d[2], (int) $d[1]);
            }
        }
        $lowConf[] = $field;

        return $fallbackToday ? date('Y-m-d') : '';
    }

    private function normalizeKind(string $raw): string
    {
        $u = strtoupper(trim($raw));

        return in_array($u, ['VAT', 'ZAL', 'ROZ', 'UPR', 'KOR', 'KOR_ZAL', 'KOR_ROZ'], true) ? $u : 'VAT';
    }

    private function normalizeExchangeRate(string $raw): string
    {
        $dec = $this->parseDecimal($raw, '1');

        return ($dec->isNegativeOrZero() ? BigDecimal::one() : $dec)->toScale(6, RoundingMode::HalfUp)->__toString();
    }

    private function toMoney(mixed $raw, int $scale): BigDecimal
    {
        return $this->parseDecimal(is_scalar($raw) ? (string) $raw : '0', '0')->toScale($scale, RoundingMode::HalfUp);
    }

    private function parseDecimal(string $raw, string $default): BigDecimal
    {
        $clean = trim((string) preg_replace('/[^\d.,+-]/', '', $raw));
        if (str_contains($clean, ',') && str_contains($clean, '.')) {
            $clean = strrpos($clean, ',') > strrpos($clean, '.')
                ? str_replace(['.', ','], ['', '.'], $clean)
                : str_replace(',', '', $clean);
        } elseif (str_contains($clean, ',')) {
            $clean = str_replace(',', '.', $clean);
        }

        return ($clean !== '' && is_numeric($clean)) ? BigDecimal::of($clean) : BigDecimal::of($default);
    }

    private function fmt2(BigDecimal $val): string
    {
        return $val->toScale(2, RoundingMode::HalfUp)->__toString();
    }

    private static function trimOrNull(?string $val): ?string
    {
        $t = $val !== null ? trim($val) : '';

        return $t !== '' ? $t : null;
    }
}
