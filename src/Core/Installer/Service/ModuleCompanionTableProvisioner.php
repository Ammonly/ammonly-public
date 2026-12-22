<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\ModuleBuilder\Application\Service\PhysicalTableDdlBuilder;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Idempotently provisions dedicated per-module companion tables (`_co_owners`, `_relations`,
 * `_favorites`, `_shared`) across all registered tiers so record-level joins stay module-isolated.
 */
final readonly class ModuleCompanionTableProvisioner
{
    private const int UITYPE_POLYMORPHIC = 7008;
    private const int UITYPE_SHARED_EMAILS = 7009;

    /**
     * @param array<string, array<string, bool>>|null $preloadedSchema
     */
    public static function synchronize(PDO $pdo, ?array $preloadedSchema = null): int
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $isSqlite = $driver === 'sqlite';
        $schemaMap = $preloadedSchema ?? TierCatalogTableSyncHelper::loadTableColumnsMap($pdo, $driver);
        $ddlBuilder = new PhysicalTableDdlBuilder();
        $created = 0;

        foreach (TierRegistry::all() as $desc) {
            $created += self::provisionForTier($pdo, $desc->prefix, $isSqlite, $ddlBuilder, $schemaMap);
        }

        return $created;
    }

    /**
     * @param array<string, array<string, bool>> $schemaMap
     */
    private static function provisionForTier(
        PDO $pdo,
        string $prefix,
        bool $isSqlite,
        PhysicalTableDdlBuilder $ddlBuilder,
        array &$schemaMap,
    ): int {
        $modulesTable = $prefix . 'core_module_records';
        $fieldsTable = $prefix . 'core_field_records';
        if (!isset($schemaMap[$modulesTable]) || !isset($schemaMap[$fieldsTable])) {
            return 0;
        }

        $modules = SystemSharedFieldProvisioner::fetchCrudModules($pdo, $modulesTable);
        $uitypesByModule = self::preloadModuleUiTypes($pdo, $fieldsTable);
        $created = 0;

        foreach ($modules as $mod) {
            $tableName = trim((string) ($mod['table_name'] ?? ''));
            $moduleId = (int) ($mod['id'] ?? 0);
            if (!self::isProvisionableModuleTable($moduleId, $tableName, $schemaMap)) {
                continue;
            }
            $pkSqlType = $isSqlite ? 'INT UNSIGNED' : self::resolveMysqlPkSqlType($pdo, $tableName);
            $modUiTypes = $uitypesByModule[$moduleId] ?? [];
            $created += self::ensureCompanion(
                $pdo,
                $tableName . '_co_owners',
                static fn(): string => $ddlBuilder->buildCreateCoOwnersTableDdl($tableName, $isSqlite, $pkSqlType),
                $schemaMap
            );
            $created += self::ensureCompanion(
                $pdo,
                $tableName . '_favorites',
                static fn(): string => $ddlBuilder->buildCreateFavoritesTableDdl($tableName, $isSqlite, $pkSqlType),
                $schemaMap
            );
            $created += self::ensureCompanion(
                $pdo,
                $tableName . '_reads',
                static fn(): string => $ddlBuilder->buildCreateReadsTableDdl($tableName, $isSqlite, $pkSqlType),
                $schemaMap
            );
            if (isset($modUiTypes[self::UITYPE_SHARED_EMAILS]) || isset($schemaMap[$tableName]['shared_with'])) {
                $created += self::ensureCompanion(
                    $pdo,
                    $tableName . '_shared',
                    static fn(): string => $ddlBuilder->buildCreateSharedEmailsTableDdl(
                        $tableName,
                        $isSqlite,
                        $pkSqlType
                    ),
                    $schemaMap
                );
            }
            if (isset($modUiTypes[self::UITYPE_POLYMORPHIC])) {
                $created += self::ensureCompanion(
                    $pdo,
                    $tableName . '_relations',
                    static fn(): string => $ddlBuilder->buildCreateRelationsTableDdl(
                        $tableName,
                        $isSqlite,
                        $pkSqlType
                    ),
                    $schemaMap
                );
            }
        }

        return $created;
    }

    /** @param array<string, array<string, bool>> $schemaMap */
    private static function isProvisionableModuleTable(int $moduleId, string $tableName, array $schemaMap): bool
    {
        return $moduleId > 0
            && $tableName !== ''
            && strlen($tableName) <= PhysicalTableDdlBuilder::MAX_BASE_TABLE_NAME_LENGTH
            && SqlIdentifierValidator::isValid($tableName)
            && isset($schemaMap[$tableName]['id']);
    }

    /**
     * @param callable(): string                 $ddlFactory
     * @param array<string, array<string, bool>> $schemaMap
     */
    private static function ensureCompanion(
        PDO $pdo,
        string $companionTable,
        callable $ddlFactory,
        array &$schemaMap,
    ): int {
        if (isset($schemaMap[$companionTable])) {
            return 0;
        }

        try {
            $pdo->exec($ddlFactory());
            $schemaMap[$companionTable] = ['record_id' => true];
            TierCatalogTableSyncHelper::registerBaseTable($pdo, $companionTable);

            return 1;
        } catch (PDOException $e) {
            error_log('[ModuleCompanionTableProvisioner] Skipped ' . $companionTable . ': ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<int, array<int, bool>> */
    private static function preloadModuleUiTypes(PDO $pdo, string $fieldsTable): array
    {
        $quoted = SqlIdentifierValidator::quote($fieldsTable);
        try {
            $stmt = $pdo->query(
                "SELECT `module_id`, `uitype_id` FROM {$quoted} WHERE `uitype_id` IN (5002, 7008, 7009)"
            );
            if (!$stmt instanceof PDOStatement) {
                return [];
            }
            $map = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $map[(int) ($row['module_id'] ?? 0)][(int) ($row['uitype_id'] ?? 0)] = true;
            }

            return $map;
        } catch (PDOException $e) {
            error_log($e->getMessage());

            return [];
        }
    }

    private static function resolveMysqlPkSqlType(PDO $pdo, string $tableName): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $tableName);
        $colType = strtoupper(trim((string) ($cols['id']['type'] ?? '')));
        if ($colType === '') {
            return 'INT UNSIGNED';
        }
        $width = match (true) {
            str_contains($colType, 'TINYINT')   => 'TINYINT',
            str_contains($colType, 'SMALLINT')  => 'SMALLINT',
            str_contains($colType, 'MEDIUMINT') => 'MEDIUMINT',
            str_contains($colType, 'BIGINT')    => 'BIGINT',
            default                             => 'INT',
        };

        return str_contains($colType, 'UNSIGNED') ? ($width . ' UNSIGNED') : $width;
    }
}
