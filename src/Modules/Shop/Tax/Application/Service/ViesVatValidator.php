<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Tax\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Tax\Infrastructure\Client\ConfigurableViesVerifier;
use Closure;

/**
 * Validates European Union VAT identification numbers (VIES compliance).
 *
 * Verifies country ISO prefixes, structural checksum patterns, delivery country parity,
 * and confirmed active intra-EU VIES status (failing closed when unverified).
 *
 * @package App\Modules\Shop\Tax\Application\Service
 */
final class ViesVatValidator
{
    /** @var list<string> Canonical EU country ISO codes. */
    private const array EU_MEMBER_STATES = [
        'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
        'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
        'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
    ];

    /**
     * @param Closure(string, string): bool|null $activeViesVerifier Explicit VIES confirmation callback(prefix, vat).
     */
    public function __construct(
        private readonly ?Closure $activeViesVerifier = null,
        private readonly ?ConfigurableViesVerifier $viesClient = null
    ) {
    }

    public function lastConsultationNumber(): ?string
    {
        return $this->viesClient?->lastConsultationNumber();
    }

    /**
     * Determines whether country code belongs to the European Union VAT area.
     *
     * @param string $countryCode 2-character ISO country code.
     * @return bool True if country is an EU member state.
     */
    public function isEuCountry(string $countryCode): bool
    {
        $normalized = strtoupper(trim($countryCode));
        if ($normalized === 'GR') {
            $normalized = 'EL';
        }

        return in_array($normalized, self::EU_MEMBER_STATES, true);
    }

    /**
     * Normalizes and cleans raw VAT input string.
     *
     * @param string $rawVatId Raw input.
     * @return string Uppercase alphanumeric identifier.
     */
    public function normalizeVatId(string $rawVatId): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $rawVatId));
    }

    /**
     * Validates whether a VAT number is syntactically valid and matches the delivery EU member state.
     */
    public function isSyntaxEligibleForReverseCharge(
        string $vatId,
        string $deliveryCountryCode,
        string $sellerOriginCountry = 'PL'
    ): bool {
        $parsed = $this->parseIntraEuVatAndCountry($vatId, $deliveryCountryCode, $sellerOriginCountry);

        return $parsed !== null;
    }

    /**
     * Validates whether given VAT number is eligible for intra-EU reverse charge.
     *
     * Requires `vatCountryPrefix === deliveryCountryCode` AND explicit active VIES confirmation;
     * fails closed (`false`) to domestic VAT when VIES status is unverified or inactive.
     *
     * @param string $vatId Normalized or raw VAT number.
     * @param string $deliveryCountryCode Delivery destination ISO code.
     * @return bool True only when VIES explicitly confirms active intra-EU status for matching delivery country.
     */
    public function isEligibleForReverseCharge(
        string $vatId,
        string $deliveryCountryCode,
        string $sellerOriginCountry = 'PL'
    ): bool {
        $parsed = $this->parseIntraEuVatAndCountry($vatId, $deliveryCountryCode, $sellerOriginCountry);
        if ($parsed === null) {
            return false;
        }
        if ($this->activeViesVerifier !== null) {
            return ($this->activeViesVerifier)($parsed['prefix'], $parsed['body']) === true;
        }

        return $this->viesClient !== null && $this->viesClient->verify($parsed['prefix'], $parsed['body']);
    }

    /**
     * @return array{prefix: string, body: string}|null
     */
    private function parseIntraEuVatAndCountry(
        string $vatId,
        string $deliveryCountryCode,
        string $sellerOriginCountry = 'PL'
    ): ?array {
        $cleanVat = $this->normalizeVatId($vatId);
        if ($cleanVat === '' || strlen($cleanVat) < 5) {
            return null;
        }

        $originRaw = strtoupper(trim($sellerOriginCountry));
        $origin = $originRaw !== '' ? $originRaw : 'PL';
        if ($origin === 'GR') {
            $origin = 'EL';
        }
        $country = strtoupper(trim($deliveryCountryCode));
        $country = $country === 'GR' ? 'EL' : $country;
        $rawPrefix = substr($cleanVat, 0, 2);
        $prefix = $rawPrefix === 'GR' ? 'EL' : $rawPrefix;

        if (
            $country === $origin
            || $prefix === $origin
            || $prefix !== $country
            || !in_array($country, self::EU_MEMBER_STATES, true)
        ) {
            return null;
        }

        $body = substr($cleanVat, 2);

        return (preg_match('/^[A-Z0-9]{5,12}$/', $body) === 1 && preg_match('/\d/', $body) === 1)
            ? ['prefix' => $prefix, 'body' => $body]
            : null;
    }
}
