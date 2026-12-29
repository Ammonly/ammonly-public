<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Domain\Validation\TaxIdentifierValidator;
use Locale;

/**
 * Validates FA(3) v1-0E `Podmiot3` entries (Recipient `Rola=2`, Payer `Rola=5`, and other third parties).
 */
final readonly class Fa3ThirdPartyValidator
{
    /**
     * @param array<int|string, mixed> $entries
     * @param list<string>             $errors
     */
    public function validate(array $entries, array &$errors): void
    {
        foreach ($entries as $idx => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $this->validateSingleEntry($entry, (int) $idx + 1, $errors);
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string>         $errors
     */
    private function validateSingleEntry(array $entry, int $position, array &$errors): void
    {
        $role = (int) ($entry['role'] ?? 0);
        $label = match ($role) {
            2 => 'Recipient (Podmiot3, Rola=2)',
            5 => 'Payer (Podmiot3, Rola=5)',
            default => sprintf('Third party #%d (Podmiot3)', $position),
        };
        if (trim((string) ($entry['name'] ?? '')) === '') {
            $errors[] = sprintf('missing_third_party_name: %s requires legal name.', $label);
        }
        $country = strtoupper(trim((string) ($entry['country_code'] ?? '')));
        if ($country !== '' && !$this->isValidIsoCountryCode($country)) {
            $errors[] = sprintf('invalid_third_party_country: %s uses invalid country code "%s".', $label, $country);
        }
        $this->validateTaxIdentification($entry, $country, $label, $errors);
        if (trim((string) ($entry['address_line_1'] ?? '')) === '') {
            $errors[] = sprintf('missing_third_party_address: %s requires address_line_1.', $label);
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @param list<string>         $errors
     */
    private function validateTaxIdentification(array $entry, string $country, string $label, array &$errors): void
    {
        $internalId = self::normalizeInternalId((string) ($entry['internal_id'] ?? ''));
        if ($internalId !== '') {
            if (!self::isValidInternalId($internalId)) {
                $errors[] = sprintf(
                    'invalid_third_party_internal_id: %s requires IDWew in NIP-5digits format with a valid Polish NIP.',
                    $label
                );
            }

            return;
        }
        $nip = self::normalizeNip((string) ($entry['nip'] ?? ''));
        $hasEuVat = trim((string) ($entry['eu_vat_id'] ?? '')) !== ''
            && trim((string) ($entry['eu_code'] ?? '')) !== '';
        $hasAltId = $hasEuVat
            || trim((string) ($entry['eu_vat_id'] ?? '')) !== ''
            || trim((string) ($entry['foreign_tax_id'] ?? '')) !== ''
            || !empty($entry['no_tax_id']);
        $isDomestic = $country === '' || $country === 'PL';
        $emitsDomesticNip = $isDomestic && !$hasEuVat && ($nip !== '' || !$hasAltId);
        if ($emitsDomesticNip && !TaxIdentifierValidator::isValidPolishNip($nip)) {
            $errors[] = sprintf('invalid_third_party_nip: %s requires a valid 10-digit Polish NIP.', $label);
        }
    }

    private static function normalizeInternalId(string $internalId): string
    {
        $clean = strtoupper(trim($internalId));
        if (str_starts_with($clean, 'PL')) {
            $clean = trim(substr($clean, 2));
        }

        return $clean;
    }

    private static function isValidInternalId(string $internalId): bool
    {
        if (preg_match('/^(\d{10})-\d{5}$/', $internalId, $matches) !== 1) {
            return false;
        }

        return TaxIdentifierValidator::isValidPolishNip($matches[1]);
    }

    private function isValidIsoCountryCode(string $code): bool
    {
        if (preg_match('/^[A-Z]{2}$/', $code) !== 1 || $code === 'XX') {
            return false;
        }
        $display = Locale::getDisplayRegion('-' . $code, 'en');

        return $display !== '' && strcasecmp($display, $code) !== 0 && stripos($display, 'unknown') === false;
    }

    private static function normalizeNip(string $nip): string
    {
        $clean = strtoupper(trim($nip));
        if (str_starts_with($clean, 'PL')) {
            $clean = substr($clean, 2);
        }

        return (string) preg_replace('/[\s\-]/', '', $clean);
    }
}
