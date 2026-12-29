<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\SyncProfiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\SyncProfiles\Domain\Repository\SyncProfileStudioRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL repository for `#1061` synchronization profile module pairs, `#1` module catalog discovery,
 * `#3` UIType metadata badges, and field mappings studio.
 */
final readonly class SqlSyncProfileStudioRepository implements SyncProfileStudioRepositoryInterface
{
    private const string WHERE_MODULE_AND_PROFILE = 'WHERE `id` = :mid AND `profile_id` = :pid';

    public function __construct(
        private PDO $pdo
    ) {
    }

    private static function sqlInsertFields(): string
    {
        return 'INSERT INTO `' . AppTier::panel()->coreTable('sync_profile_fields') . '` ';
    }

    /** {@inheritdoc} */
    public function fetchProfileModules(int $profileId): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT m.`id`, m.`profile_id`, m.`source_tier`, m.`target_tier`, '
                . 'm.`source_module`, m.`target_module`, m.`direction`, '
                . 'm.`is_active`, m.`sync_sub_entities`, m.`filter_criteria`, m.`ownership_policy_json`, '
                . 'COUNT(f.`id`) AS `mappings_count` '
                . "FROM `{$panelPrefix}core_sync_profile_modules` m "
                . "LEFT JOIN `{$panelPrefix}core_sync_profile_fields` f ON f.`profile_module_id` = m.`id` "
                . 'WHERE m.`profile_id` = :pid '
                . 'GROUP BY m.`id` ORDER BY m.`id` ASC'
            );
            $stmt->execute([':pid' => $profileId]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log($e->getMessage());
            $stmt = $this->pdo->prepare(
                'SELECT m.`id`, m.`profile_id`, m.`source_module`, m.`target_module`, m.`direction`, '
                . 'm.`is_active`, m.`sync_sub_entities`, m.`filter_criteria`, '
                . 'COUNT(f.`id`) AS `mappings_count` '
                . "FROM `{$panelPrefix}core_sync_profile_modules` m "
                . "LEFT JOIN `{$panelPrefix}core_sync_profile_fields` f ON f.`profile_module_id` = m.`id` "
                . 'WHERE m.`profile_id` = :pid '
                . 'GROUP BY m.`id` ORDER BY m.`id` ASC'
            );
            $stmt->execute([':pid' => $profileId]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    /** {@inheritdoc} */
    public function fetchRawTierModuleFields(string $moduleName, string $tier): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $uiCols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::panel()->coreTable('uitype_records'));
        $hasUiTable = isset($uiCols['uitype_id'], $uiCols['category']);
        $selectUi = $hasUiTable
            ? ', u.`category` AS `uitype_category`, u.`name` AS `uitype_name`'
            : '';
        $joinUi = $hasUiTable
            ? "LEFT JOIN `{$panelPrefix}core_uitype_records` u ON u.`uitype_id` = f.`uitype_id` "
            : '';

        $stmt = $this->pdo->prepare(
            "SELECT f.`field_key`, f.`label`, f.`uitype_id`, f.`is_mandatory`{$selectUi} "
            . "FROM `{$panelPrefix}core_field_records` f "
            . "JOIN `{$panelPrefix}core_module_records` m ON m.`id` = f.`module_id` "
            . $joinUi
            . 'WHERE m.`name` = :mname AND m.`tier` = :tier '
            . 'ORDER BY f.`sort_order` ASC, f.`id` ASC'
        );
        $stmt->execute([':mname' => $moduleName, ':tier' => $tier]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function fetchAvailableTierModules(?string $tier = null): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, AppTier::panel()->coreTable('module_records'));
        if (!isset($cols['name'], $cols['tier'])) {
            return [];
        }
        $labelSql = isset($cols['label']) ? '`label`' : '`name` AS `label`';
        $conds = [];
        $params = [];
        if (isset($cols['is_active'])) {
            $conds[] = '`is_active` = 1';
        }
        if ($tier !== null && trim($tier) !== '') {
            $conds[] = '`tier` = :tier';
            $params[':tier'] = trim($tier);
        }
        $whereSql = $conds !== [] ? ('WHERE ' . implode(' AND ', $conds)) : '';
        $stmt = $this->pdo->prepare(
            "SELECT `name`, {$labelSql}, `tier` FROM `{$panelPrefix}core_module_records` {$whereSql} "
                . "ORDER BY `name` ASC"
        );
        $stmt->execute($params);

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $name = (string) ($r['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $rows[] = [
                'name'  => $name,
                'label' => (string) ($r['label'] ?: ucfirst(str_replace('_', ' ', $name))),
                'tier'  => (string) ($r['tier'] ?? ''),
            ];
        }

        return $rows;
    }

    /** {@inheritdoc} */
    public function fetchModuleFields(int $profileModuleId): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `profile_module_id`, `source_field`, `target_field`, `transformation_type`, '
            . '`transformation_rule`, `is_bidirectional` '
            . "FROM `{$panelPrefix}core_sync_profile_fields` WHERE `profile_module_id` = :pmid ORDER BY `id` ASC"
        );
        $stmt->execute([':pmid' => $profileModuleId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** {@inheritdoc} */
    public function findProfileModuleById(int $moduleId, ?int $profileId = null): ?array
    {
        $panelPrefix = AppTier::panel()->prefix();
        $panelCoreSyncProfileModulesTable = AppTier::panel()->coreTable('sync_profile_modules');
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $panelCoreSyncProfileModulesTable));
        $quotedCols = array_map(static fn(string $col): string => SqlIdentifierValidator::quote($col), $cols);
        $colSql = $quotedCols !== [] ? implode(', ', $quotedCols) : '`id`, `source_module`, `target_module`';
        $where = 'WHERE `id` = :mid' . ($profileId !== null ? ' AND `profile_id` = :pid' : '');
        $params = $profileId !== null ? [':mid' => $moduleId, ':pid' => $profileId] : [':mid' => $moduleId];
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM `{$panelPrefix}core_sync_profile_modules` {$where}");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function toggleModuleActive(int $profileId, int $moduleId): void
    {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_profile_modules` SET `is_active` = 1 - `is_active` "
            . self::WHERE_MODULE_AND_PROFILE
        );
        $stmt->execute([':mid' => $moduleId, ':pid' => $profileId]);
    }

    /** {@inheritdoc} */
    public function updateModuleSettings(
        int $profileId,
        int $moduleId,
        string $direction,
        int $syncSub,
        ?string $filter,
        ?string $ownershipPolicyJson = null
    ): void {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_profile_modules` "
            . 'SET `direction` = :dir, `sync_sub_entities` = :sub, `filter_criteria` = :crit '
            . self::WHERE_MODULE_AND_PROFILE
        );
        $stmt->execute([
            ':dir'  => $direction,
            ':sub'  => $syncSub,
            ':crit' => $filter,
            ':mid'  => $moduleId,
            ':pid'  => $profileId,
        ]);

        if ($ownershipPolicyJson !== null) {
            $ownStmt = $this->pdo->prepare(
                "UPDATE `{$panelPrefix}core_sync_profile_modules` SET `ownership_policy_json` = :own "
                . self::WHERE_MODULE_AND_PROFILE
            );
            $ownStmt->execute([':own' => $ownershipPolicyJson, ':mid' => $moduleId, ':pid' => $profileId]);
        }
    }

    /** {@inheritdoc} */
    public function insertModulePair(
        int $profileId,
        string $sourceModule,
        string $targetModule,
        string $direction,
        string $sourceTier,
        string $targetTier
    ): int {
        $panelPrefix = AppTier::panel()->prefix();
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO `{$panelPrefix}core_sync_profile_modules` "
                . '(`profile_id`, `source_tier`, `target_tier`, `source_module`, `target_module`, '
                . '`direction`, `is_active`, `sync_sub_entities`) '
                . 'VALUES (:pid, :st, :tt, :smod, :tmod, :dir, 1, 1)'
            );
            $stmt->execute([
                ':pid'  => $profileId,
                ':st'   => $sourceTier,
                ':tt'   => $targetTier,
                ':smod' => $sourceModule,
                ':tmod' => $targetModule,
                ':dir'  => $direction,
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
            $stmtFallback = $this->pdo->prepare(
                "INSERT INTO `{$panelPrefix}core_sync_profile_modules` "
                . '(`profile_id`, `source_module`, `target_module`, `direction`, `is_active`, `sync_sub_entities`) '
                . 'VALUES (:pid, :smod, :tmod, :dir, 1, 1)'
            );
            $stmtFallback->execute([
                ':pid'  => $profileId,
                ':smod' => $sourceModule,
                ':tmod' => $targetModule,
                ':dir'  => $direction,
            ]);
        }

        return (int) $this->pdo->lastInsertId();
    }

    /** {@inheritdoc} */
    public function deleteModulePair(int $profileId, int $moduleId): void
    {
        $panelPrefix = AppTier::panel()->prefix();
        $stmt = $this->pdo->prepare(
            "DELETE FROM `{$panelPrefix}core_sync_profile_modules` " . self::WHERE_MODULE_AND_PROFILE
        );
        $stmt->execute([':mid' => $moduleId, ':pid' => $profileId]);
    }

    /** {@inheritdoc} */
    public function insertFieldMapping(
        int $moduleId,
        string $srcField,
        string $dstField,
        string $transType,
        ?string $transRule = null,
        int $isBidirectional = 1,
        ?int $profileId = null
    ): void {
        $panelPrefix = AppTier::panel()->prefix();
        if ($profileId !== null) {
            $stmt = $this->pdo->prepare(
                self::sqlInsertFields()
                . '(`profile_module_id`, `source_field`, `target_field`, `transformation_type`, '
                . '`transformation_rule`, `is_bidirectional`) '
                . 'SELECT :pmid, :src, :dst, :type, :rule, :bi '
                . 'WHERE EXISTS ('
                . "SELECT 1 FROM `{$panelPrefix}core_sync_profile_modules` " . self::WHERE_MODULE_AND_PROFILE . ')'
            );
            $stmt->execute([
                ':pmid' => $moduleId,
                ':src'  => $srcField,
                ':dst'  => $dstField,
                ':type' => $transType,
                ':rule' => $transRule,
                ':bi'   => $isBidirectional,
                ':mid'  => $moduleId,
                ':pid'  => $profileId,
            ]);
            return;
        }

        $stmt = $this->pdo->prepare(
            self::sqlInsertFields()
            . '(`profile_module_id`, `source_field`, `target_field`, `transformation_type`, '
            . '`transformation_rule`, `is_bidirectional`) '
            . 'VALUES (:pmid, :src, :dst, :type, :rule, :bi)'
        );
        $stmt->execute([
            ':pmid' => $moduleId,
            ':src'  => $srcField,
            ':dst'  => $dstField,
            ':type' => $transType,
            ':rule' => $transRule,
            ':bi'   => $isBidirectional,
        ]);
    }

    /** {@inheritdoc} */
    public function deleteFieldMapping(int $fieldId, ?int $profileId = null): void
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($profileId !== null) {
            $stmt = $this->pdo->prepare(
                "DELETE FROM `{$panelPrefix}core_sync_profile_fields` WHERE `id` = :fid "
                . 'AND `profile_module_id` IN ('
                . "SELECT `id` FROM `{$panelPrefix}core_sync_profile_modules` WHERE `profile_id` = :pid)"
            );
            $stmt->execute([':fid' => $fieldId, ':pid' => $profileId]);
            return;
        }

        $stmt = $this->pdo->prepare("DELETE FROM `{$panelPrefix}core_sync_profile_fields` WHERE `id` = :fid");
        $stmt->execute([':fid' => $fieldId]);
    }

    /** {@inheritdoc} */
    public function toggleFieldDirection(int $fieldId, ?int $profileId = null): void
    {
        $panelPrefix = AppTier::panel()->prefix();
        if ($profileId !== null) {
            $stmt = $this->pdo->prepare(
                "UPDATE `{$panelPrefix}core_sync_profile_fields` SET `is_bidirectional` = 1 - `is_bidirectional` "
                . 'WHERE `id` = :fid AND `profile_module_id` IN ('
                . "SELECT `id` FROM `{$panelPrefix}core_sync_profile_modules` WHERE `profile_id` = :pid)"
            );
            $stmt->execute([':fid' => $fieldId, ':pid' => $profileId]);
            return;
        }

        $stmt = $this->pdo->prepare(
            "UPDATE `{$panelPrefix}core_sync_profile_fields` SET `is_bidirectional` = 1 - `is_bidirectional` "
                . "WHERE `id` = :fid"
        );
        $stmt->execute([':fid' => $fieldId]);
    }
}
