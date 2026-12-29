<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\BuyerEntityType;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\MarginProcedure;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Domain\Service\Fa3TaxCodeNormalizer;
use App\Shared\Domain\Validation\TaxIdentifierValidator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Validates statutory Polish VAT Act and KSeF FA(3) v1-0E semantic invariants prior to approval or XML emission.
 */
final readonly class Fa3SemanticPreFlightValidator
{
    private const string SIMPLIFIED_LIMIT_PLN = '450.00';
    private const string SIMPLIFIED_LIMIT_EUR = '100.00';
    private const array ZERO_PERCENT_BUCKETS = ['0_kr', '0_wdt', '0_ex', 'zw', 'np_i', 'np_ii', 'oo'];

    /**
     * Returns an empty list when valid, or a list of human-readable semantic error codes/messages.
     *
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     * @return list<string>
     */
    public function validate(array $invoice, array $lines): array
    {
        $errors = [];
        $kind = InvoiceKind::tryFrom((string) ($invoice['invoice_kind'] ?? 'VAT')) ?? InvoiceKind::Vat;
        $buyerType = BuyerEntityType::tryFrom((string) ($invoice['buyer_entity_type'] ?? 'company'))
            ?? BuyerEntityType::Company;

        $this->validateHeaderDatesAndCurrency($invoice, $errors);
        $this->validateParties($invoice, $buyerType, $kind, $errors);
        $this->validateKindSpecificRules($invoice, $lines, $kind, $errors);
        $this->validateLinesAndTaxConsistency($invoice, $lines, $errors);
        $this->validateAdditionalDescriptions($invoice, $errors);

        return $errors;
    }

    /**
     * Asserts that an invoice passes all pre-flight semantic checks, throwing InvoiceDomainException otherwise.
     *
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     */
    public function assertValid(array $invoice, array $lines): void
    {
        $violations = $this->validate($invoice, $lines);
        if ($violations !== []) {
            throw InvoiceDomainException::validationFailed($violations);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @param list<string>         $errors
     */
    private function validateHeaderDatesAndCurrency(array $invoice, array &$errors): void
    {
        if (trim((string) ($invoice['invoice_number'] ?? '')) === '') {
            $errors[] = 'missing_invoice_number: Invoice number (P_2) is required.';
        }
        $issueDate = trim((string) ($invoice['issue_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $issueDate) !== 1) {
            $errors[] = 'invalid_issue_date: Issue date (P_1) must match YYYY-MM-DD.';
        }
        $currency = strtoupper(trim((string) ($invoice['currency'] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            $errors[] = 'invalid_currency: Currency code (KodWaluty) must be a 3-letter ISO-4217 code.';
            return;
        }
        $seller = $this->extractJsonOrArray($invoice['seller_snapshot_json'] ?? ($invoice['seller'] ?? []));
        $rawBase = (string) ($invoice['base_currency'] ?? $seller['base_currency'] ?? '');
        $baseCurr = strtoupper(trim($rawBase !== '' ? $rawBase : DefaultCurrencyResolver::resolveBootstrapDefault()));
        if ($baseCurr !== '' && $currency !== $baseCurr) {
            $rawRate = trim((string) ($invoice['exchange_rate'] ?? '0'));
            if (!is_numeric($rawRate) || BigDecimal::of($rawRate)->isLessThanOrEqualTo(BigDecimal::zero())) {
                $errors[] = 'missing_exchange_rate: Foreign currency invoices require a positive exchange rate.';
            } elseif (
                BigDecimal::of($rawRate)->isEqualTo(BigDecimal::one())
                && trim((string) ($invoice['currency_rate_date'] ?? '')) === ''
                && trim((string) ($invoice['currency_table_no'] ?? '')) === ''
            ) {
                $errors[] = 'fx_rate_unavailable: Foreign-currency invoices require a confirmed rate date.';
            }
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @param list<string>         $errors
     */
    private function validateParties(
        array $invoice,
        BuyerEntityType $buyerType,
        InvoiceKind $kind,
        array &$errors,
    ): void {
        $seller = $this->extractJsonOrArray($invoice['seller_snapshot_json'] ?? ($invoice['seller'] ?? []));
        $sellerNip = $this->normalizeNip((string) ($seller['nip'] ?? ''));
        if (!$this->isValidPolishNip($sellerNip)) {
            $errors[] = 'invalid_seller_nip: Seller (Podmiot1) requires a valid 10-digit Polish NIP.';
        }
        if (trim((string) ($seller['name'] ?? '')) === '') {
            $errors[] = 'missing_seller_name: Seller legal name (Podmiot1/Nazwa) is required.';
        }
        if (
            trim((string) ($seller['address_line_1'] ?? '')) === ''
            || preg_match('/^[A-Z]{2}$/', strtoupper(trim((string) ($seller['country_code'] ?? 'PL')))) !== 1
        ) {
            $errors[] = 'missing_seller_address: Seller address (Podmiot1/Adres) is required.';
        }

        $buyer = $this->extractJsonOrArray($invoice['buyer_snapshot_json'] ?? ($invoice['buyer'] ?? []));
        $buyerNip = $this->normalizeNip((string) ($buyer['nip'] ?? ''));
        $buyerCountry = strtoupper(trim((string) ($buyer['country_code'] ?? '')));
        $hasForeignId = trim((string) ($buyer['eu_vat_id'] ?? '')) !== ''
            || trim((string) ($buyer['foreign_tax_id'] ?? '')) !== ''
            || !empty($buyer['no_tax_id']);

        if (
            $buyerType === BuyerEntityType::Company
            && ($buyerCountry === '' || $buyerCountry === 'PL')
            && !$hasForeignId
            && !$this->isValidPolishNip($buyerNip)
        ) {
            $errors[] = 'invalid_buyer_nip: Domestic B2B company invoice requires a valid 10-digit buyer NIP.';
        }
        if ($kind->isSimplified() && !$this->isValidPolishNip($buyerNip)) {
            $errors[] = 'simplified_requires_buyer_nip: Simplified invoice (UPR) requires buyer NIP.';
        }
        if (!$kind->isSimplified() && trim((string) ($buyer['name'] ?? '')) === '') {
            $errors[] = 'missing_buyer_name: Buyer name (Podmiot2/Nazwa) is required for full and named invoices.';
        }
        $thirdParties = $this->extractJsonOrArray($invoice['third_parties_json'] ?? ($invoice['third_parties'] ?? []));
        (new Fa3ThirdPartyValidator())->validate($thirdParties, $errors);
    }

    /**
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     * @param list<string>               $errors
     */
    private function validateKindSpecificRules(
        array $invoice,
        array $lines,
        InvoiceKind $kind,
        array &$errors,
    ): void {
        if (!$kind->isAdvance() && !$kind->isSimplified() && $lines === []) {
            $errors[] = 'empty_invoice_lines: Standard, settlement, and correction invoices require line items.';
        }
        if ($kind->isCorrection()) {
            $this->validateCorrectionRequirements($invoice, $kind, $errors);
        }
        if (
            $kind === InvoiceKind::Advance
            && $lines === []
            && empty($invoice['advance_order_lines'])
            && $this->extractJsonOrArray($invoice['advance_order_snapshot_json'] ?? []) === []
        ) {
            $errors[] = 'missing_advance_order_lines: Advance invoice (ZAL) requires order specification lines.';
        }
        if ($kind->isSimplified()) {
            $this->validateSimplifiedThreshold($invoice, $errors);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @param list<string>         $errors
     */
    private function validateCorrectionRequirements(array $invoice, InvoiceKind $kind, array &$errors): void
    {
        if (trim((string) ($invoice['correction_reason'] ?? '')) === '') {
            $errors[] = 'missing_correction_reason: Correction invoices require PrzyczynaKorekty.';
        }
        $corrected = $this->extractJsonOrArray(
            $invoice['corrected_invoices_json'] ?? ($invoice['corrected_invoices'] ?? [])
        );
        if ($corrected === []) {
            $errors[] = 'missing_corrected_reference: Correction invoices require DaneFaKorygowanej metadata.';
        }
        if (
            $kind->requiresP15Zk()
            && trim((string) ($invoice['amount_before_correction_p15zk'] ?? '')) === ''
        ) {
            $errors[] = 'missing_p15zk: Advance and settlement corrections require P_15ZK (amount before correction).';
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @param list<string>         $errors
     */
    private function validateSimplifiedThreshold(array $invoice, array &$errors): void
    {
        $rawGross = (string) ($invoice['grand_total'] ?? '0.00');
        $gross = is_numeric($rawGross) ? BigDecimal::of($rawGross)->abs() : BigDecimal::zero();
        $currency = strtoupper(trim((string) ($invoice['currency'] ?? 'PLN')));
        $rawRate = (string) ($invoice['exchange_rate'] ?? '1.000000');
        $rate = is_numeric($rawRate) ? BigDecimal::of($rawRate) : BigDecimal::zero();

        if ($currency !== 'PLN' && $rate->isLessThanOrEqualTo(BigDecimal::zero())) {
            $errors[] = 'invalid_exchange_rate: Foreign-currency invoices require a positive exchange rate.';
            return;
        }
        $grossPln = $currency === 'PLN'
            ? $gross
            : $gross->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp);

        if ($currency === 'EUR' && $gross->isGreaterThan(BigDecimal::of(self::SIMPLIFIED_LIMIT_EUR))) {
            $errors[] = 'simplified_limit_exceeded: Simplified invoice (UPR) cannot exceed 100.00 EUR.';
        } elseif ($grossPln->isGreaterThan(BigDecimal::of(self::SIMPLIFIED_LIMIT_PLN))) {
            $errors[] = 'simplified_limit_exceeded: Simplified invoice (UPR) cannot exceed 450.00 PLN.';
        }
    }

    /**
     * @param array<string, mixed>       $invoice
     * @param list<array<string, mixed>> $lines
     * @param list<string>               $errors
     */
    private function validateLinesAndTaxConsistency(array $invoice, array $lines, array &$errors): void
    {
        $margin = MarginProcedure::tryFrom((string) ($invoice['margin_procedure'] ?? 'none')) ?? MarginProcedure::None;
        $hasExemptLine = false;

        foreach ($lines as $idx => $line) {
            if ($this->validateSingleLineTaxConsistency($idx + 1, $line, $margin, $errors)) {
                $hasExemptLine = true;
            }
        }

        $isExemptFlag = ((int) ($invoice['is_tax_exempt_p19'] ?? 0)) === 1;
        $legalBasis = trim((string) ($invoice['tax_exemption_legal_basis'] ?? $invoice['legal_exemption_note'] ?? ''));
        if ($hasExemptLine && !$isExemptFlag) {
            $errors[] = 'missing_exemption_flag: Invoices with VAT-exempt ("zw") lines require is_tax_exempt_p19 = 1.';
        }
        if (($isExemptFlag || $hasExemptLine) && $legalBasis === '') {
            $errors[] = 'missing_exemption_basis: VAT-exempt invoices (P_19=1) require legal basis text.';
        }
    }

    /**
     * @param array<string, mixed> $line
     * @param list<string>         $errors
     */
    private function validateSingleLineTaxConsistency(
        int $lineNo,
        array $line,
        MarginProcedure $margin,
        array &$errors,
    ): bool {
        if (mb_strlen((string) ($line['item_name'] ?? ''), 'UTF-8') > 512) {
            $errors[] = sprintf('line_name_too_long: Line #%d name exceeds 512 characters.', $lineNo);
        }
        $isLineMargin = !empty($line['is_margin_line']) || ($margin->isMarginActive() && empty($line['oss_vat_rate']));
        $rawCode = trim((string) ($line['einvoice_rate_code'] ?? $line['tax_code'] ?? ''));
        if ($isLineMargin || !empty($line['oss_vat_rate']) || $rawCode === '') {
            return false;
        }
        try {
            $fa3Code = Fa3TaxCodeNormalizer::toFa3RateCode($rawCode);
            $bucket = Fa3TaxCodeNormalizer::toBucketGroup($rawCode);
        } catch (InvoiceDomainException) {
            $errors[] = sprintf(
                'unsupported_fa3_tax_code: Line #%d uses unsupported tax code "%s".',
                $lineNo,
                $rawCode
            );

            return false;
        }
        $this->checkLinePercentageMatchesCode($lineNo, $line, $fa3Code, $bucket, $errors);

        return $fa3Code === 'zw';
    }

    /**
     * @param array<string, mixed> $line
     * @param list<string>         $errors
     */
    private function checkLinePercentageMatchesCode(
        int $lineNo,
        array $line,
        string $fa3Code,
        string $bucket,
        array &$errors,
    ): void {
        $rawPct = trim((string) ($line['tax_percent'] ?? ''));
        $isZeroBucket = in_array($bucket, self::ZERO_PERCENT_BUCKETS, true);
        if ($rawPct === '') {
            if (!$isZeroBucket) {
                $errors[] = sprintf(
                    'missing_tax_percent: Line #%d tax code "%s" requires tax_percent.',
                    $lineNo,
                    $fa3Code
                );
            }

            return;
        }
        if (!is_numeric($rawPct)) {
            $errors[] = sprintf('invalid_tax_percent: Line #%d tax_percent must be numeric.', $lineNo);

            return;
        }
        $pct = BigDecimal::of($rawPct);
        if ($isZeroBucket && !$pct->isZero()) {
            $errors[] = sprintf(
                'tax_rate_mismatch: Line #%d tax code "%s" requires 0%% tax_percent.',
                $lineNo,
                $fa3Code
            );
        } elseif (!$isZeroBucket && !$pct->isEqualTo(BigDecimal::of($fa3Code))) {
            $errors[] = sprintf(
                'tax_rate_mismatch: Line #%d tax code "%s" conflicts with %s%%.',
                $lineNo,
                $fa3Code,
                $pct
            );
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @param list<string>         $errors
     */
    private function validateAdditionalDescriptions(array $invoice, array &$errors): void
    {
        $entries = $this->extractJsonOrArray($invoice['additional_descriptions_json'] ?? []);
        foreach ($entries as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $key = (string) ($entry['key'] ?? '');
            $val = (string) ($entry['value'] ?? '');
            if (mb_strlen($key, 'UTF-8') > 256 || mb_strlen($val, 'UTF-8') > 256) {
                $errors[] = sprintf('description_too_long: DodatkowyOpis #%d exceeds 256 characters.', $idx + 1);
            }
            if (preg_match('/[\x{1F000}-\x{1FFFF}]/u', $key . $val) === 1) {
                $errors[] = sprintf(
                    'description_emoji_forbidden: Additional description #%d contains unsupported emoji.',
                    $idx + 1
                );
            }
        }
    }

    public function isValidPolishNip(string $rawNip): bool
    {
        return TaxIdentifierValidator::isValidPolishNip($rawNip);
    }

    private function normalizeNip(string $nip): string
    {
        $clean = strtoupper(trim($nip));
        if (str_starts_with($clean, 'PL')) {
            $clean = substr($clean, 2);
        }

        return (string) preg_replace('/[\s\-]/', '', $clean);
    }

    /** @return array<int|string, mixed> */
    private function extractJsonOrArray(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
