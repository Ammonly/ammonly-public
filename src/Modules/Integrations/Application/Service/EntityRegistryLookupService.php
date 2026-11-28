<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Integrations\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Encryption\FieldEncryptionException;
use App\Core\Security\Encryption\FieldEncryptionService;
use App\Core\Security\Http\SsrfGuard;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Integrations\Domain\Contract\EntityRegistryDriverInterface;
use App\Modules\Integrations\Infrastructure\Registry\GusBirRegistryDriver;
use App\Modules\Integrations\Infrastructure\Registry\MfWhitelistRegistryDriver;
use App\Modules\Integrations\Infrastructure\Registry\ViesVatRegistryDriver;
use App\Modules\Integrations\Infrastructure\Repository\SqlEntityRegistryIntegrationRepository;
use Closure;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Zero-hardcoding Company Registry Lookup orchestrator (`vies_vat`, `mf_whitelist`, `gus_bir1`).
 *
 * Resolves `api_url`, `api_key`, `lookup_field`, and `field_mapping` strictly from active
 * `{$prefix}mod_integrations_records` rows (`category = 'company_registry'`), enforces `SsrfGuard`,
 * and auto-resolves target module columns (`address_*` vs bare `street`/`city`/`postal_code`/`country`).
 *
 * @package App\Modules\Integrations\Application\Service
 */
