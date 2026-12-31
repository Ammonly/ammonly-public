<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Sharing\Domain\Model\SharingFieldPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Idempotently provisions canonical ownership columns (`owner`, `shared_with`, `created_by`),
 * field metadata (`7004`, `7005`, `7009`), and baseline sharing policy rows across all registered tiers.
 */
final readonly class SystemOwnershipFieldProvisioner
{
    private const int UITYPE_OWNER = 7004;
    private const int UITYPE_CO_OWNERS = 7005;
    private const int UITYPE_SHARED_EMAILS = 7009;
    private const int SORT_OWNER = 910;
    private const int SORT_CO_OWNERS = 920;
    private const int SORT_SHARED_WITH = 925;
    private const int SORT_CREATED_BY = 930;
    private const string FIELD_OWNER = 'owner';
    private const string FIELD_CO_OWNERS = 'co_owners';
    private const string FIELD_SHARED_WITH = 'shared_with';
    private const string FIELD_CREATED_BY = 'created_by';

    /** @param array<string, array<string, bool>>|null $preloadedSchema */
    public static function synchronize(PDO $pdo, ?array $preloadedSchema = null): int
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $schemaMap = $preloadedSchema ?? TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver);
        $provisioned = 0;
        foreach (TierRegistry::all() as $desc) {
            $provisioned += self::provisionForTier($pdo, $desc->prefix, $desc->id, $driver, $schemaMap);
            $fldTbl = $desc->prefix . 'core_field_records';
            if (isset($schemaMap[$fldTbl]['is_shared'])) {
                $qFld = SqlIdentifierValidator::quote($fldTbl);
                TierCatalogTableSyncHelper::execSafe($pdo, "UPDATE {$qFld} SET `is_shared` = 0 WHERE `is_shared` != 0");
            }
        }

        return $provisioned;
    }

    /** @param array<string, bool> $existingCols @return list<string> */
    public static function buildColumnAlterClauses(string $tableName, array $existingCols, string $driver): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName, 'table_name');
        $idxSuffix = substr(preg_replace('/\W/', '', $safeTable) ?: 'tbl', 0, 40);
        $clauses = [];
        if (!isset($existingCols[self::FIELD_OWNER])) {
            if ($driver === 'sqlite') {
                $clauses[] = sprintf('ALTER TABLE "%s" ADD COLUMN owner INTEGER NOT NULL DEFAULT 1', $safeTable);
            } else {
                $clauses[] = 'ADD COLUMN `owner` INT(10) UNSIGNED NOT NULL DEFAULT 1';
                $clauses[] = sprintf('ADD INDEX `idx_%s_owner` (`owner`)', $idxSuffix);
            }
        }
        if (!isset($existingCols[self::FIELD_CREATED_BY])) {
            if ($driver === 'sqlite') {
                $clauses[] = sprintf('ALTER TABLE "%s" ADD COLUMN created_by INTEGER NOT NULL DEFAULT 1', $safeTable);
            } else {
                $clauses[] = 'ADD COLUMN `created_by` INT(10) UNSIGNED NOT NULL DEFAULT 1';
                $clauses[] = sprintf('ADD INDEX `idx_%s_created_by` (`created_by`)', $idxSuffix);
            }
        }
        if (!isset($existingCols[self::FIELD_SHARED_WITH])) {
            $clauses[] = $driver === 'sqlite'
                ? sprintf('ALTER TABLE "%s" ADD COLUMN shared_with TEXT DEFAULT NULL', $safeTable)
                : 'ADD COLUMN `shared_with` JSON DEFAULT NULL';
        }

        return $clauses;
    }

    /** @param array<string, array<string, bool>> $schemaMap */
    private static function provisionForTier(
        PDO $pdo, string $prefix, int $tierId, string $driver, array &$schemaMap
    ): int {
        $modulesTable = $prefix . 'core_module_records';
        $fieldsTable = $prefix . 'core_field_records';
        $sectionsTable = $prefix . 'core_section_records';
        $policyTable = $prefix . 'core_sharing_field_policies';

        if (!isset($schemaMap[$modulesTable]) || !isset($schemaMap[$fieldsTable])) {
            return 0;
        }

        $hasPolicyTable = isset($schemaMap[$policyTable]);
        $tier = AppTier::requireFromPrefix($prefix);
        $modules = SystemSharedFieldProvisioner::fetchCrudModules($pdo, $modulesTable);
        $existingFields = self::preloadExistingOwnershipFields($pdo, $fieldsTable);
        $sectionMap = isset($schemaMap[$sectionsTable])
            ? SystemSharedFieldProvisioner::preloadSystemSections($pdo, $sectionsTable)
            : [];

        foreach ($modules as $mod) {
            $tableName = trim((string) ($mod['table_name'] ?? ''));
            $moduleId = (int) ($mod['id'] ?? 0);
            if ($moduleId <= 0 || !SqlIdentifierValidator::isValid($tableName) || !isset($schemaMap[$tableName])) {
                continue;
            }
            self::ensureOwnershipColumns($pdo, $tableName, $driver, $schemaMap);
            self::ensureSiblingTierOwnershipColumns($pdo, $prefix, $tableName, $driver, $schemaMap);
        }

        return self::persistOwnershipMetadata($pdo, $modules, $schemaMap, [
            'fields_table'    => $fieldsTable,
            'policy_table'    => $hasPolicyTable ? $policyTable : null,
            'tier_id'         => $tierId,
            'policy_flags'    => self::resolvePolicyFlags($tier),
            'users_table'     => $tier->usersTable(),
            'users_module'    => $tier->usersModuleName(),
            'driver'          => $driver,
            'existing_fields' => $existingFields,
            'section_map'     => $sectionMap,
        ]);
    }

    /**
     * @param list<array<string, mixed>> $modules
     * @param array<string, array<string, bool>> $schemaMap
     * @param array{
     *     fields_table: string, policy_table: ?string, tier_id: int, policy_flags: array{0: int, 1: int, 2: int},
     *     users_table: string, users_module: string, driver: string,
     *     existing_fields: array<int, array<string, bool>>, section_map: array<int, int>
     * } $ctx
     */
    private static function persistOwnershipMetadata(PDO $pdo, array $modules, array $schemaMap, array $ctx): int
    {
        $specs = self::buildOwnershipFieldSpecs($ctx['users_table'], $ctx['users_module']);
        $existingFields = $ctx['existing_fields'];
        $count = 0;
        $startedTx = false;
        try {
            if (!$pdo->inTransaction()) { $startedTx = $pdo->beginTransaction(); }
            $fieldStmt = self::prepareFieldInsert($pdo, $ctx['fields_table']);
            $policyStmt = $ctx['policy_table'] !== null
                ? self::preparePolicyInsert($pdo, $ctx['policy_table'], $ctx['driver']) : null;
            $stmts = ['field' => $fieldStmt, 'policy' => $policyStmt];
            $runCtx = [
                'specs' => $specs, 'section_map' => $ctx['section_map'],
                'tier_id' => $ctx['tier_id'], 'policy_flags' => $ctx['policy_flags'],
            ];
            foreach ($modules as $mod) {
                $count += self::persistSingleModuleOwnership($mod, $schemaMap, $existingFields, $runCtx, $stmts);
            }
            if ($ctx['policy_table'] !== null) {
                self::convergeInternalOnlyModulePolicies($pdo, $ctx['policy_table'], $schemaMap);
            }
            if ($startedTx && $pdo->inTransaction()) { $pdo->commit(); }
        } catch (PDOException $e) {
            if ($startedTx && $pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('[SystemOwnershipFieldProvisioner] Metadata notice: ' . $e->getMessage());
        }

        return $count;
    }

    /** @return list<array{key: string, label: string, uitype: int, sort: int, users: ?string, rel_mod: ?string}> */
    private static function buildOwnershipFieldSpecs(string $usersTable, string $usersModule): array
    {
        return [
            ['key' => self::FIELD_OWNER, 'label' => 'Owner', 'uitype' => self::UITYPE_OWNER,
                'sort' => self::SORT_OWNER, 'users' => $usersTable, 'rel_mod' => $usersModule],
            ['key' => self::FIELD_CO_OWNERS, 'label' => 'Co-owners', 'uitype' => self::UITYPE_CO_OWNERS,
                'sort' => self::SORT_CO_OWNERS, 'users' => $usersTable, 'rel_mod' => $usersModule],
            ['key' => self::FIELD_SHARED_WITH, 'label' => 'Shared With', 'uitype' => self::UITYPE_SHARED_EMAILS,
                'sort' => self::SORT_SHARED_WITH, 'users' => null, 'rel_mod' => null],
            ['key' => self::FIELD_CREATED_BY, 'label' => 'Created By', 'uitype' => self::UITYPE_OWNER,
                'sort' => self::SORT_CREATED_BY, 'users' => $usersTable, 'rel_mod' => $usersModule],
        ];
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function resolvePolicyFlags(AppTier $tier): array
    {
        if ($tier->isControlPlane()) {
            return [1, 1, 0];
        }
        if ($tier->isWorkloadTier() && !$tier->descriptor()->exposesGuestPlane()) {
            return [1, 1, 1];
        }

        return [1, 0, 1];
    }

    /**
     * @param array<string, mixed>               $mod
     * @param array<string, array<string, bool>> $schemaMap
     * @param array<int, array<string, bool>>    $existingFields
     * @param array{
     *     specs: list<array{key: string, label: string, uitype: int, sort: int, users: ?string, rel_mod: ?string}>,
     *     section_map: array<int, int>, tier_id: int, policy_flags: array{0: int, 1: int, 2: int}
     * } $runCtx
     * @param array{field: ?PDOStatement, policy: ?PDOStatement} $stmts
     */
    private static function persistSingleModuleOwnership(
        array $mod, array $schemaMap, array &$existingFields, array $runCtx, array $stmts
    ): int {
        $tableName = trim((string) ($mod['table_name'] ?? ''));
        $moduleName = trim((string) ($mod['name'] ?? ''));
        $moduleId = (int) ($mod['id'] ?? 0);
        if ($moduleId <= 0 || $moduleName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return 0;
        }
        $inserted = 0;
        if (isset($schemaMap[$tableName]) && $stmts['field'] instanceof PDOStatement) {
            $sectionId = $runCtx['section_map'][$moduleId] ?? null;
            $alias = trim((string) ($mod['table_alias'] ?? ''));
            foreach ($runCtx['specs'] as $spec) {
                if (isset($existingFields[$moduleId][$spec['key']])) {
                    continue;
                }
                $existingFields[$moduleId][$spec['key']] = true;
                $inserted += self::executeFieldInsert($stmts['field'], $moduleId, $sectionId, $alias, $spec);
            }
        }
        if ($stmts['policy'] instanceof PDOStatement) {
            $flags = $runCtx['policy_flags'];
            $sharedFlag = SharingFieldPolicy::isInternalOnlyModule($moduleName) ? 0 : $flags[2];
            $stmts['policy']->execute([
                ':tid' => $runCtx['tier_id'], ':mid' => $moduleId, ':mname' => $moduleName,
                ':own' => $flags[0], ':co' => $flags[1], ':sh' => $sharedFlag,
            ]);
        }

        return $inserted;
    }

    private static function prepareFieldInsert(PDO $pdo, string $fieldsTable): ?PDOStatement
    {
        $quotedTable = SqlIdentifierValidator::quote($fieldsTable);
        $stmt = $pdo->prepare(
            "INSERT INTO {$quotedTable} ("
            . '`module_id`, `section_id`, `field_key`, `column_expression`, `label`, `uitype_id`, '
            . '`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `is_readonly`, '
            . '`sort_order`, `relation_module`, `relation_table`, `relation_key`, `relation_label`, '
            . '`special_access`, `created_by`, `owner`) VALUES ('
            . ':mid, :sec, :fkey, :expr, :lbl, :ui, :srt, 1, 0, 0, :sys, :ro, :ord, '
            . ':rmod, :rtbl, :rkey, :rlbl, 1, 1, 1)'
        );

        return $stmt instanceof PDOStatement ? $stmt : null;
    }

    private static function preparePolicyInsert(PDO $pdo, string $policyTable, string $driver): ?PDOStatement
    {
        $quotedTable = SqlIdentifierValidator::quote($policyTable);
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $stmt = $pdo->prepare(
            "{$verb} {$quotedTable} "
            . '(`tier_id`, `module_id`, `module_name`, `enable_owner`, `enable_co_owners`, `enable_shared_with`) '
            . 'VALUES (:tid, :mid, :mname, :own, :co, :sh)'
        );

        return $stmt instanceof PDOStatement ? $stmt : null;
    }

    /** @param array<string, array<string, bool>> $schemaMap */
    private static function convergeInternalOnlyModulePolicies(PDO $pdo, string $policyTable, array $schemaMap): void
    {
        if (!isset($schemaMap[$policyTable]['enable_shared_with'])) {
            return;
        }
        $mods = SharingFieldPolicy::INTERNAL_ONLY_MODULES;
        $quoted = SqlIdentifierValidator::quote($policyTable);
        $inPlaceholders = implode(', ', array_fill(0, count($mods), '?'));
        $guard = isset($schemaMap[$policyTable]['updated_by']) ? ' AND `updated_by` IS NULL' : '';
        $stmt = $pdo->prepare(
            "UPDATE {$quoted} SET `enable_shared_with` = 0 "
            . "WHERE `module_name` IN ({$inPlaceholders}) AND `enable_shared_with` != 0{$guard}"
        );
        if ($stmt instanceof PDOStatement) {
            $stmt->execute($mods);
        }
    }

    /** @param array{key: string, label: string, uitype: int, sort: int, users: ?string, rel_mod: ?string} $spec */
    private static function executeFieldInsert(
        PDOStatement $stmt, int $moduleId, ?int $sectionId, string $alias, array $spec
    ): int {
        $expr = ($alias !== '' && SqlIdentifierValidator::isValid($alias)) ? "{$alias}.{$spec['key']}" : $spec['key'];
        $usersTable = $spec['users'];
        $isCreatedBy = $spec['key'] === self::FIELD_CREATED_BY ? 1 : 0;
        $isSortable = ($spec['key'] === self::FIELD_OWNER || $isCreatedBy === 1) ? 1 : 0;
        $ok = $stmt->execute([
            ':mid' => $moduleId, ':sec' => $sectionId, ':fkey' => $spec['key'], ':expr' => $expr,
            ':lbl' => $spec['label'], ':ui' => $spec['uitype'], ':srt' => $isSortable,
            ':sys' => $isCreatedBy, ':ro' => $isCreatedBy, ':ord' => $spec['sort'],
            ':rmod' => $spec['rel_mod'], ':rtbl' => $usersTable,
            ':rkey' => $usersTable !== null ? 'id' : null, ':rlbl' => $usersTable !== null ? 'username' : null,
        ]);

        return $ok ? 1 : 0;
    }

    /** @return array<int, array<string, bool>> */
    private static function preloadExistingOwnershipFields(PDO $pdo, string $fieldsTable): array
    {
        $quotedTable = SqlIdentifierValidator::quote($fieldsTable);
        try {
            $stmt = $pdo->query(
                "SELECT `module_id`, `field_key` FROM {$quotedTable} "
                . "WHERE `field_key` IN ('owner', 'co_owners', 'shared_with', 'created_by')"
            );
            if (!$stmt instanceof PDOStatement) {
                return [];
            }
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (isset($row['module_id'], $row['field_key'])) {
                    $map[(int) $row['module_id']][(string) $row['field_key']] = true;
                }
            }
            return $map;
        } catch (PDOException $e) {
            error_log($e->getMessage());
            return [];
        }
    }

    /** @param array<string, array<string, bool>> $schemaMap */
    private static function ensureSiblingTierOwnershipColumns(
        PDO $pdo, string $prefix, string $tableName, string $driver, array &$schemaMap
    ): void {
        if ($prefix !== AppTier::controlPlane()->prefix() || TierRegistry::extractTablePrefix($tableName) !== $prefix) {
            return;
        }
        foreach (TierRegistry::workloadPrefixes() as $siblingPfx) {
            $siblingTable = TierRegistry::replaceTablePrefix($tableName, $siblingPfx);
            if (isset($schemaMap[$siblingTable])) {
                self::ensureOwnershipColumns($pdo, $siblingTable, $driver, $schemaMap);
            }
        }
    }

    /** @param array<string, array<string, bool>> $schemaMap */
    private static function ensureOwnershipColumns(
        PDO $pdo, string $tableName, string $driver, array &$schemaMap
    ): void {
        $clauses = self::buildColumnAlterClauses($tableName, $schemaMap[$tableName] ?? [], $driver);
        if ($clauses === []) {
            return;
        }
        if ($driver === 'sqlite') {
            $allOk = true;
            foreach ($clauses as $ddl) {
                if (!self::execQuietly($pdo, $ddl)) {
                    $allOk = false;
                }
            }
            if (!$allOk) {
                return;
            }
        } else {
            $quoted = SqlIdentifierValidator::quote($tableName);
            if (!self::execQuietly($pdo, sprintf('ALTER TABLE %s %s', $quoted, implode(', ', $clauses)))) {
                return;
            }
        }
        $schemaMap[$tableName][self::FIELD_OWNER] = true;
        $schemaMap[$tableName][self::FIELD_SHARED_WITH] = true;
        $schemaMap[$tableName][self::FIELD_CREATED_BY] = true;
    }

    private static function execQuietly(PDO $pdo, string $ddl): bool
    {
        try {
            $pdo->exec($ddl);
            return true;
        } catch (PDOException $e) {
            error_log('[SystemOwnershipFieldProvisioner] DDL notice: ' . $e->getMessage());
            return false;
        }
    }
}
