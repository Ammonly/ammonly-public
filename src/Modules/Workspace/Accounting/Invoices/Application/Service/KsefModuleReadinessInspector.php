<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlKsefIntegrationConfigReader;
use App\Shared\Domain\Validation\TaxIdentifierValidator;
use DateTimeImmutable;
use Exception;

/**
 * Evaluates KSeF 2.0 readiness for CRM accounting modules (`#70 invoices`, `#72 cost_invoices`)
 * before displaying the centered KSeF Sync Modal, returning concise missing configuration items (`a, b, c`).
 */
final readonly class KsefModuleReadinessInspector
{
    public function __construct(
        private SqlKsefIntegrationConfigReader $configReader,
    ) {
    }

    /**
     * @return array{
     *     is_ready: bool,
     *     module: string,
     *     environment: string,
     *     auth_method: string,
     *     integration_id: ?int,
     *     structure_id: ?int,
     *     seller_nip: string,
     *     seller_name: string,
     *     pending_count: int,
     *     pending_offline_count: int,
     *     missing_items: list<array{code: string, label_key: string, message: string}>
     * }
     */
    public function inspect(string $moduleName, ?int $structureId = null): array
    {
        $normalizedModule = $moduleName === 'cost_invoices' ? 'cost_invoices' : 'invoices';
        $integration = $this->configReader->findKsefIntegration($structureId);
        $effectiveStructureId = $structureId
            ?? (!empty($integration['ksef_structure_id']) ? (int) $integration['ksef_structure_id'] : null);
        $structure = $this->configReader->findIssuingStructure($effectiveStructureId);
        $counts = $normalizedModule === 'invoices'
            ? $this->configReader->countPendingOutboundInvoices($effectiveStructureId)
            : ['pending_total' => 0, 'pending_offline' => 0];

        $env = $this->resolveEnvironment($integration);
        $authMethod = $this->resolveAuthMethod($integration);
        $sellerNip = $this->extractCleanNip($structure, $integration);
        $sellerName = is_array($structure) ? trim((string) ($structure['name'] ?? '')) : '';

        $missing = [];
        $this->checkIntegrationStatus($integration, $env, $missing);
        $this->checkTaxpayerStructure($normalizedModule, $structure, $sellerNip, $missing);
        $this->checkEndpoints($integration, $env, $normalizedModule, $missing);
        $this->checkAuthenticationCredentials($integration, $env, $authMethod, $missing);
        $this->checkOfflineCertificate($integration, $env, $normalizedModule, $counts['pending_offline'], $missing);

        return [
            'is_ready' => $missing === [],
            'module' => $normalizedModule,
            'environment' => $env,
            'auth_method' => $authMethod,
            'integration_id' => isset($integration['id']) ? (int) $integration['id'] : null,
            'structure_id' => isset($structure['id']) ? (int) $structure['id'] : $effectiveStructureId,
            'seller_nip' => $sellerNip,
            'seller_name' => $sellerName,
            'pending_count' => $counts['pending_total'],
            'pending_offline_count' => $counts['pending_offline'],
            'missing_items' => $missing,
        ];
    }

    /**
     * @param array<string, mixed>|null                             $integration
     * @param list<array{code: string, label_key: string, message: string}> $missing
     */
    private function checkIntegrationStatus(?array $integration, string $env, array &$missing): void
    {
        if ($integration === null) {
            $missing[] = [
                'code' => 'missing_integration',
                'label_key' => 'invoices.ksef_missing_integration',
                'message' => 'KSeF 2.0 integration profile is not configured in Panel -> Integrations (#80).',
            ];
            return;
        }
        $status = strtolower(trim((string) ($integration['status'] ?? 'inactive')));
        if (!in_array($status, ['active', 'testing'], true) || $env === 'disabled') {
            $missing[] = [
                'code' => 'integration_inactive',
                'label_key' => 'invoices.ksef_missing_active_status',
                'message' => 'KSeF 2.0 integration in Panel -> Integrations (#80) is currently inactive.',
            ];
        }
        if ($env === 'prod' && ($status !== 'active' || empty($integration['ksef_allow_production']))) {
            $missing[] = [
                'code' => 'production_locked',
                'label_key' => 'invoices.ksef_missing_prod_unlock',
                'message' => 'Live MF Production transmission requires active status and explicit production unlock.',
            ];
        }
    }

    /**
     * @param array<string, mixed>|null                             $structure
     * @param list<array{code: string, label_key: string, message: string}> $missing
     */
    private function checkTaxpayerStructure(
        string $module,
        ?array $structure,
        string $sellerNip,
        array &$missing,
    ): void {
        if (!TaxIdentifierValidator::isValidPolishNip($sellerNip)) {
            $missing[] = [
                'code' => 'missing_seller_nip',
                'label_key' => 'invoices.ksef_missing_seller_nip',
                'message' => 'Valid 10-digit taxpayer NIP is missing in Organization Structure (#82).',
            ];
        }
        if ($module === 'invoices') {
            $street = is_array($structure)
                ? trim((string) ($structure['address_street'] ?? $structure['street'] ?? ''))
                : '';
            $city = is_array($structure)
                ? trim((string) ($structure['address_city'] ?? $structure['city'] ?? ''))
                : '';
            if ($street === '' && $city === '') {
                $missing[] = [
                    'code' => 'missing_seller_address',
                    'label_key' => 'invoices.ksef_missing_seller_address',
                    'message' => 'Issuing organization street and city address are missing in Structure (#82).',
                ];
            }
        }
    }

    /**
     * @param array<string, mixed>|null                             $integration
     * @param list<array{code: string, label_key: string, message: string}> $missing
     */
    private function checkEndpoints(?array $integration, string $env, string $module, array &$missing): void
    {
        if ($integration === null || in_array($env, ['mock', 'disabled'], true)) {
            return;
        }
        $apiUrl = trim((string) ($integration['api_url'] ?? ''));
        if ($apiUrl === '' || !str_starts_with(strtolower($apiUrl), 'https://')) {
            $missing[] = [
                'code' => 'missing_api_url',
                'label_key' => 'invoices.ksef_missing_api_url',
                'message' => 'HTTPS KSeF API v2 endpoint URL is missing for the selected MF environment.',
            ];
        }
        $cfg = $this->decodeJsonParams($integration);
        $qrUrl = trim((string) ($integration['ksef_qr_base_url'] ?? $cfg['qr_base_url'] ?? ''));
        if ($module === 'invoices' && ($qrUrl === '' || !str_starts_with(strtolower($qrUrl), 'https://'))) {
            $missing[] = [
                'code' => 'missing_qr_base_url',
                'label_key' => 'invoices.ksef_missing_qr_base_url',
                'message' => 'HTTPS KSeF QR verification portal base URL is missing.',
            ];
        }
    }

    /**
     * @param array<string, mixed>|null                             $integration
     * @param list<array{code: string, label_key: string, message: string}> $missing
     */
    private function checkAuthenticationCredentials(
        ?array $integration,
        string $env,
        string $authMethod,
        array &$missing,
    ): void {
        if ($integration === null || $env === 'disabled') {
            return;
        }
        if ($authMethod === 'certificate_xades') {
            $cert = trim((string) ($integration['ksef_auth_cert_pem'] ?? ''));
            $key = trim((string) ($integration['ksef_auth_private_key'] ?? ''));
            if ($cert === '' || $key === '') {
                $missing[] = [
                    'code' => 'missing_auth_certificate',
                    'label_key' => 'invoices.ksef_missing_auth_certificate',
                    'message' => 'Type 1 KSeF Authentication certificate (PEM) or private key is missing.',
                ];
            } elseif ($this->isIsoDateExpired((string) ($integration['ksef_auth_cert_valid_to'] ?? ''))) {
                $missing[] = [
                    'code' => 'expired_auth_certificate',
                    'label_key' => 'invoices.ksef_expired_auth_certificate',
                    'message' => 'Type 1 KSeF Authentication certificate has expired.',
                ];
            }
            return;
        }
        if ($env !== 'mock' && trim((string) ($integration['api_key'] ?? '')) === '') {
            $missing[] = [
                'code' => 'missing_api_token',
                'label_key' => 'invoices.ksef_missing_api_token',
                'message' => 'KSeF API v2 authorization token is missing.',
            ];
        }
    }

    /**
     * @param array<string, mixed>|null                             $integration
     * @param list<array{code: string, label_key: string, message: string}> $missing
     */
    private function checkOfflineCertificate(
        ?array $integration,
        string $env,
        string $module,
        int $pendingOfflineCount,
        array &$missing,
    ): void {
        if ($integration === null || $module !== 'invoices' || $pendingOfflineCount <= 0 || $env === 'mock') {
            return;
        }
        $cert = trim((string) ($integration['ksef_offline_cert_pem'] ?? ''));
        $key = trim((string) ($integration['ksef_offline_private_key'] ?? ''));
        $serial = trim((string) ($integration['ksef_offline_cert_serial'] ?? ''));
        if ($cert === '' || $key === '' || $serial === '') {
            $missing[] = [
                'code' => 'missing_offline_certificate',
                'label_key' => 'invoices.ksef_missing_offline_certificate',
                'message' => 'Type 2 KSeF Offline certificate (KOD II PEM, private key, or serial) is missing.',
            ];
        } elseif ($this->isIsoDateExpired((string) ($integration['ksef_offline_cert_valid_to'] ?? ''))) {
            $missing[] = [
                'code' => 'expired_offline_certificate',
                'label_key' => 'invoices.ksef_expired_offline_certificate',
                'message' => 'Type 2 KSeF Offline certificate (KOD II) has expired.',
            ];
        }
    }

    /** @param array<string, mixed>|null $integration */
    private function resolveEnvironment(?array $integration): string
    {
        if ($integration === null) {
            return 'mock';
        }
        $cfg = $this->decodeJsonParams($integration);
        $raw = strtolower(trim((string) ($integration['ksef_environment'] ?? $cfg['environment'] ?? 'mock')));
        if (in_array($raw, ['production', 'prod', 'live'], true)) {
            return 'prod';
        }

        return in_array($raw, ['mock', 'test', 'demo', 'disabled'], true) ? $raw : 'mock';
    }

    /** @param array<string, mixed>|null $integration */
    private function resolveAuthMethod(?array $integration): string
    {
        $raw = strtolower(trim((string) ($integration['ksef_auth_method'] ?? 'token')));

        return $raw === 'certificate_xades' ? 'certificate_xades' : 'token';
    }

    /**
     * @param array<string, mixed>|null $structure
     * @param array<string, mixed>|null $integration
     */
    private function extractCleanNip(?array $structure, ?array $integration): string
    {
        $candidates = [
            $structure['tax_identifier'] ?? null,
            $structure['vat_number'] ?? null,
            $structure['nip'] ?? null,
            $structure['tax_id'] ?? null,
            $integration['ksef_context_value'] ?? null,
        ];
        foreach ($candidates as $raw) {
            $digits = (string) preg_replace('/\D/', '', (string) $raw);
            if (strlen($digits) >= 10) {
                $nip = substr($digits, 0, 10);
                if (TaxIdentifierValidator::isValidPolishNip($nip)) {
                    return $nip;
                }
            }
        }

        return '';
    }

    private function isIsoDateExpired(string $rawDate): bool
    {
        $trimmed = trim($rawDate);
        if ($trimmed === '') {
            return false;
        }
        $ts = strtotime($trimmed);

        return $ts !== false && $ts < time();
    }

    /**
     * @param array<string, mixed> $integration
     * @return array<string, mixed>
     */
    private function decodeJsonParams(array $integration): array
    {
        $raw = $integration['config_parameters'] ?? null;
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
