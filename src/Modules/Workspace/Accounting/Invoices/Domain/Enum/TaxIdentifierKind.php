<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Domain\Enum;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Polymorphic counterparty tax identifier classification mapped to FA(3) Podmiot2 / Podmiot3 XSD CHOICE branches.
 */
enum TaxIdentifierKind: string
{
    case Nip = 'nip';
    case EuVat = 'eu_vat';
    case Other = 'other';
    case InternalId = 'internal_id';
    case None = 'none';

    public function requiresTaxIdValue(): bool
    {
        return $this !== self::None;
    }

    public static function inferFromRaw(?string $explicitKind, string $rawTaxId, string $countryCode): self
    {
        $resolved = $explicitKind !== null && trim($explicitKind) !== ''
            ? self::tryFrom(strtolower(trim($explicitKind)))
            : null;
        if ($resolved !== null) {
            return $resolved;
        }

        $clean = strtoupper(trim($rawTaxId));
        if ($clean === '') {
            return self::None;
        }

        $upperCountry = strtoupper(trim($countryCode));
        $digitsOnly = (string) preg_replace('/[\s\-]/', '', $clean);
        if (str_starts_with($digitsOnly, 'PL')) {
            $digitsOnly = substr($digitsOnly, 2);
        }
        $euCodes = [
            'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES', 'FI', 'FR', 'HR',
            'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT', 'NL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI',
        ];

        $isPolishCountry = $upperCountry === '' || $upperCountry === 'PL';

        return match (true) {
            preg_match('/^\d{10}-\d{5}$/', $clean) === 1 => self::InternalId,
            $isPolishCountry && preg_match('/^\d{10}$/', $digitsOnly) === 1 => self::Nip,
            in_array($upperCountry, $euCodes, true) || in_array(substr($clean, 0, 2), $euCodes, true) => self::EuVat,
            default => self::Other,
        };
    }
}
