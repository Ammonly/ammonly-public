<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Tier-local Inbox Repository (`{prefix}core_sync_inbox`) guaranteeing idempotent consumption
 * of replicated events pushed one-way by `Panel` via `POST /api/v1/{tier}/system/sync/inbox`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCoreSyncInboxRepository
{
    private string $tableName;

    public function __construct(
        private PDO $pdo,
        AppTier|string|null $tierOrPrefix = null,
    ) {
        $effective = $tierOrPrefix ?? AppTier::from('panel');
        $rawPrefix = $effective instanceof AppTier ? $effective->prefix() : $effective;
        $this->tableName = SqlIdentifierValidator::assertIdentifier($rawPrefix) . 'core_sync_inbox';
    }

    /**
     * Checks if `event_uuid` was already processed on this tier.
     *
     * @return array<string, mixed>|null
     */
    public function findByEventUuid(string $eventUuid): ?array
    {
        $uuid = trim($eventUuid);
        if ($uuid === '') {
            return null;
        }

        $stmt = $this->pdo->prepare(
            'SELECT `id`, `event_uuid`, `source_tier_id`, `module_name`, `source_record_id`, '
            . '`local_record_id`, `operation`, `payload_hash`, `status`, `applied_at` '
            . "FROM `{$this->tableName}` WHERE `event_uuid` = :uuid LIMIT 1"
        );
        $stmt->execute([':uuid' => $uuid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    /**
     * Atomically reserves an `event_uuid` row via `UNIQUE (event_uuid)` before mutating local data.
     *
     * Returns `false` when another worker or previous request already claimed the same `event_uuid`.
     *
     * @param array{
     *     event_uuid: string,
     *     source_tier_id: int,
     *     module_name: string,
     *     source_record_id: int,
     *     local_record_id: ?int,
     *     operation: string,
     *     payload_hash: string,
     *     status?: string
     * } $entry
     */
    public function reserveEvent(array $entry): bool
    {
        try {
            $this->recordApplied($entry + ['status' => 'processing']);

            return true;
        } catch (PDOException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * Finalizes a reserved inbox entry after local mutation completes.
     */
    public function markApplied(string $eventUuid, ?int $localRecordId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->tableName}` "
            . "SET `local_record_id` = :lrid, `status` = 'applied', `applied_at` = :applied "
            . 'WHERE `event_uuid` = :uuid'
        );
        $stmt->execute([
            ':lrid'    => $localRecordId,
            ':applied' => gmdate('Y-m-d H:i:s.u'),
            ':uuid'    => $eventUuid,
        ]);
    }

    /**
     * Records an applied or deduplicated inbound synchronization event.
     *
     * @param array{
     *     event_uuid: string,
     *     source_tier_id: int,
     *     module_name: string,
     *     source_record_id: int,
     *     local_record_id: ?int,
     *     operation: string,
     *     payload_hash: string,
     *     status?: string
     * } $entry
     */
    public function recordApplied(array $entry): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$this->tableName}` "
            . '(`event_uuid`, `source_tier_id`, `module_name`, `source_record_id`, `local_record_id`, '
            . '`operation`, `payload_hash`, `status`, `special_access`, `applied_at`) '
            . 'VALUES (:uuid, :stid, :mod, :srid, :lrid, :op, :hash, :st, 1, :applied)'
        );
        $stmt->execute([
            ':uuid'    => $entry['event_uuid'],
            ':stid'    => $entry['source_tier_id'],
            ':mod'     => $entry['module_name'],
            ':srid'    => $entry['source_record_id'],
            ':lrid'    => $entry['local_record_id'],
            ':op'      => $entry['operation'],
            ':hash'    => $entry['payload_hash'],
            ':st'      => $entry['status'] ?? 'applied',
            ':applied' => gmdate('Y-m-d H:i:s.u'),
        ]);
    }

    private function isUniqueConstraintViolation(PDOException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000'
            || $driverCode === 1062
            || $driverCode === 19
            || str_contains(strtolower($e->getMessage()), 'unique');
    }

    /**
     * Fetches the tier module catalog entry (`is_configuration`, `special_access`) for sync eligibility.
     *
     * @return array<string, mixed>|null
     */
    public function fetchModuleSyncCatalogRow(AppTier $tier, string $moduleName): ?array
    {
        $rawTable = $tier->coreTable('module_records');
        $modulesTable = SqlIdentifierValidator::quote($rawTable);
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $selected = array_values(array_intersect(
            ['is_active', 'is_configuration', 'special_access'],
            array_keys($tableCols)
        ));
        $colSql = '`' . implode('`, `', $selected !== [] ? $selected : ['is_configuration', 'special_access']) . '`';
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$modulesTable} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $moduleName]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : null;
    }

    public function createBatchSavepoint(int $index): void
    {
        $this->pdo->exec('SAVEPOINT sp_sync_inbox_' . max(0, $index));
    }

    public function releaseBatchSavepoint(int $index): void
    {
        $this->pdo->exec('RELEASE SAVEPOINT sp_sync_inbox_' . max(0, $index));
    }

    public function rollbackToBatchSavepoint(int $index): void
    {
        $name = 'sp_sync_inbox_' . max(0, $index);
        $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $name);
        $this->pdo->exec('RELEASE SAVEPOINT ' . $name);
    }
}
