<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Modules\Workspace\Accounting\Invoices\Application\Service\Fa3SchemaRegistry;
use App\Modules\Workspace\Accounting\Invoices\Domain\Enum\BuyerEntityType;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Ksef\Exception\KsefIntegrationException;

/**
 * Enforces environment safety, default-mock isolation, production unlock guard (`ksef_allow_production`),
 * and SSRF verification for KSeF API v2.0 operations.
 */
final readonly class KsefEnvironmentSafetyGuard
{
    public const string LOCAL_MOCK_BASE_URL = 'mock://ksef-v2.local';
    private const array SANDBOX_ENVIRONMENTS = ['mock', 'test', 'demo'];

    public function __construct(
        private Fa3SchemaRegistry $schemaRegistry = new Fa3SchemaRegistry(),
    ) {
    }

    /**
     * Validates integration activation status, environment mode, production unlock policy, and SSRF-safe URLs.
     *
     * @param array<string, mixed> $integrationRecord Row from `{prefix}mod_integrations_records` (`driver = ksef_v2`)
     * @return array<string, mixed> Normalized validated configuration parameters
     */
    public function assertIntegrationReadyAndSafe(array $integrationRecord): array
    {
        $status = strtolower(trim((string) ($integrationRecord['status'] ?? 'inactive')));
        if ($status !== 'active' && $status !== 'testing') {
            throw KsefIntegrationException::integrationInactive();
        }

        $params = $this->mergeColumnAndJsonParameters($integrationRecord);
        $env = $this->resolveAndValidateEnvironment($params, $status);
        $apiUrl = $this->validateEnvironmentEndpoints(
            $env,
            trim((string) ($integrationRecord['api_url'] ?? '')),
            trim((string) ($params['qr_base_url'] ?? ''))
        );

        $params['environment'] = $env;
        $params['api_url'] = rtrim($apiUrl, '/');
        $params['qr_base_url'] = rtrim(trim((string) ($params['qr_base_url'] ?? '')), '/');
        $params['send_person_invoices_to_ksef'] = !empty($params['send_person_invoices_to_ksef']);

        return $params;
    }

    /** @param array<string, mixed> $params */
    private function resolveAndValidateEnvironment(array $params, string $status): string
    {
        $env = strtolower(trim((string) ($params['environment'] ?? 'disabled')));
        if (in_array($env, ['production', 'prod', 'live'], true)) {
            if ($status !== 'active' || empty($params['allow_production'])) {
                throw KsefIntegrationException::productionEnvironmentBlocked(
                    sprintf('Environment mode "%s" is blocked unless ksef_allow_production is unlocked.', $env)
                );
            }

            return 'prod';
        }
        if (!in_array($env, self::SANDBOX_ENVIRONMENTS, true)) {
            throw KsefIntegrationException::integrationInactive();
        }

        return $env;
    }

    private function validateEnvironmentEndpoints(string $env, string $apiUrl, string $qrBaseUrl): string
    {
        if ($env === 'mock') {
            if ($apiUrl !== '' && !str_starts_with(strtolower($apiUrl), 'mock://')) {
                $this->assertNonProductionEndpoint($apiUrl, true);
            } else {
                $apiUrl = self::LOCAL_MOCK_BASE_URL;
            }
            if ($qrBaseUrl !== '' && !str_starts_with(strtolower($qrBaseUrl), 'mock://')) {
                $this->assertNonProductionEndpoint($qrBaseUrl, true);
            }

            return $apiUrl;
        }
        if ($apiUrl === '') {
            throw KsefIntegrationException::integrationInactive();
        }
        if ($env === 'prod') {
            $this->assertHttpsAndSsrfSafe($apiUrl);
            if ($qrBaseUrl !== '') {
                $this->assertHttpsAndSsrfSafe($qrBaseUrl);
            }
        } else {
            $this->assertNonProductionEndpoint($apiUrl, false);
            if ($qrBaseUrl !== '') {
                $this->assertNonProductionEndpoint($qrBaseUrl, false);
            }
        }

        return $apiUrl;
    }

    /**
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

    private function assertHttpsAndSsrfSafe(string $url): void
    {
        $parts = parse_url(trim($url));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '.'));

        if ($scheme !== 'https' || $host === '') {
            throw KsefIntegrationException::productionEnvironmentBlocked(
                'KSeF endpoint must be a valid HTTPS URL.'
            );
        }
        if (!SsrfGuard::isUrlSafe($url, false)) {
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
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function mergeColumnAndJsonParameters(array $record): array
    {
        $params = $this->decodeParameters($record['config_parameters'] ?? null);
        if (!empty($record['ksef_environment'])) {
            $params['environment'] = strtolower(trim((string) $record['ksef_environment']));
        }
        if (!empty($record['ksef_qr_base_url'])) {
            $params['qr_base_url'] = trim((string) $record['ksef_qr_base_url']);
        }
        if (array_key_exists('ksef_allow_production', $record)) {
            $params['allow_production'] = !empty($record['ksef_allow_production']);
        }
        if (array_key_exists('ksef_b2c_auto_send_policy', $record)) {
            $params['send_person_invoices_to_ksef'] = !empty($record['ksef_b2c_auto_send_policy']);
        }
        foreach (['ksef_auth_method', 'ksef_context_type', 'ksef_context_value', 'ksef_offline_cert_serial'] as $col) {
            if (!empty($record[$col])) {
                $params[$col] = trim((string) $record[$col]);
            }
        }

        return $params;
    }

    /** @return array<string, mixed> */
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
