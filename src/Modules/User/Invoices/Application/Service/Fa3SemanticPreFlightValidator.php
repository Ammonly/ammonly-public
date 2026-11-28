<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\User\Invoices\Domain\Enum\BuyerEntityType;
use App\Modules\User\Invoices\Domain\Enum\InvoiceKind;
use App\Modules\User\Invoices\Domain\Exception\InvoiceDomainException;

/**
 * Validates statutory Polish VAT Act and KSeF FA(3) semantic invariants prior to approval or XML emission.
 */
final readonly class Fa3SemanticPreFlightValidator
{
    private const float SIMPLIFIED_LIMIT_PLN = 450.00;
    private const float SIMPLIFIED_LIMIT_EUR = 100.00;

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

        $this->validateHeaderDatesAndNumber($invoice, $errors);
        $this->validateParties($invoice, $buyerType, $kind, $errors);
        $this->validateKindSpecificRules($invoice, $lines, $kind, $errors);
        $this->validateTaxExemption($invoice, $errors);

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
    private function validateHeaderDatesAndNumber(array $invoice, array &$errors): void
    {
        if (trim((string) ($invoice['invoice_number'] ?? '')) === '') {
            $errors[] = 'missing_invoice_number: Invoice number (P_2) is required.';
        }
        $issueDate = trim((string) ($invoice['issue_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $issueDate)) {
            $errors[] = 'invalid_issue_date: Issue date (P_1) must match YYYY-MM-DD.';
        }
        $currency = strtoupper(trim((string) ($invoice['currency'] ?? 'PLN')));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $errors[] = 'invalid_currency: Currency code (KodWaluty) must be a 3-letter ISO-4217 code.';
        }
        if ($currency !== 'PLN' && (float) ($invoice['exchange_rate'] ?? 0) <= 0.0) {
            $errors[] = 'missing_exchange_rate: Foreign currency invoices require a positive NBP exchange rate.';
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

        $buyer = $this->extractJsonOrArray($invoice['buyer_snapshot_json'] ?? ($invoice['buyer'] ?? []));
        $buyerNip = $this->normalizeNip((string) ($buyer['nip'] ?? ''));
        $buyerCountry = strtoupper(trim((string) ($buyer['country_code'] ?? 'PL')));

        if ($buyerType === BuyerEntityType::Company && $buyerCountry === 'PL' && !$this->isValidPolishNip($buyerNip)) {
            $errors[] = 'invalid_buyer_nip: Domestic B2B company invoice requires a valid 10-digit buyer NIP.';
        }
        if ($kind->isSimplified() && !$this->isValidPolishNip($buyerNip)) {
            $errors[] = 'simplified_requires_buyer_nip: Simplified invoice (UPR) requires buyer NIP.';
        }
        if (!$kind->isSimplified() && trim((string) ($buyer['name'] ?? '')) === '') {
            $errors[] = 'missing_buyer_name: Buyer name (Podmiot2/Nazwa) is required for full and named invoices.';
        }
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
            $this->validateCorrectionRequirements($invoice, $errors);
        }
        if ($kind === InvoiceKind::Advance && $lines === [] && empty($invoice['advance_order_lines'])) {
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
    private function validateCorrectionRequirements(array $invoice, array &$errors): void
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
    }

    /**
     * @param array<string, mixed> $invoice
     * @param list<string>         $errors
     */
    private function validateSimplifiedThreshold(array $invoice, array &$errors): void
    {
        $gross = abs((float) ($invoice['grand_total'] ?? 0.0));
        $currency = strtoupper(trim((string) ($invoice['currency'] ?? 'PLN')));
        $rate = (float) ($invoice['exchange_rate'] ?? 1.0);
        if ($currency !== 'PLN' && $rate <= 0.0) {
            $errors[] = 'invalid_exchange_rate: Foreign-currency invoices require a positive exchange rate.';

            return;
        }
        $grossPln = $currency === 'PLN' ? $gross : ($gross * $rate);

        if ($currency === 'EUR' && $gross > self::SIMPLIFIED_LIMIT_EUR) {
            $errors[] = 'simplified_limit_exceeded: Simplified invoice (UPR) cannot exceed 100.00 EUR.';
        } elseif ($grossPln > self::SIMPLIFIED_LIMIT_PLN) {
            $errors[] = 'simplified_limit_exceeded: Simplified invoice (UPR) cannot exceed 450.00 PLN.';
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @param list<string>         $errors
     */
    private function validateTaxExemption(array $invoice, array &$errors): void
    {
        $isExempt = (int) ($invoice['is_tax_exempt_p19'] ?? 0) === 1;
        $legalBasis = trim((string) ($invoice['tax_exemption_legal_basis'] ?? ''));
        if ($isExempt && $legalBasis === '') {
            $errors[] = 'missing_exemption_basis: VAT-exempt invoices (P_19=1) require legal basis text.';
        }
    }

    public function isValidPolishNip(string $rawNip): bool
    {
        $nip = $this->normalizeNip($rawNip);
        if (!preg_match('/^\d{10}$/', $nip)) {
            return false;
        }
        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $nip[$i]) * $weights[$i];
        }
        $checksum = $sum % 11;

        return $checksum !== 10 && $checksum === (int) $nip[9];
    }

    private function normalizeNip(string $nip): string
    {
        $clean = strtoupper(trim($nip));
        if (str_starts_with($clean, 'PL')) {
            $clean = substr($clean, 2);
        }

        return (string) preg_replace('/[\s\-]/', '', $clean);
    }

    /**
     * @return array<int|string, mixed>
     */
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
