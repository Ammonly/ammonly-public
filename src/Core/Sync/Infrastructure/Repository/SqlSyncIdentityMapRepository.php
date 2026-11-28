<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncIdentityMapRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL Implementation of SyncIdentityMapRepositoryInterface.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncIdentityMapRepository implements SyncIdentityMapRepositoryInterface
{
    private const string TABLE_IDENTITY_MAP = 'core_sync_identity_map';
    private const string LOG_PREFIX = '[SqlSyncIdentityMapRepository] ';
    private const string MAP_COLUMNS = '`profile_id`, `source_tier`, `source_module`, `source_record_id`, '
        . '`target_tier`, `target_module`, `target_record_id`, `source_version_hash`, '
        . '`target_version_hash`, `last_synced_at`';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function resolveTargetId(
        string $sourceTier,
        string $sourceModule,
        int    $sourceRecordId,
        string $targetTier,
        string $targetModule
    ): ?int {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_IDENTITY_MAP);
        $resolved = null;
        if ($table !== null) {
            $directSql = "SELECT `target_record_id` FROM `{$table}` "
                . 'WHERE `source_tier` = :st AND `source_module` = :sm AND `source_record_id` = :srid '
                . 'AND `target_tier` = :tt AND `target_module` = :tm LIMIT 1';
            $reverseSql = "SELECT `source_record_id` FROM `{$table}` "
                . 'WHERE `target_tier` = :st AND `target_module` = :sm AND `target_record_id` = :srid '
                . 'AND `source_tier` = :tt AND `source_module` = :tm LIMIT 1';
            $params = [
                ':st'   => $sourceTier,
                ':sm'   => $sourceModule,
                ':srid' => $sourceRecordId,
                ':tt'   => $targetTier,
                ':tm'   => $targetModule,
            ];
            $resolved = $this->fetchNumericId($directSql, $params) ?? $this->fetchNumericId($reverseSql, $params);
        }

        return $resolved;
    }

    public function findMapping(
        string $sourceTier,
        string $sourceModule,
        int    $sourceRecordId,
        string $targetTier,
        string $targetModule
    ): ?array {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_IDENTITY_MAP);
        $mapping = null;
        if ($table !== null) {
            $cols = '`id`, ' . self::MAP_COLUMNS;
            $params = [
                ':st'   => $sourceTier,
                ':sm'   => $sourceModule,
                ':srid' => $sourceRecordId,
                ':tt'   => $targetTier,
                ':tm'   => $targetModule,
            ];
            $directSql = "SELECT {$cols} FROM `{$table}` "
                . 'WHERE `source_tier` = :st AND `source_module` = :sm AND `source_record_id` = :srid '
                . 'AND `target_tier` = :tt AND `target_module` = :tm LIMIT 1';
            $reverseSql = "SELECT {$cols} FROM `{$table}` "
                . 'WHERE `target_tier` = :st AND `target_module` = :sm AND `target_record_id` = :srid '
                . 'AND `source_tier` = :tt AND `source_module` = :tm LIMIT 1';
            $mapping = $this->fetchMappingRow($directSql, $params) ?? $this->fetchMappingRow($reverseSql, $params);
        }

        return $mapping;
    }

    public function recordMapping(SyncIdentityMapPayloadDto $dto): void
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_IDENTITY_MAP);
        if ($table === null) {
            return;
        }

        try {
            $sql = $this->buildRecordMappingSql($table);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':pid'  => $dto->profileId,
                ':st'   => $dto->sourceTier,
                ':sm'   => $dto->sourceModule,
                ':srid' => $dto->sourceRecordId,
                ':tt'   => $dto->targetTier,
                ':tm'   => $dto->targetModule,
                ':trid' => $dto->targetRecordId,
                ':svh'  => $dto->sourceVersionHash,
                ':tvh'  => $dto->targetVersionHash,
            ]);
        } catch (PDOException $e) {
            error_log(self::LOG_PREFIX . 'recordMapping failed: ' . $e->getMessage());
        }
    }

    public function removeMapping(string $sourceTier, string $sourceModule, int $sourceRecordId): void
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_IDENTITY_MAP);
        if ($table === null) {
            return;
        }

        try {
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$table}` "
                . 'WHERE (`source_tier` = :st1 AND `source_module` = :sm1 AND `source_record_id` = :srid1) '
                . '   OR (`target_tier` = :st2 AND `target_module` = :sm2 AND `target_record_id` = :srid2)'
            );
            $stmt->execute([
                ':st1'   => $sourceTier,
                ':sm1'   => $sourceModule,
                ':srid1' => $sourceRecordId,
                ':st2'   => $sourceTier,
                ':sm2'   => $sourceModule,
                ':srid2' => $sourceRecordId,
            ]);
        } catch (PDOException $e) {
            error_log(self::LOG_PREFIX . 'removeMapping failed: ' . $e->getMessage());
        }
    }

    private function buildRecordMappingSql(string $table): string
    {
        $cols = self::MAP_COLUMNS;
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            return "INSERT INTO `{$table}` ({$cols}) "
                . 'VALUES (:pid, :st, :sm, :srid, :tt, :tm, :trid, :svh, :tvh, datetime(\'now\')) '
                . 'ON CONFLICT(`source_tier`, `source_module`, `source_record_id`, `target_tier`, `target_module`) '
                . 'DO UPDATE SET '
                . '`target_record_id` = excluded.`target_record_id`, '
                . '`source_version_hash` = excluded.`source_version_hash`, '
                . '`target_version_hash` = excluded.`target_version_hash`, '
                . '`last_synced_at` = datetime(\'now\')';
        }

        return "INSERT INTO `{$table}` ({$cols}) "
            . 'VALUES (:pid, :st, :sm, :srid, :tt, :tm, :trid, :svh, :tvh, NOW(6)) '
            . 'ON DUPLICATE KEY UPDATE '
            . '`target_record_id` = VALUES(`target_record_id`), '
            . '`source_version_hash` = VALUES(`source_version_hash`), '
            . '`target_version_hash` = VALUES(`target_version_hash`), '
            . '`last_synced_at` = NOW(6)';
    }

    /** @param array<string, mixed> $params */
    private function fetchNumericId(string $sql, array $params): ?int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $val = $stmt->fetchColumn();

            return $val !== false && is_numeric($val) ? (int) $val : null;
        } catch (PDOException $e) {
            error_log(self::LOG_PREFIX . 'resolveTargetId query failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function fetchMappingRow(string $sql, array $params): ?array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log(self::LOG_PREFIX . 'findMapping query failed: ' . $e->getMessage());

            return null;
        }
    }
}
