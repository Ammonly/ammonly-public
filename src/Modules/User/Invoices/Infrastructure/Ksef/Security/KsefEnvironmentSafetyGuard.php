<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Infrastructure\Ksef\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\User\Invoices\Application\Service\Fa3SchemaRegistry;
use App\Modules\User\Invoices\Domain\Enum\BuyerEntityType;
use App\Modules\User\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;

/**
 * Hard zero-production boundary and default-disabled gate for KSeF 2.0 operations.
 *
 * Unconditionally blocks any connection attempt to official production KSeF endpoints
 * and prevents outbound traffic while the #80 integration record is inactive.
 */
final readonly class KsefEnvironmentSafetyGuard
{
    private const array ALLOWED_ENVIRONMENTS = ['mock', 'test', 'demo'];

    public function __construct(
        private Fa3SchemaRegistry $schemaRegistry = new Fa3SchemaRegistry(),
    ) {
    }

    /**
     * Validates integration activation status, non-production environment mode, and SSRF-safe endpoint URL.
     *
     * @param array<string, mixed> $integrationRecord Row from p_mod_integrations_records (driver = ksef_v2)
     * @return array<string, mixed> Validated normalized configuration parameters
     */
    public function assertIntegrationReadyAndSafe(array $integrationRecord): array
    {
        $status = strtolower(trim((string) ($integrationRecord['status'] ?? 'inactive')));
        if ($status !== 'active' && $status !== 'testing') {
            throw KsefIntegrationException::integrationInactive();
        }

        $params = $this->decodeParameters($integrationRecord['config_parameters'] ?? null);
        $env = strtolower(trim((string) ($params['environment'] ?? 'disabled')));

        if (in_array($env, ['production', 'prod', 'live'], true)) {
            throw KsefIntegrationException::productionEnvironmentBlocked(
                sprintf('Environment mode "%s" is strictly prohibited.', $env)
            );
        }
        if (!in_array($env, self::ALLOWED_ENVIRONMENTS, true)) {
            throw KsefIntegrationException::integrationInactive();
        }

        $apiUrl = trim((string) ($integrationRecord['api_url'] ?? ''));
        $qrBaseUrl = trim((string) ($params['qr_base_url'] ?? ''));

        if ($apiUrl !== '') {
            $this->assertNonProductionEndpoint($apiUrl, $env === 'mock');
        } elseif ($env !== 'mock') {
            throw KsefIntegrationException::integrationInactive();
        }

        if ($qrBaseUrl !== '') {
            $this->assertNonProductionEndpoint($qrBaseUrl, $env === 'mock');
        }

        $params['environment'] = $env;
        $params['api_url'] = rtrim($apiUrl, '/');
        $params['qr_base_url'] = rtrim($qrBaseUrl, '/');
        $params['send_person_invoices_to_ksef'] = !empty($params['send_person_invoices_to_ksef']);

        return $params;
    }

    /**
     * Asserts whether a specific invoice buyer category may be transmitted to KSeF.
     *
     * @param array<string, mixed> $invoice
     * @param array<string, mixed> $validatedParams
     */
    public function assertInvoiceEligibleForKsef(array $invoice, array $validatedParams): void
    {
        $buyerType = BuyerEntityType::tryFrom((string) ($invoice['buyer_entity_type'] ?? 'company'))
            ?? BuyerEntityType::Company;
        if ($buyerType === BuyerEntityType::Person && empty($validatedParams['send_person_invoices_to_ksef'])) {
            throw KsefIntegrationException::personInvoiceDisabled();
        }
    }

    /**
     * Verifies that a candidate URL never points to a production KSeF domain and passes SSRF checks.
     */
    public function assertNonProductionEndpoint(string $url, bool $isMockMode = false): void
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '.'));

        if ($scheme !== 'https' || $host === '') {
            throw KsefIntegrationException::productionEnvironmentBlocked(
                'KSeF endpoint must be a valid HTTPS URL.'
            );
        }

        $this->assertHostIsNonProduction($host);

        if (!$isMockMode && !SsrfGuard::isUrlSafe($url, false)) {
            throw KsefIntegrationException::productionEnvironmentBlocked(
                'Target KSeF URL failed SSRF network boundary verification.'
            );
        }
    }

    private function assertHostIsNonProduction(string $host): void
    {
        $rules = $this->schemaRegistry->securityRules();
        $blockedHosts = is_array($rules['blocked_production_hosts'] ?? null)
            ? array_map('strtolower', $rules['blocked_production_hosts'])
            : [];

        if (in_array($host, $blockedHosts, true)) {
            throw KsefIntegrationException::productionEnvironmentBlocked(
                sprintf('Direct access to production KSeF host "%s" is forbidden.', $host)
            );
        }

        $prodSuffix = strtolower((string) ($rules['production_domain_suffix'] ?? ''));
        $allowedPrefixes = is_array($rules['allowed_sandbox_prefixes'] ?? null)
            ? array_map('strtolower', $rules['allowed_sandbox_prefixes'])
            : [];

        if ($prodSuffix === '' || !str_ends_with($host, $prodSuffix)) {
            return;
        }

        $hasSandboxPrefix = array_any(
            $allowedPrefixes,
            static fn(string $prefix): bool => str_starts_with($host, $prefix)
        );
        if (!$hasSandboxPrefix) {
            throw KsefIntegrationException::productionEnvironmentBlocked(
                sprintf('Host "%s" matches production KSeF suffix without an explicit sandbox prefix.', $host)
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeParameters(mixed $raw): array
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
