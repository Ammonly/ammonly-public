<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Manages physical SQL database table creation, rollback drops, and schema modifications (DDL).
 * Compatible with MySQL, MariaDB, and SQLite (for unit tests).
 *
 * @package App\Core\ModuleBuilder\Application\Service
 */
final class PhysicalTableManager
{
    public const int MAX_BASE_TABLE_NAME_LENGTH = PhysicalTableDdlBuilder::MAX_BASE_TABLE_NAME_LENGTH;

    private readonly PhysicalTableDdlBuilder $ddlBuilder;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $tablePrefix = '',
        private readonly ?MultiDbRouter $router = null,
        ?PhysicalTableDdlBuilder $ddlBuilder = null,
    ) {
        $this->ddlBuilder = $ddlBuilder ?? new PhysicalTableDdlBuilder();
    }

    private function resolveConnectionForTable(string $tableName): PDO
    {
        $tblPrefix = TierRegistry::extractTablePrefix(strtolower($tableName));
        if ($this->router !== null && $tblPrefix !== null) {
            $tier = AppTier::tryFromPrefix($tblPrefix);
            if ($tier !== null) {
                return $this->router->getConnectionForTier($tier);
            }
        }

        return $this->pdo;
    }

    private function resolveDdlConnectionForTable(string $tableName): PDO
    {
        $base = $this->resolveConnectionForTable($tableName);

        return FallbackPdoResolver::resolveSchemaAdminConnection($base) ?? $base;
    }

    public function resolveFullTableName(string $tableName): string
    {
        return $this->tablePrefix . $tableName;
    }

    public function tableExists(string $tableName): bool
    {
        $resolved = $this->resolveFullTableName($tableName);
        if (!empty($this->getExistingColumnNames($resolved))) {
            return true;
        }

        return !empty($this->getExistingColumnNames($tableName));
    }

    public function hasColumn(string $tableName, string $columnName): bool
    {
        $resolved = $this->resolveFullTableName($tableName);
        if (in_array(strtolower($columnName), $this->getExistingColumnNames($resolved), true)) {
            return true;
        }

        return in_array(strtolower($columnName), $this->getExistingColumnNames($tableName), true);
    }

    /** @param list<ModuleFieldDto> $fields */
    public function createTableIfNotExists(string $tableName, array $fields = []): string
    {
        $fullName = $this->resolveFullTableName($tableName);

        return $this->createTable(new ModuleDefinitionDto(
            basicInfo: new ModuleBasicInfoDto(name: $tableName, label: ucfirst($tableName), tableName: $fullName),
            fields: $fields
        ));
    }

    /**
     * @param list<ModuleFieldDto> $fields
     * @return list<string>
     */
    public function ensureColumnsExist(string $tableName, array $fields): array
    {
        $fullName = $this->resolveFullTableName($tableName);

        return $this->syncTableColumns(new ModuleDefinitionDto(
            basicInfo: new ModuleBasicInfoDto(name: $tableName, label: ucfirst($tableName), tableName: $fullName),
            fields: $fields
        ));
    }

    /**
     * Drops physical database table and its companion tables (`_co_owners`, `_relations`, `_favorites`, `_shared`).
     *
     * @param string $tableName Table name to drop.
     */
    public function dropTableIfExists(string $tableName): void
    {
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return;
        }

        $pdo = $this->resolveDdlConnectionForTable($tableName);
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $companions = [];
        foreach (['_relations', '_favorites', '_shared', '_co_owners', '_reads'] as $suffix) {
            $cand = $tableName . $suffix;
            if (SqlIdentifierValidator::isValid($cand)) {
                $companions[] = $cand;
            }
        }

        if ($isSqlite) {
            foreach ($companions as $comp) {
                $pdo->exec(sprintf('DROP TABLE IF EXISTS "%s"', $comp));
            }
            $pdo->exec(sprintf('DROP TABLE IF EXISTS "%s"', $tableName));
            \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::resetCache();
            return;
        }

        $dropTargets = array_map(
            static fn(string $t): string => SqlIdentifierValidator::quote($t),
            [...$companions, $tableName]
        );
        $pdo->exec('DROP TABLE IF EXISTS ' . implode(', ', $dropTargets));
        \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::resetCache();
    }

    /**
     * Creates physical SQL table and its companion tables for a new module.
     *
     * @return string Executed base table DDL statement.
     */
    public function createTable(ModuleDefinitionDto $definition): string
    {
        $tableName = $definition->basicInfo->tableName;
        $this->ddlBuilder->assertValidBaseTableName($tableName);

        $pdo = $this->resolveDdlConnectionForTable($tableName);
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $ddl = $this->ddlBuilder->buildCreateTableDdl($definition, $isSqlite, $pdo);

        $pdo->exec($ddl);
        try {
            $this->createCoOwnersTable($tableName, $isSqlite);
            $this->createReadsTable($tableName, $isSqlite);
            $this->ensureFieldDrivenCompanionTables($tableName, $definition->fields, $isSqlite);
        } catch (\Exception $e) {
            $this->dropTableIfExists($tableName);
            throw $e;
        }
        \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::resetCache();

        return $ddl;
    }

    /**
     * Creates dedicated co-owners relational table for a given module table.
     *
     * @return string Executed DDL statement.
     */
    public function createCoOwnersTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateCoOwnersTableDdl($tableName, $isSqlite);
        $this->resolveDdlConnectionForTable($tableName)->exec($ddl);

        return $ddl;
    }

    public function createRelationsTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateRelationsTableDdl($tableName, $isSqlite);
        $this->resolveDdlConnectionForTable($tableName)->exec($ddl);

        return $ddl;
    }

    public function createFavoritesTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateFavoritesTableDdl($tableName, $isSqlite);
        $this->resolveDdlConnectionForTable($tableName)->exec($ddl);

        return $ddl;
    }

    public function createReadsTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateReadsTableDdl($tableName, $isSqlite);
        $this->resolveDdlConnectionForTable($tableName)->exec($ddl);

        return $ddl;
    }

    public function createSharedEmailsTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateSharedEmailsTableDdl($tableName, $isSqlite);
        $this->resolveDdlConnectionForTable($tableName)->exec($ddl);

        return $ddl;
    }

    /** @param list<ModuleFieldDto> $fields */
    private function ensureFieldDrivenCompanionTables(string $tableName, array $fields, bool $isSqlite): void
    {
        $needsRelations = false;
        $needsFavorites = false;
        $needsShared = false;
        foreach ($fields as $field) {
            $ut = strtolower($field->uitypeName);
            $utId = (int) ($field->uitypeId ?? 0);
            if ($ut === 'relation_polymorphic' || $utId === 7008) {
                $needsRelations = true;
            } elseif ($ut === 'favorite' || $utId === 5002 || strtolower($field->fieldKey) === 'is_favorite') {
                $needsFavorites = true;
            } elseif ($ut === 'shared_emails' || $utId === 7009 || strtolower($field->fieldKey) === 'shared_with') {
                $needsShared = true;
            }
        }
        if ($needsRelations) {
            $this->createRelationsTable($tableName, $isSqlite);
        }
        if ($needsFavorites) {
            $this->createFavoritesTable($tableName, $isSqlite);
        }
        if ($needsShared) {
            $this->createSharedEmailsTable($tableName, $isSqlite);
        }
    }

    /**
     * Checks existing physical columns and applies delta ALTER TABLE statements for new fields.
     *
     * @return list<string> List of executed ALTER TABLE statements.
     */
    public function syncTableColumns(ModuleDefinitionDto $definition): array
    {
        $tableName = $definition->basicInfo->tableName;
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }

        $pdo = $this->resolveDdlConnectionForTable($tableName);
        $existingColumns = $this->getExistingColumnNames($tableName);
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $executedSqls = [];

        foreach ($definition->fields as $field) {
            if ($this->ddlBuilder->isNonPhysicalField($field)) {
                continue;
            }
            $colName = strtolower($field->fieldKey);
            if (in_array($colName, $existingColumns, true)) {
                continue;
            }

            $colDef = $this->ddlBuilder->buildColumnDefinition($field, $isSqlite, $pdo);
            $sql = sprintf(
                'ALTER TABLE %s ADD COLUMN %s',
                $isSqlite ? "\"{$tableName}\"" : "`{$tableName}`",
                $colDef
            );
            $pdo->exec($sql);
            $executedSqls[] = $sql;
            $existingColumns[] = $colName;
        }

        if (strlen($tableName) <= self::MAX_BASE_TABLE_NAME_LENGTH) {
            $this->ensureFieldDrivenCompanionTables($tableName, $definition->fields, $isSqlite);
        }

        if ($executedSqls !== []) {
            \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::resetCache();
        }

        return $executedSqls;
    }

    /**
     * Returns list of lowercase existing column names from physical table.
     *
     * @return list<string>
     */
    public function getExistingColumnNames(string $tableName): array
    {
        if (!SqlIdentifierValidator::isValid($tableName)) {
            return [];
        }

        $pdo = $this->resolveDdlConnectionForTable($tableName);
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return $driver === 'sqlite'
            ? $this->fetchSqliteColumnNames($pdo, $tableName)
            : $this->fetchMysqlColumnNames($pdo, $tableName);
    }

    /** @return list<string> */
    private function fetchSqliteColumnNames(PDO $pdo, string $tableName): array
    {
        $columns = [];
        $stmt = $pdo->query("PRAGMA table_info(\"{$tableName}\")");
        if ($stmt !== false) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $columns[] = strtolower((string) $row['name']);
            }
        }

        return $columns;
    }

    /** @return list<string> */
    private function fetchMysqlColumnNames(PDO $pdo, string $tableName): array
    {
        $columns = [];
        $safeName = SqlIdentifierValidator::quote($tableName);
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM {$safeName}");
            if ($stmt !== false) {
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $columns[] = strtolower((string) $row['Field']);
                }
            }
        } catch (\PDOException $e) {
            error_log($e->getMessage());
            return [];
        }

        return $columns;
    }
}
