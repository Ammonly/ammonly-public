<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\EntityRegistryDriverInterface;
use Closure;

/**
 * EU VIES VAT Registry (`vies_vat`) keyless JSON adapter.
 *
 * Normalizes `/rest-api` vs `/rest-api/ms` URL suffixes, omits `Authorization` headers on
 * keyless VIES calls, and strips `'---'` masked member-state placeholders.
 *
 * @package App\Modules\Panel\Automation\Integrations\Infrastructure\Registry
 */
final readonly class ViesVatRegistryDriver implements EntityRegistryDriverInterface
{
    public const string DRIVER_KEY = 'vies_vat';

    public function getDriverKey(): string
    {
        return self::DRIVER_KEY;
    }

    /** {@inheritdoc} */
    public function lookup(
        string $identifier,
        string $apiUrl,
        ?string $apiKey,
        array $config,
        Closure $httpCaller,
    ): ?array {
        [$countryCode, $vatDigits] = $this->splitCountryAndNumber($identifier, $config);
        if ($countryCode === '' || $vatDigits === '' || trim($apiUrl) === '') {
            return null;
        }

        $endpoint = $this->buildViesEndpoint($apiUrl, $countryCode, $vatDigits);
        $headers = ['Accept' => 'application/json'];
        if (!empty($config['send_auth_header']) && $apiKey !== null && $apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        $response = $httpCaller('GET', $endpoint, $headers, null);
        $json = is_array($response['json'] ?? null) ? $response['json'] : [];
        $isValid = (bool) ($json['isValid'] ?? $json['valid'] ?? false);
        $legalName = $this->stripMaskedPlaceholder((string) ($json['name'] ?? ''));
        if (!$isValid && $legalName === '') {
            return null;
        }

        [$street, $postalCode, $city] = $this->parseAddressBlock((string) ($json['address'] ?? ''));

        return [
            'legal_name'     => $legalName,
            'tax_identifier' => $countryCode . $vatDigits,
            'vat_status'     => $isValid ? 'active' : 'inactive',
            'street'         => $street,
            'postal_code'    => $postalCode,
            'city'           => $city,
            'country_code'   => $countryCode,
            'regon'          => null,
            'krs'            => null,
            'bank_accounts'  => [],
        ];
    }

    private function buildViesEndpoint(string $apiUrl, string $countryCode, string $vatDigits): string
    {
        $encCountry = rawurlencode($countryCode);
        $encVat = rawurlencode($vatDigits);
        if (str_contains($apiUrl, '{country}') || str_contains($apiUrl, '{vat}')) {
            return str_replace(['{country}', '{vat}'], [$encCountry, $encVat], $apiUrl);
        }

        $base = rtrim(trim($apiUrl), '/');
        if (str_ends_with($base, '/rest-api')) {
            $base .= '/ms';
        }

        return $base . '/' . $encCountry . '/vat/' . $encVat;
    }

    private function stripMaskedPlaceholder(string $raw): string
    {
        $trimmed = trim($raw);

        return preg_match('/^-+$/', $trimmed) === 1 ? '' : $trimmed;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: string, 1: string}
     */
    private function splitCountryAndNumber(string $raw, array $config): array
    {
        $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $raw));
        if (preg_match('/^([A-Z]{2})([A-Z0-9]{4,16})$/', $compact, $m) === 1) {
            return [$m[1], $m[2]];
        }
        $defaultCountry = strtoupper(trim((string) ($config['default_country'] ?? '')));
        $digits = (string) preg_replace('/\D/', '', $compact);

        return [strlen($defaultCountry) === 2 ? $defaultCountry : '', $digits];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function parseAddressBlock(string $address): array
    {
        $rawLines = preg_split('/[\r\n,]+/', $address) ?: [];
        $lines = array_values(array_filter(
            array_map(fn(string $l): string => $this->stripMaskedPlaceholder($l), $rawLines),
            static fn(string $l): bool => $l !== ''
        ));
        $street = $lines[0] ?? '';
        $cityLine = $lines[1] ?? '';
        if (preg_match('/^(\d{2}-\d{3}|\d{4,6})\s+(.+)$/u', $cityLine, $m) === 1) {
            return [$street, $m[1], $this->stripMaskedPlaceholder($m[2])];
        }

        return [$street, '', $cityLine];
    }
}
