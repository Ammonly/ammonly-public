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

    /**
     * Returns target record IDs linked to `$sourceModule` in either stored direction (newest first).
     *
     * Replaces the dropped physical `crm_*_id` / `shop_*_id` correlation columns (ADR-0048 Decision 4).
     *
     * @return list<int>
     */
    public function findLinkedTargetIds(
        string $sourceTier,
        string $sourceModule,
        string $targetTier,
        string $targetModule,
        int $limit = 50,
    ): array {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_IDENTITY_MAP);
        if ($table === null) {
            return [];
        }
        $sql = 'SELECT CASE WHEN `source_tier` = :st0 AND `source_module` = :sm0 '
            . 'THEN `target_record_id` ELSE `source_record_id` END AS `linked_id` '
            . "FROM `{$table}` WHERE " . self::bidirectionalPairSql('', 'p')
            . ' ORDER BY `id` DESC LIMIT ' . max(1, min(500, $limit));
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':st0' => $sourceTier, ':sm0' => $sourceModule]
                + self::pairParams('p', $sourceTier, $sourceModule, $targetTier, $targetModule));
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

            return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        } catch (PDOException $e) {
            error_log(self::LOG_PREFIX . 'findLinkedTargetIds failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Builds a single-query `NOT EXISTS` anti-join excluding source rows already mapped to the target module.
     *
     * `$qualifiedIdExpr` MUST be table-qualified (e.g. "`t3_mod_x`.`id`"); returns `null` when the identity
     * map is not visible to this connection so callers fall back to their legacy predicate.
     *
     * @return array{sql: string, params: array<string, string>}|null
     */
    public function buildUnmappedSourceClause(
        string $qualifiedIdExpr,
        string $sourceTier,
        string $sourceModule,
        string $targetTier,
        string $targetModule,
    ): ?array {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, self::TABLE_IDENTITY_MAP);
        if ($table === null || preg_match('/^`\w+`\.`\w+`$/', $qualifiedIdExpr) !== 1) {
            return null;
        }
        $sql = "NOT EXISTS (SELECT 1 FROM `{$table}` `um` WHERE "
            . '(`um`.`source_tier` = :um_st AND `um`.`source_module` = :um_sm '
            . "AND `um`.`source_record_id` = {$qualifiedIdExpr} "
            . 'AND `um`.`target_tier` = :um_tt AND `um`.`target_module` = :um_tm) '
            . 'OR (`um`.`target_tier` = :um_st2 AND `um`.`target_module` = :um_sm2 '
            . "AND `um`.`target_record_id` = {$qualifiedIdExpr} "
            . 'AND `um`.`source_tier` = :um_tt2 AND `um`.`source_module` = :um_tm2))';

        return ['sql' => $sql, 'params' => [
            ':um_st' => $sourceTier, ':um_sm' => $sourceModule, ':um_tt' => $targetTier, ':um_tm' => $targetModule,
            ':um_st2' => $sourceTier, ':um_sm2' => $sourceModule, ':um_tt2' => $targetTier,
            ':um_tm2' => $targetModule,
        ]];
    }

    private static function bidirectionalPairSql(string $alias, string $p): string
    {
        $a = $alias !== '' ? "`{$alias}`." : '';

        return "(({$a}`source_tier` = :{$p}st AND {$a}`source_module` = :{$p}sm "
            . "AND {$a}`target_tier` = :{$p}tt AND {$a}`target_module` = :{$p}tm) "
            . "OR ({$a}`source_tier` = :{$p}tt2 AND {$a}`source_module` = :{$p}tm2 "
            . "AND {$a}`target_tier` = :{$p}st2 AND {$a}`target_module` = :{$p}sm2))";
    }

    /** @return array<string, string> */
    private static function pairParams(string $p, string $st, string $sm, string $tt, string $tm): array
    {
        return [
            ":{$p}st" => $st, ":{$p}sm" => $sm, ":{$p}tt" => $tt, ":{$p}tm" => $tm,
            ":{$p}st2" => $st, ":{$p}sm2" => $sm, ":{$p}tt2" => $tt, ":{$p}tm2" => $tm,
        ];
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
