<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Vault\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Sync\Vault\Application\Policy\TierResidencyPolicy;
use App\Core\Sync\Vault\Domain\Contract\WriteOnlyIntakeRepositoryInterface;
use App\Core\Sync\Vault\Domain\Model\WriteOnlyIntakeReceipt;
use App\Core\Tier\Domain\Model\AppTier;
use DomainException;
use Exception;
use PDO;

/**
 * Generic SQL Write-Only Intake Repository for `On-Demand` Tiers.
 *
 * Persists validated intake rows stamped `is_ephemeral = 1` inside a transaction together with
 * `{prefix}core_sync_outbox`, exposing zero query/read methods.
 *
 * @package App\Core\Sync\Vault\Infrastructure\Repository
 */
final readonly class SqlWriteOnlyIntakeRepository implements WriteOnlyIntakeRepositoryInterface
{
    private const string TS_MICRO = 'Y-m-d H:i:s.u';
    private const string TS_SEC = 'Y-m-d H:i:s';
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    private const int INTAKE_TTL_FALLBACK_SECONDS = 3600;

    private AppTier $tier;

    public function __construct(
        private PDO $pdo,
        ?AppTier $tier = null,
    ) {
        $this->tier = $tier ?? AppTier::shop();
    }

    public function insertIntakeRecord(
        string $moduleName,
        array $payload,
        string $operation = 'create',
    ): WriteOnlyIntakeReceipt {
        $normalizedModule = TierResidencyPolicy::normalizeModuleSlug($moduleName);
        $tableName = TierResidencyPolicy::resolveModuleTableName($this->tier, $normalizedModule);
        if ($tableName === null) {
            throw new DomainException(sprintf('Module [%s] is not registered for Write-Only intake.', $moduleName));
        }

        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        if ($tableCols === []) {
            throw new DomainException(sprintf('Target intake table [%s] is unavailable.', $tableName));
        }

        $eventUuid = $this->resolveOrGenerateUuid($payload);
        $writeData = $this->prepareFilteredInsertColumns($payload, $tableCols, $eventUuid);
        $quotedTable = SqlIdentifierValidator::quote($tableName);

        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $recordId = $this->executeInsert($quotedTable, $writeData);
            $outboxPayload = $payload + ['id' => $recordId, 'event_uuid' => $eventUuid];
            (new SqlCoreSyncOutboxRepository($this->pdo, $this->tier))
                ->enqueue($normalizedModule, $recordId, $operation, $outboxPayload, $eventUuid);

            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return new WriteOnlyIntakeReceipt($recordId, $eventUuid, $normalizedModule);
        } catch (Exception $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $tableCols
     * @return array<string, mixed>
     */
    private function prepareFilteredInsertColumns(array $payload, array $tableCols, string $eventUuid): array
    {
        $nowMicro = gmdate(self::TS_MICRO);
        $expAt = gmdate(self::TS_SEC, time() + self::INTAKE_TTL_FALLBACK_SECONDS);
        $enriched = $payload;
        $enriched['event_uuid'] ??= $eventUuid;
        $enriched['is_ephemeral'] = 1;
        $enriched['ephemeral_expires_at'] ??= $expAt;
        $enriched['special_access'] ??= 1;
        $enriched['created_at'] ??= $nowMicro;
        $enriched['updated_at'] ??= $nowMicro;

        $filtered = [];
        foreach ($enriched as $col => $val) {
            if ($col !== 'id' && isset($tableCols[$col])) {
                $filtered[$col] = self::normalizeColumnValue($val);
            }
        }
        if ($filtered === []) {
            throw new DomainException('Write-Only intake payload contains no valid columns for target table.');
        }

        return $filtered;
    }

    private static function normalizeColumnValue(mixed $val): mixed
    {
        if (!is_array($val)) {
            return $val;
        }
        $encoded = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded !== false ? $encoded : '{}';
    }

    /** @param array<string, mixed> $writeData */
    private function executeInsert(string $quotedTable, array $writeData): int
    {
        $cols = [];
        $placeholders = [];
        $params = [];
        foreach ($writeData as $col => $val) {
            $cols[] = SqlIdentifierValidator::quote($col);
            $ph = ':' . $col;
            $placeholders[] = $ph;
            $params[$ph] = $val;
        }

        $colList = implode(', ', $cols);
        $valList = implode(', ', $placeholders);
        $stmt = $this->pdo->prepare("INSERT INTO {$quotedTable} ({$colList}) VALUES ({$valList})");
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $payload */
    private function resolveOrGenerateUuid(array $payload): string
    {
        $candidate = isset($payload['event_uuid']) && is_string($payload['event_uuid'])
            ? trim($payload['event_uuid'])
            : '';
        if ($candidate !== '' && preg_match(self::UUID_PATTERN, $candidate) === 1) {
            return strtolower($candidate);
        }

        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
