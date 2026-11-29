<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Encryption\AesGcmEncryptionService;
use App\Core\Security\Encryption\EncryptionException;
use App\Core\Security\Encryption\FieldEncryptionException;
use App\Core\Security\Encryption\FieldEncryptionService;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Tier-isolated persistence adapter for `category = 'ai_llm'` records in `{prefix}mod_integrations_records`.
 *
 * Strictly reads and mutates the active `$currentTier` table — zero cross-tier fallback.
 *
 * @package App\Core\Assistant\Infrastructure\Repository
 */
final readonly class SqlAiIntegrationRepository
{
    private const array SELECT_COLS = [
        'id', 'name', 'driver', 'status', 'category', 'api_key', 'api_url', 'config_parameters',
        'ai_user_id', 'fallback_integration_id', 'ai_model_identifier', 'ai_protocol_mode',
        'allow_private_network', 'hourly_requests_limit', 'daily_tokens_limit', 'max_context_turns',
        'ai_schema_json', 'ai_hard_policy_json', 'ai_schema_customized', 'special_access',
    ];

    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function findById(AppTier $currentTier, int $integrationId): ?AiIntegrationConfig
    {
        $table = $currentTier->prefix() . 'mod_integrations_records';
        $cols = $integrationId > 0 ? $this->resolveAvailableColumns($table) : [];
        if ($cols === []) {
            return null;
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $sql = sprintf(
            'SELECT %s FROM %s WHERE `id` = :id AND `special_access` = 1 LIMIT 1',
            implode(', ', $cols),
            $quoted
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $integrationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return (is_array($row) && (string) ($row['category'] ?? '') === 'ai_llm')
            ? $this->hydrate($currentTier, $row)
            : null;
    }

    /**
     * Lists all active and linked AI LLM integrations on `$currentTier`.
     *
     * @return list<AiIntegrationConfig>
     */
    public function findActiveForTier(AppTier $currentTier): array
    {
        $table = $currentTier->prefix() . 'mod_integrations_records';
        $cols = $this->resolveAvailableColumns($table);
        if ($cols === []) {
            return [];
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $sql = sprintf(
            "SELECT %s FROM %s WHERE `category` = 'ai_llm' AND `status` = 'active' "
            . 'AND `special_access` = 1 ORDER BY `id` ASC',
            implode(', ', $cols),
            $quoted
        );
        $stmt = $this->pdo->query($sql);
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $result = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $cfg = $this->hydrate($currentTier, $row);
                if ($cfg->isActiveAndLinked()) {
                    $result[] = $cfg;
                }
            }
        }

        return $result;
    }

    public function findByLinkedAiUserId(AppTier $currentTier, int $aiUserId): ?AiIntegrationConfig
    {
        foreach ($this->findActiveForTier($currentTier) as $cfg) {
            if ($cfg->aiUserId === $aiUserId) {
                return $cfg;
            }
        }

        return null;
    }

    public function recordDiagnosticResult(
        AppTier $currentTier,
        int $integrationId,
        bool $success,
        string $summary,
    ): void {
        $table = $currentTier->prefix() . 'mod_integrations_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'last_test_status')) {
            return;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `last_tested_at` = :now, `last_test_status` = :st, "
            . '`last_test_response` = :resp WHERE `id` = :id'
        );
        $stmt->execute([
            ':now'  => gmdate('Y-m-d H:i:s'),
            ':st'   => $success ? 'success' : 'failure',
            ':resp' => substr($summary, 0, 2000),
            ':id'   => $integrationId,
        ]);
    }

    public function saveSchemaAndGuardrails(
        AppTier $currentTier,
        int $integrationId,
        string $schemaJson,
        string $hardPolicyJson,
        bool $markCustomized = true,
    ): bool {
        $table = $currentTier->prefix() . 'mod_integrations_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'ai_schema_json')) {
            return false;
        }
        $quoted = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare(
            "UPDATE {$quoted} SET `ai_schema_json` = :sch, `ai_hard_policy_json` = :pol, "
            . "`ai_schema_customized` = :cust WHERE `id` = :id AND `category` = 'ai_llm'"
        );

        return $stmt->execute([
            ':sch'  => $schemaJson,
            ':pol'  => $hardPolicyJson,
            ':cust' => $markCustomized ? 1 : 0,
            ':id'   => $integrationId,
        ]);
    }

    /** @return list<string> */
    private function resolveAvailableColumns(string $table): array
    {
        $schemaCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($schemaCols === []) {
            return [];
        }
        $selected = [];
        foreach (self::SELECT_COLS as $col) {
            if (isset($schemaCols[$col])) {
                $selected[] = SqlIdentifierValidator::quote($col);
            }
        }

        return $selected;
    }

    /** @param array<string, mixed> $row */
    private function hydrate(AppTier $tier, array $row): AiIntegrationConfig
    {
        $id = (int) $row['id'];
        $rawKey = isset($row['api_key']) ? trim((string) $row['api_key']) : '';
        $aad = $tier->prefix() . "mod_integrations_records:{$id}:api_key";
        $decryptedKey = $this->decryptKeySafely($tier, $rawKey, $aad);

        $extra = [];
        $rawParams = $row['config_parameters'] ?? null;
        if (is_string($rawParams) && $rawParams !== '') {
            $decoded = json_decode($rawParams, true);
            if (is_array($decoded)) {
                $extra = $decoded;
            }
        }

        return new AiIntegrationConfig(
            id: $id,
            tier: $tier,
            name: (string) ($row['name'] ?? ''),
            driver: (string) ($row['driver'] ?? 'openai_compatible'),
            status: (string) ($row['status'] ?? 'inactive'),
            apiUrl: trim((string) ($row['api_url'] ?? '')),
            decryptedApiKey: $decryptedKey,
            modelIdentifier: trim((string) ($row['ai_model_identifier'] ?? '')),
            protocolMode: (string) ($row['ai_protocol_mode'] ?? 'openai_tools_strict'),
            allowPrivateNetwork: !empty($row['allow_private_network']),
            aiUserId: self::positiveIntOrNull($row['ai_user_id'] ?? null),
            fallbackIntegrationId: self::positiveIntOrNull($row['fallback_integration_id'] ?? null),
            hourlyRequestsLimit: self::positiveIntOrNull($row['hourly_requests_limit'] ?? null),
            dailyTokensLimit: self::positiveIntOrNull($row['daily_tokens_limit'] ?? null),
            maxContextTurns: self::positiveIntOrNull($row['max_context_turns'] ?? null),
            rawSchemaJson: self::stringOrNull($row['ai_schema_json'] ?? null),
            rawHardPolicyJson: self::stringOrNull($row['ai_hard_policy_json'] ?? null),
            isSchemaCustomized: !empty($row['ai_schema_customized']),
            extraParameters: $extra
        );
    }

    private static function positiveIntOrNull(mixed $val): ?int
    {
        return is_numeric($val) && (int) $val > 0 ? (int) $val : null;
    }

    private static function stringOrNull(mixed $val): ?string
    {
        return is_string($val) ? $val : null;
    }

    private function decryptKeySafely(AppTier $tier, string $rawKey, string $aad): string
    {
        if ($rawKey === '') {
            return '';
        }
        if (FieldEncryptionService::isEncrypted($rawKey)) {
            $resolved = $this->decryptFieldEnvelope($tier, $rawKey, $aad);
        } elseif (str_starts_with($rawKey, 'enc:v2:') || str_starts_with($rawKey, 'enc:v1:')) {
            $resolved = $this->decryptAesGcmEnvelope($tier, $rawKey, $aad);
        } else {
            $resolved = $rawKey;
        }

        return $resolved;
    }

    private function decryptFieldEnvelope(AppTier $tier, string $rawKey, string $aad): string
    {
        $decrypted = '';
        try {
            $decrypted = FieldEncryptionService::decrypt($rawKey, null, $aad);
        } catch (FieldEncryptionException) {
            $tierKey = $this->deriveTierSubkey($tier);
            if ($tierKey !== null) {
                try {
                    $decrypted = FieldEncryptionService::decrypt($rawKey, $tierKey, $aad);
                } catch (FieldEncryptionException) {
                    $decrypted = '';
                }
            }
        }

        return $decrypted;
    }

    private function decryptAesGcmEnvelope(AppTier $tier, string $rawKey, string $aad): string
    {
        $tierKey = $this->deriveTierSubkey($tier);
        try {
            $svc = new AesGcmEncryptionService(null, $tierKey !== null ? [$tierKey] : []);
        } catch (InvalidArgumentException) {
            return '';
        }

        $decrypted = '';
        foreach (['', $aad] as $candidateAad) {
            try {
                $decrypted = $svc->decrypt($rawKey, $candidateAad);
                break;
            } catch (EncryptionException) {
                $decrypted = '';
            }
        }

        return $decrypted;
    }

    private function deriveTierSubkey(AppTier $tier): ?string
    {
        if ($tier === AppTier::from('panel')) {
            return null;
        }
        $master = AppSecretKeyResolver::resolveMasterKey();

        return ($master !== null && $master !== '')
            ? bin2hex(hash_hkdf('sha256', $master, 32, 'ammonly-tier-app-key:' . $tier->profileName()))
            : null;
    }
}
