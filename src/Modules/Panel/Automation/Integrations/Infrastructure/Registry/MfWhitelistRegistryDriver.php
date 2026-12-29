<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Integrations\Infrastructure\Registry;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\EntityRegistryDriverInterface;
use Closure;

/**
 * Ministry of Finance VAT White List (`mf_whitelist`) keyless JSON adapter.
 *
 * Uses strictly the `$apiUrl` configured in `{$prefix}mod_integrations_records` (zero hardcoded domains)
 * and omits authentication headers by default on public keyless MF endpoints.
 *
 * @package App\Modules\Panel\Automation\Integrations\Infrastructure\Registry
 */
final readonly class MfWhitelistRegistryDriver implements EntityRegistryDriverInterface
{
    public const string DRIVER_KEY = 'mf_whitelist';
    private const string QUERY_DATE = '?date=';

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
        $nip = (string) preg_replace('/\D/', '', $identifier);
        if (strlen($nip) !== 10 || trim($apiUrl) === '') {
            return null;
        }

        $dateParam = (string) ($config['query_date'] ?? gmdate('Y-m-d'));
        $endpoint = $this->buildMfEndpoint($apiUrl, $nip, $dateParam);

        $headers = ['Accept' => 'application/json'];
        if (!empty($config['send_auth_header']) && $apiKey !== null && $apiKey !== '') {
            $headers['X-API-Key'] = $apiKey;
        }

        $response = $httpCaller('GET', $endpoint, $headers, null);
        $subject = $response['json']['result']['subject'] ?? null;
        if (!is_array($subject) || empty($subject['name'])) {
            return null;
        }

        $addrRaw = (string) ($subject['workingAddress'] ?? $subject['residenceAddress'] ?? '');
        [$street, $postalCode, $city] = $this->parsePolishAddress($addrRaw);
        $accounts = is_array($subject['accountNumbers'] ?? null)
            ? array_values(array_filter($subject['accountNumbers'], 'is_string'))
            : [];

        return [
            'legal_name'     => trim((string) $subject['name']),
            'tax_identifier' => $nip,
            'vat_status'     => strtolower(trim((string) ($subject['statusVat'] ?? 'unknown'))),
            'street'         => $street,
            'postal_code'    => $postalCode,
            'city'           => $city,
            'country_code'   => 'PL',
            'regon'          => isset($subject['regon']) ? (string) $subject['regon'] : null,
            'krs'            => isset($subject['krs']) ? (string) $subject['krs'] : null,
            'bank_accounts'  => $accounts,
        ];
    }

    private function buildMfEndpoint(string $apiUrl, string $nip, string $dateParam): string
    {
        $encNip = rawurlencode($nip);
        $encDate = rawurlencode($dateParam);
        if (str_contains($apiUrl, '{nip}')) {
            return str_replace(['{nip}', '{date}'], [$encNip, $encDate], $apiUrl);
        }
        $base = rtrim(trim($apiUrl), '/');
        $suffix = match (true) {
            str_ends_with($base, '/api/search') => '/nip/',
            str_ends_with($base, '/api')        => '/search/nip/',
            default                             => '/api/search/nip/',
        };

        return $base . $suffix . $encNip . self::QUERY_DATE . $encDate;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function parsePolishAddress(string $address): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', $address))));
        $street = $parts[0] ?? '';
        $tail = $parts[1] ?? '';
        if (preg_match('/^(\d{2}-\d{3})\s+(.+)$/u', $tail, $m) === 1) {
            return [$street, $m[1], trim($m[2])];
        }

        return [$street, '', $tail];
    }
}
