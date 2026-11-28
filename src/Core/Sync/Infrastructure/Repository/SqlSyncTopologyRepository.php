<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\SyncTopologyRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of module metadata lookup and parent/child synchronization topology queries.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlSyncTopologyRepository implements SyncTopologyRepositoryInterface
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    /** {@inheritdoc} */
    public function findModuleMetadata(string $tier, string $moduleName): ?array
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_module_records', $tier);
        if ($table === null) {
            return null;
        }

        try {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
            $nameCol = in_array('name', $cols, true) ? 'name' : 'module_name';
            $hasTierCol = in_array('tier', $cols, true);
            $hasTableNameCol = in_array('table_name', $cols, true);
            $selectSql = $hasTableNameCol ? '`id`, `table_name`' : '`id`';
            $whereSql = "`{$nameCol}` = :name";
            $params = [':name' => $moduleName];
            if ($hasTierCol) {
                $whereSql .= ' AND `tier` = :tier';
                $params[':tier'] = $tier;
            }
            $stmt = $this->pdo->prepare("SELECT {$selectSql} FROM `{$table}` WHERE {$whereSql} LIMIT 1");
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                return [
                    'module_id'  => isset($row['id']) ? (int) $row['id'] : null,
                    'table_name' => isset($row['table_name']) ? (string) $row['table_name'] : null,
                ];
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /** {@inheritdoc} */
    public function fetchChildMappings(string $tier, string $moduleName, int $recordId): array
    {
        $table = $recordId > 0
            ? SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_identity_map', $tier)
            : null;
        if ($table === null) {
            return [];
        }

        try {
            $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
            $colSql = $cols !== [] ? '`' . implode('`, `', $cols) . '`' : '`id`';
            $stmt = $this->pdo->prepare(
                "SELECT {$colSql} FROM `{$table}` "
                . 'WHERE (`parent_module` = :pmod AND `source_tier` = :t1 AND `source_parent_record_id` = :rid1) '
                . '   OR (`parent_module` = :pmod2 AND `target_tier` = :t2 AND `target_parent_record_id` = :rid2) '
                . 'ORDER BY `last_synced_at` DESC'
            );
            $stmt->execute([
                ':pmod'  => $moduleName,
                ':t1'    => $tier,
                ':rid1'  => $recordId,
                ':pmod2' => $moduleName,
                ':t2'    => $tier,
                ':rid2'  => $recordId,
            ]);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /** {@inheritdoc} */
    public function enrichExtendedMappingColumns(SyncIdentityMapPayloadDto $dto): void
    {
        $table = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_identity_map', $dto->sourceTier);
        if ($table === null) {
            return;
        }

        try {
            $sql = "UPDATE `{$table}` SET "
                . '`source_module_id` = :smid, `source_table` = :stbl, '
                . '`target_module_id` = :tmid, `target_table` = :ttbl, '
                . '`parent_module` = :pmod, `source_parent_record_id` = :sprid, `target_parent_record_id` = :tprid, '
                . '`last_sync_direction` = :dir, `sync_count` = COALESCE(`sync_count`, 0) + 1, '
                . '`last_synced_fields` = :flds '
                . 'WHERE (`source_tier` = :st AND `source_module` = :sm AND `source_record_id` = :srid '
                . '       AND `target_tier` = :tt AND `target_module` = :tm) '
                . '   OR (`target_tier` = :st2 AND `target_module` = :sm2 AND `target_record_id` = :srid2 '
                . '       AND `source_tier` = :tt2 AND `source_module` = :tm2)';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':smid'  => $dto->sourceModuleId,
                ':stbl'  => $dto->sourceTable,
                ':tmid'  => $dto->targetModuleId,
                ':ttbl'  => $dto->targetTable,
                ':pmod'  => $dto->parentModule,
                ':sprid' => $dto->sourceParentRecordId,
                ':tprid' => $dto->targetParentRecordId,
                ':dir'   => $dto->lastSyncDirection,
                ':flds'  => $dto->lastSyncedFields,
                ':st'    => $dto->sourceTier,
                ':sm'    => $dto->sourceModule,
                ':srid'  => $dto->sourceRecordId,
                ':tt'    => $dto->targetTier,
                ':tm'    => $dto->targetModule,
                ':st2'   => $dto->sourceTier,
                ':sm2'   => $dto->sourceModule,
                ':srid2' => $dto->sourceRecordId,
                ':tt2'   => $dto->targetTier,
                ':tm2'   => $dto->targetModule,
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }
    }
}