final readonly class EntityRegistryLookupService
{
    private const int MAX_RESPONSE_BYTES = 5_242_880;
    private const array VALID_PREFIXES = ['p_', 'h_', 'c_', 's_'];
    private const array DEFAULT_FIELD_MAP = [
        'legal_name'     => 'name',
        'tax_identifier' => 'tax_identifier',
        'street'         => 'street',
        'postal_code'    => 'postal_code',
        'city'           => 'city',
        'country_code'   => 'country',
        'regon'          => 'regon',
        'krs'            => 'krs',
    ];
    private const array COLUMN_FALLBACK_ALIASES = [
        'legal_name'     => ['name', 'company_name', 'partner_name', 'supplier_name', 'legal_name', 'title'],
        'tax_identifier' => ['tax_identifier', 'vat_number', 'nip', 'tax_id'],
        'street'         => ['address_street', 'street'],
        'postal_code'    => ['address_postal_code', 'postal_code', 'zip_code'],
        'city'           => ['address_city', 'city'],
        'country_code'   => ['address_country', 'country', 'country_code'],
        'regon'          => ['regon', 'registration_number'],
        'krs'            => ['krs'],
    ];

    /** @var array<string, EntityRegistryDriverInterface> */
    private array $drivers;
    private Closure $httpTransport;
    private string $tablePrefix;

    /**
     * @param iterable<EntityRegistryDriverInterface>|null $drivers
     */
    public function __construct(
        private ?PDO $pdo = null,
        ?iterable $drivers = null,
        ?Closure $httpTransport = null,
        private ?Closure $dnsResolver = null,
        ?string $tablePrefix = null,
        private ?EncryptionServiceInterface $encryption = null,
    ) {
        $map = [];
        $list = $drivers ?? [
            new ViesVatRegistryDriver(),
            new MfWhitelistRegistryDriver(),
            new GusBirRegistryDriver(),
        ];
        foreach ($list as $driver) {
            $map[$driver->getDriverKey()] = $driver;
        }
        $this->drivers = $map;
        $this->httpTransport = $httpTransport ?? $this->executePinnedCurl(...);
        $this->tablePrefix = $this->resolvePrefix($tablePrefix);
    }

    /**
     * Returns UI metadata describing whether an active registry lookup applies to `$moduleName`.
     *
     * @return array{enabled: bool, lookup_field: string|null, drivers: list<string>}
     */
    public function describeModuleLookup(string $moduleName): array
    {
        $mod = strtolower(trim($moduleName));
        $rows = $this->fetchActiveRegistryIntegrations();
        $drivers = [];
        $lookupField = null;

        foreach ($rows as $row) {
            $cfg = $this->decodeConfig($row['config_parameters'] ?? null);
            $targets = is_array($cfg['target_modules'] ?? null) ? $cfg['target_modules'] : [];
            if ($targets !== [] && !in_array($mod, $targets, true)) {
                continue;
            }
            $drv = (string) ($row['driver'] ?? '');
            if (isset($this->drivers[$drv]) && trim((string) ($row['api_url'] ?? '')) !== '') {
                $drivers[] = $drv;
                $lookupField ??= (string) ($cfg['lookup_field'] ?? 'tax_identifier');
            }
        }

        return [
            'enabled'      => $drivers !== [],
            'lookup_field' => $drivers !== [] ? $lookupField : null,
            'drivers'      => array_values(array_unique($drivers)),
        ];
    }

    /**
     * Queries active registry integrations in priority order and maps result onto `$moduleName` fields.
     *
     * @return array<string, mixed>
     */
    public function lookupForModule(
        string $moduleName,
        string $identifier,
        ?string $preferredDriver = null,
    ): array {
        $mod = strtolower(trim($moduleName));
        $cleanId = trim($identifier);
        $rows = $cleanId !== '' ? $this->fetchActiveRegistryIntegrations($preferredDriver) : [];
        if ($rows === []) {
            return ['configured' => false, 'matched' => false, 'mapped_fields' => []];
        }

        $anyConfigured = false;
        foreach ($rows as $row) {
            $res = $this->attemptSingleIntegration($row, $mod, $cleanId);
            if ($res === null) {
                continue;
            }
            $anyConfigured = true;
            if ($res['matched']) {
                return $res;
            }
        }

        return ['configured' => $anyConfigured, 'matched' => false, 'mapped_fields' => []];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function attemptSingleIntegration(array $row, string $mod, string $identifier): ?array
    {
        $drvKey = (string) ($row['driver'] ?? '');
        $apiUrl = trim((string) ($row['api_url'] ?? ''));
        $cfg = $this->decodeConfig($row['config_parameters'] ?? null);
        $targets = is_array($cfg['target_modules'] ?? null) ? $cfg['target_modules'] : [];
        if (!isset($this->drivers[$drvKey]) || $apiUrl === '' || ($targets !== [] && !in_array($mod, $targets, true))) {
            return null;
        }

        SsrfGuard::assertUrlSafe($apiUrl, false, $this->dnsResolver);
        $apiKey = $this->resolveIntegrationApiKey($row['api_key'] ?? null);
        $canonical = $this->drivers[$drvKey]->lookup($identifier, $apiUrl, $apiKey, $cfg, $this->httpTransport);
        if ($canonical === null) {
            return ['configured' => true, 'matched' => false, 'mapped_fields' => []];
        }

        return [
            'configured'    => true,
            'matched'       => true,
            'driver'        => $drvKey,
            'canonical'     => $canonical,
            'mapped_fields' => $this->mapCanonicalFields($canonical, $mod, $cfg),
        ];
    }

    /**
     * @param array<string, mixed> $canonical
     * @param array<string, mixed> $cfg
     * @return array<string, mixed>
     */
    private function mapCanonicalFields(array $canonical, string $mod, array $cfg): array
    {
        $allMappings = is_array($cfg['field_mapping'] ?? null) ? $cfg['field_mapping'] : [];
        $hasExplicitModMap = is_array($allMappings[$mod] ?? null);
        $fallbackMap = is_array($allMappings['default'] ?? null) ? $allMappings['default'] : self::DEFAULT_FIELD_MAP;
        $modMap = $hasExplicitModMap ? $allMappings[$mod] : $fallbackMap;
        $tableCols = $this->resolveModuleTableColumns($mod);

        $mapped = [];
        foreach ($modMap as $canonicalKey => $targetField) {
            if (!is_string($targetField) || $targetField === '' || !isset($canonical[$canonicalKey])) {
                continue;
            }
            $val = $canonical[$canonicalKey];
            if ($val === '' || $val === []) {
                continue;
            }
            $resolvedField = $this->resolveTargetColumnName(
                (string) $canonicalKey,
                $targetField,
                $tableCols,
                $hasExplicitModMap
            );
            if ($resolvedField !== null) {
                $mapped[$resolvedField] = $val;
            }
        }

        return $mapped;
    }

    /**
     * @param array<string, mixed> $tableCols
     */
    private function resolveTargetColumnName(
        string $canonicalKey,
        string $configuredTarget,
        array $tableCols,
        bool $hasExplicitModMap,
    ): ?string {
        if ($tableCols === [] || isset($tableCols[$configuredTarget]) || $hasExplicitModMap) {
            return $configuredTarget;
        }
        $resolved = null;
        foreach (self::COLUMN_FALLBACK_ALIASES[$canonicalKey] ?? [] as $alias) {
            if (isset($tableCols[$alias])) {
                $resolved = $alias;
                break;
            }
        }

        return $resolved;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function resolveModuleTableColumns(string $mod): array
    {
        if ($this->pdo === null || $mod === '' || preg_match('/^\w+$/', $mod) !== 1) {
            return [];
        }
        $modTable = 'p_core_module_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable) !== []) {
            try {
                $stmt = $this->pdo->prepare(
                    'SELECT `table_name` FROM ' . SqlIdentifierValidator::quote($modTable)
                    . ' WHERE `name` = :m LIMIT 1'
                );
                $stmt->execute([':m' => $mod]);
                $mapped = trim((string) $stmt->fetchColumn());
                if ($mapped !== '' && str_starts_with($mapped, $this->tablePrefix)) {
                    $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $mapped);
                    if ($cols !== []) {
                        return $cols;
                    }
                }
            } catch (PDOException $e) {
                error_log('[EntityRegistryLookupService::resolveModuleTableColumns] ' . $e->getMessage());
            }
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tablePrefix . 'mod_' . $mod . '_records');
    }

    /** @return list<array<string, mixed>> */
    private function fetchActiveRegistryIntegrations(?string $preferredDriver = null): array
    {
        return (new SqlEntityRegistryIntegrationRepository($this->pdo, $this->tablePrefix))
            ->fetchActiveRegistryIntegrations($preferredDriver, $this->tablePrefix);
    }

    /** @return array<string, mixed> */
    private function decodeConfig(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, content_type: string, json: array<string, mixed>}
     */
    private function executePinnedCurl(string $method, string $url, array $headers, ?string $body): array
    {
        $pinnedOpts = SsrfGuard::buildPinnedCurlOptions($url, false, $this->dnsResolver);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new InvalidArgumentException('Unable to initialize HTTP client.');
        }
        $headerLines = [];
        foreach ($headers as $k => $v) {
            $headerLines[] = $k . ': ' . $v;
        }
        $bodyStr = '';
        $overflow = false;
        curl_setopt_array($ch, $pinnedOpts + [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_WRITEFUNCTION  => static function (mixed $curl, string $chunk) use (&$bodyStr, &$overflow): int {
                $len = $curl !== false ? strlen($chunk) : 0;
                if (strlen($bodyStr) + $len > self::MAX_RESPONSE_BYTES) {
                    $overflow = true;
                    return 0;
                }
                $bodyStr .= $chunk;
                return $len;
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        curl_exec($ch);
        if ($overflow) {
            throw new InvalidArgumentException('Registry API response exceeded maximum allowed size.');
        }
        $decoded = $bodyStr !== '' ? json_decode($bodyStr, true) : [];

        return [
            'status'       => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'body'         => $bodyStr,
            'content_type' => (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE),
            'json'         => is_array($decoded) ? $decoded : [],
        ];
    }

    private function resolvePrefix(?string $tablePrefix): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';
        if (in_array($candidate, self::VALID_PREFIXES, true)) {
            return $candidate;
        }
        $resolved = trim((new TierPrefixResolver())->resolvePrefix());

        return in_array($resolved, self::VALID_PREFIXES, true) ? $resolved : 'p_';
    }

    private function resolveIntegrationApiKey(mixed $rawKey): ?string
    {
        $trimmed = is_string($rawKey) ? trim($rawKey) : '';
        if ($trimmed === '') {
            return null;
        }

        if (FieldEncryptionService::isEncrypted($trimmed)) {
            return $this->decryptFieldSecret($trimmed);
        }

        $isEnvelope = str_starts_with($trimmed, 'enc:v1:') || str_starts_with($trimmed, 'enc:v2:');

        return $isEnvelope ? $this->decryptEnvelopeSecret($trimmed) : $trimmed;
    }

    private function decryptFieldSecret(string $cipher): ?string
    {
        try {
            return FieldEncryptionService::decrypt($cipher);
        } catch (FieldEncryptionException $e) {
            error_log('[EntityRegistryLookupService] Failed to decrypt field api_key: ' . $e->getMessage());
            return null;
        }
    }

    private function decryptEnvelopeSecret(string $cipher): ?string
    {
        try {
            $service = $this->encryption ?? AesGcmEncryptionService::fromEnvironment();
            $decrypted = $service->isEncrypted($cipher) ? $service->decrypt($cipher) : $cipher;
            return $decrypted !== '' ? $decrypted : null;
        } catch (EncryptionException | InvalidArgumentException $e) {
            error_log('[EntityRegistryLookupService] Failed to decrypt AES-GCM api_key: ' . $e->getMessage());
            return null;
        }
    }
}
