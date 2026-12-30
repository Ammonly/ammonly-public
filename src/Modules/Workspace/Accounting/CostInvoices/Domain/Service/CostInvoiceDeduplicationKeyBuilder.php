<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Domain\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Builds canonical, collision-resistant business deduplication keys for `#72 cost_invoices`
 * aligned with the KSeF 2.0 uniqueness tuple (`Seller Tax ID | Invoice Kind | Invoice Number`).
 */
final readonly class CostInvoiceDeduplicationKeyBuilder
{
    private const array PLACEHOLDER_TAX_IDS = ['', 'UNKNOWN', 'NONE', 'BRAK', '0000000000'];
    private const array PLACEHOLDER_NUMBER_PREFIXES = ['DRAFT-', 'DRAFT-IMPORT', 'OFFLINE-QR-', '[AUTO]'];

    /**
     * Normalizes Polish NIP (stripping optional `PL` prefix so KSeF and PDF representations match)
     * and foreign EU/non-EU VAT identifiers into a compact uppercase token.
     */
    public static function normalizeSellerTaxId(string $rawTaxId): string
    {
        $compact = strtoupper((string) preg_replace('/[^A-Za-z\d]/', '', $rawTaxId));
        if (in_array($compact, self::PLACEHOLDER_TAX_IDS, true)) {
            return '';
        }
        if (preg_match('/^PL(\d{10})$/', $compact, $matches) === 1) {
            return $matches[1];
        }

        return $compact;
    }

    /**
     * Normalizes an invoice number (uppercases, trims, and strips spaces around `/`, `-`, `_`).
     */
    public static function normalizeInvoiceNumber(string $rawNumber): string
    {
        $upper = mb_strtoupper(trim($rawNumber), 'UTF-8');
        if ($upper === '') {
            return '';
        }
        foreach (self::PLACEHOLDER_NUMBER_PREFIXES as $prefix) {
            if ($upper === $prefix || str_starts_with($upper, $prefix)) {
                return '';
            }
        }
        $collapsed = preg_replace('/\s+/', ' ', $upper) ?? $upper;

        return preg_replace('/\s*([\/\-_])\s*/', '$1', $collapsed) ?? $collapsed;
    }

    /**
     * Normalizes a supplier name for receipt fallback matching when no Tax ID is printed.
     */
    public static function normalizeSellerName(string $rawName): string
    {
        $upper = mb_strtoupper(trim($rawName), 'UTF-8');
        $clean = preg_replace('/[^\p{L}\p{N}]+/u', '', $upper) ?? '';

        return mb_substr($clean, 0, 64, 'UTF-8');
    }

    /**
     * Computes the canonical `dedup_business_key` (`<= 191` chars) or returns `null` for incomplete stubs.
     */
    public static function buildBusinessKey(
        string $sellerTaxId,
        string $invoiceNumber,
        string $invoiceKind = 'VAT',
        string $sellerName = '',
        string $issueDate = '',
        string $grandTotal = '',
    ): ?string {
        $normNo = self::normalizeInvoiceNumber($invoiceNumber);
        if ($normNo === '') {
            return null;
        }
        $normKind = strtoupper(trim($invoiceKind)) ?: 'VAT';
        $normTax = self::normalizeSellerTaxId($sellerTaxId);
        if ($normTax !== '') {
            return self::clampKey(sprintf('TAX:%s|%s|%s', $normTax, $normKind, $normNo));
        }

        $normName = self::normalizeSellerName($sellerName);
        $cleanDate = substr(trim($issueDate), 0, 10);
        $normGross = number_format((float) $grandTotal, 2, '.', '');

        return ($normName !== '' && $cleanDate !== '')
            ? self::clampKey(sprintf('NAME:%s|%s|%s|%s', $normName, $cleanDate, $normGross, $normNo))
            : null;
    }

    private static function clampKey(string $rawKey): string
    {
        if (strlen($rawKey) <= 185) {
            return $rawKey;
        }

        return substr($rawKey, 0, 140) . '|H:' . substr(hash('sha256', $rawKey), 0, 32);
    }
}
