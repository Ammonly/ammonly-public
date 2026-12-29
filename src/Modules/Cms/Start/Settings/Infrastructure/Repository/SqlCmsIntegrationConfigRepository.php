<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cms\Domain\Contract\RichMediaIntegrationProviderInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\EncryptionServiceInterface;
use App\Core\Security\Encryption\FieldEncryptionException;
use App\Core\Security\Encryption\FieldEncryptionService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Reads active Tier 4 (`shop`) integration configurations strictly from `s_mod_integrations_records` (`#80`).
 *
 * Guarantees fail-closed defaults (`status = 'inactive'` or missing table returns `null` / `false`)
 * and transparently decrypts `api_key` secrets when stored via `FieldEncryptionService` or `AesGcmEncryptionService`.
 */
final readonly class SqlCmsIntegrationConfigRepository implements RichMediaIntegrationProviderInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        private ?EncryptionServiceInterface $encryption = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function hasIntegrationsTable(): bool
    {
        return $this->pdo !== null
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tableName()) !== [];
    }

    public function isDriverActive(string $driver): bool
    {
        return $this->findActiveIntegration($driver) !== null;
    }

    /**
     * @return array{
     *     id: int,
     *     driver: string,
     *     api_url: string,
     *     api_key: string,
     *     config: array<string, mixed>
     * }|null
     */
    public function findActiveIntegration(string $driver): ?array
    {
        $cleanDriver = trim($driver);
        $row = ($cleanDriver !== '' && $this->hasIntegrationsTable())
            ? $this->queryIntegrationRow($cleanDriver)
            : null;
        if ($row === null || ($row['status'] ?? 'inactive') !== 'active') {
            return null;
        }

        $rawCfg = $row['config_parameters'] ?? null;
        $decoded = (is_string($rawCfg) && $rawCfg !== '') ? json_decode($rawCfg, true) : null;

        return [
            'id'      => (int) ($row['id'] ?? 0),
            'driver'  => (string) ($row['driver'] ?? $cleanDriver),
            'api_url' => trim((string) ($row['api_url'] ?? '')),
            'api_key' => $this->decryptApiKey($row['api_key'] ?? null),
            'config'  => is_array($decoded) ? $decoded : [],
        ];
    }

    /** @return array<string, mixed>|null */
    private function queryIntegrationRow(string $driver): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $tableName = $this->tableName();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $cfgExpr = isset($cols['config_parameters']) ? ', `config_parameters`' : '';
        $keyExpr = isset($cols['api_key']) ? ', `api_key`' : '';
        $accessClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $isIdLookup = ctype_digit($driver) && (int) $driver > 0;
        $whereCol = $isIdLookup ? '`id` = :target' : '`driver` = :target';
        $paramVal = $isIdLookup ? (int) $driver : $driver;

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `id`, `driver`, `status`, `api_url`' . $keyExpr . $cfgExpr
                . ' FROM `' . $tableName . '` WHERE ' . $whereCol . $accessClause . ' LIMIT 1'
            );
            $stmt->execute([':target' => $paramVal]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlCmsIntegrationConfigRepository] ' . $e->getMessage());
            return null;
        }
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

    private function tableName(): string
    {
        return $this->tablePrefix . 'mod_integrations_records';
    }
}
