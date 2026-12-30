<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Domain\Contract\RichMediaIntegrationProviderInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Encryption\FieldEncryptionException;
use App\Core\Security\Encryption\FieldEncryptionService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use InvalidArgumentException;
use PDO;

/**
 * Tier-aware SQL repository reading active `#80 Integrations` configurations
 * from `{prefix}mod_integrations_records` on any tier (`p_`, `h_`, `c_`, `s_`, or custom extension tiers).
 */
final readonly class SqlRichMediaIntegrationRepository implements RichMediaIntegrationProviderInterface
{
    private string $prefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private ?EncryptionServiceInterface $encryption = null,
    ) {
        $resolved = $tablePrefix !== null && trim($tablePrefix) !== ''
            ? trim($tablePrefix)
            : (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        $this->prefix = rtrim($resolved, '_') . '_';
    }

    /**
     * @param list<string> $allowedDrivers Optional allowlist of normalized `driver` slugs enforced even on ID lookup.
     * @return array{api_url: string, api_key: string, config: array<string, mixed>, driver: string}|null
     */
    public function findActiveIntegration(string $driver, array $allowedDrivers = []): ?array
    {
        $cleanDriver = strtolower(trim($driver));
        if ($cleanDriver === '' || !$this->pdo instanceof PDO) {
            return null;
        }
        $normalizedAllowed = array_values(array_filter(
            array_map(static fn(string $d): string => strtolower(trim($d)), $allowedDrivers),
            static fn(string $d): bool => $d !== ''
        ));

        return $this->queryIntegrationRow($cleanDriver, $normalizedAllowed);
    }

    /**
     * @param list<string> $allowedDrivers
     * @return array{api_url: string, api_key: string, config: array<string, mixed>, driver: string}|null
     */
    private function queryIntegrationRow(string $driver, array $allowedDrivers): ?array
    {
        $tableName = $this->prefix . 'mod_integrations_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if ($cols === []) {
            return null;
        }
        try {
            $row = $this->fetchActiveIntegrationRow($tableName, $cols, $driver);

            return is_array($row) ? $this->hydrateVerifiedRow($row, $driver, $allowedDrivers) : null;
        } catch (Exception $e) {
            error_log('[SqlRichMediaIntegrationRepository] Query failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @return array<string, mixed>|false
     */
    private function fetchActiveIntegrationRow(string $tableName, array $cols, string $driver): array|false
    {
        $quoted = SqlIdentifierValidator::quote($tableName);
        $selectDriver = isset($cols['driver']) ? ', `driver`' : '';
        $selectKey = isset($cols['api_key']) ? ', `api_key`' : '';
        $selectCfg = isset($cols['config_parameters']) ? ', `config_parameters`' : '';
        $accessFilter = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $isIdLookup = ctype_digit($driver) && (int) $driver > 0;
        $whereCol = $isIdLookup ? '`id` = :lookup' : '`driver` = :lookup';
        $stmt = $this->pdo?->prepare(
            "SELECT `api_url`{$selectDriver}{$selectKey}{$selectCfg} FROM {$quoted} "
            . "WHERE {$whereCol} AND `status` = 'active'{$accessFilter} ORDER BY `id` ASC LIMIT 1"
        );
        $paramVal = $isIdLookup ? (int) $driver : $driver;
        if ($stmt === false || $stmt === null || !$stmt->execute([':lookup' => $paramVal])) {
            return false;
        }

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : false;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $allowedDrivers
     * @return array{api_url: string, api_key: string, config: array<string, mixed>, driver: string}|null
     */
    private function hydrateVerifiedRow(array $row, string $driver, array $allowedDrivers): ?array
    {
        $fallbackDriver = ctype_digit($driver) ? '' : $driver;
        $rowDriver = strtolower(trim((string) ($row['driver'] ?? $fallbackDriver)));
        if ($allowedDrivers !== [] && ($rowDriver === '' || !in_array($rowDriver, $allowedDrivers, true))) {
            return null;
        }
        $rawCfg = isset($row['config_parameters']) && is_string($row['config_parameters'])
            ? JsonArrayHelper::decode($row['config_parameters'])
            : [];

        return [
            'driver'  => $rowDriver,
            'api_url' => trim((string) ($row['api_url'] ?? '')),
            'api_key' => $this->decryptApiKey($row['api_key'] ?? null),
            'config'  => $rawCfg,
        ];
    }

    private function decryptApiKey(mixed $rawKey): string
    {
        $trimmed = is_string($rawKey) ? trim($rawKey) : '';
        if ($trimmed === '' || str_starts_with($trimmed, 'demo_key_')) {
            return '';
        }
        if (FieldEncryptionService::isEncrypted($trimmed)) {
            return $this->decryptFieldSecret($trimmed);
        }

        return (str_starts_with($trimmed, 'enc:v1:') || str_starts_with($trimmed, 'enc:v2:'))
            ? $this->decryptEnvelopeSecret($trimmed)
            : $trimmed;
    }

    private function decryptFieldSecret(string $cipher): string
    {
        try {
            return FieldEncryptionService::decrypt($cipher);
        } catch (FieldEncryptionException) {
            return '';
        }
    }

    private function decryptEnvelopeSecret(string $cipher): string
    {
        try {
            $svc = $this->encryption ?? AesGcmEncryptionService::fromEnvironment();
            return $svc->isEncrypted($cipher) ? $svc->decrypt($cipher) : $cipher;
        } catch (EncryptionException | InvalidArgumentException) {
            return '';
        }
    }
}
