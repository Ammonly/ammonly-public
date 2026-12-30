<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\MultiDbRouter;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleDefinitionDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Repository\PhysicalTableRepositoryInterface;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlPhysicalTableRepository;
use Exception;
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

    private readonly PhysicalTableRepositoryInterface $repository;
    private readonly PhysicalTableDdlBuilder $ddlBuilder;

    public function __construct(
        PDO|PhysicalTableRepositoryInterface $pdo,
        private readonly string $tablePrefix = '',
        ?MultiDbRouter $router = null,
        ?PhysicalTableDdlBuilder $ddlBuilder = null,
    ) {
        $this->repository = $pdo instanceof PhysicalTableRepositoryInterface
            ? $pdo
            : new SqlPhysicalTableRepository($pdo, $router);
        $this->ddlBuilder = $ddlBuilder ?? new PhysicalTableDdlBuilder();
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
     */
    public function dropTableIfExists(string $tableName): void
    {
        if ($tableName === '' || !SqlIdentifierValidator::isValid($tableName)) {
            return;
        }

        $companions = [];
        foreach (['_relations', '_favorites', '_shared', '_co_owners', '_reads'] as $suffix) {
            $cand = $tableName . $suffix;
            if (SqlIdentifierValidator::isValid($cand)) {
                $companions[] = $cand;
            }
        }
        $this->repository->dropTableAndCompanions($tableName, $companions);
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

        $isSqlite = $this->repository->isSqliteDriver($tableName);
        $quoter = fn(string $val): string => $this->repository->quoteStringLiteral($tableName, $val);
        $ddl = $this->ddlBuilder->buildCreateTableDdl($definition, $isSqlite, $quoter);

        $this->repository->executeDdl($tableName, $ddl);
        try {
            $this->createCoOwnersTable($tableName, $isSqlite);
            $this->createReadsTable($tableName, $isSqlite);
            $this->ensureFieldDrivenCompanionTables($tableName, $definition->fields, $isSqlite);
        } catch (Exception $e) {
            $this->dropTableIfExists($tableName);
            throw $e;
        }
        SqlTableSchemaHelper::resetCache();

        return $ddl;
    }

    /**
     * Creates dedicated co-owners relational table for a given module table.
     */
    public function createCoOwnersTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateCoOwnersTableDdl($tableName, $isSqlite);
        $this->repository->executeDdl($tableName, $ddl);

        return $ddl;
    }

    public function createRelationsTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateRelationsTableDdl($tableName, $isSqlite);
        $this->repository->executeDdl($tableName, $ddl);

        return $ddl;
    }

    public function createFavoritesTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateFavoritesTableDdl($tableName, $isSqlite);
        $this->repository->executeDdl($tableName, $ddl);

        return $ddl;
    }

    public function createReadsTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateReadsTableDdl($tableName, $isSqlite);
        $this->repository->executeDdl($tableName, $ddl);

        return $ddl;
    }

    public function createSharedEmailsTable(string $tableName, bool $isSqlite): string
    {
        $ddl = $this->ddlBuilder->buildCreateSharedEmailsTableDdl($tableName, $isSqlite);
        $this->repository->executeDdl($tableName, $ddl);

        return $ddl;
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

        $existingColumns = $this->getExistingColumnNames($tableName);
        $isSqlite = $this->repository->isSqliteDriver($tableName);
        $quoter = fn(string $val): string => $this->repository->quoteStringLiteral($tableName, $val);
        $executedSqls = [];

        foreach ($definition->fields as $field) {
            if ($this->ddlBuilder->isNonPhysicalField($field)) {
                continue;
            }
            $colName = strtolower($field->fieldKey);
            if (in_array($colName, $existingColumns, true)) {
                continue;
            }

            $colDef = $this->ddlBuilder->buildColumnDefinition($field, $isSqlite, $quoter);
            $sql = sprintf(
                'ALTER TABLE %s ADD COLUMN %s',
                $isSqlite ? "\"{$tableName}\"" : "`{$tableName}`",
                $colDef
            );
            $this->repository->executeDdl($tableName, $sql);
            $executedSqls[] = $sql;
            $existingColumns[] = $colName;
        }

        if (strlen($tableName) <= self::MAX_BASE_TABLE_NAME_LENGTH) {
            $this->ensureFieldDrivenCompanionTables($tableName, $definition->fields, $isSqlite);
        }

        if ($executedSqls !== []) {
            SqlTableSchemaHelper::resetCache();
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
        return $this->repository->getExistingColumnNames($tableName);
    }

    /** @param list<ModuleFieldDto> $fields */
    private function ensureFieldDrivenCompanionTables(string $tableName, array $fields, bool $isSqlite): void
    {
        $needsRelations = false;
        $needsFavorites = false;
        $needsShared = false;
        foreach ($fields as $field) {
            $resolved = UiTypeId::tryFrom((int) ($field->uitypeId ?? 0))
                ?? UiTypeId::tryFromSlugOrCode($field->uitypeName);
            $fieldKey = strtolower($field->fieldKey);
            if ($resolved === UiTypeId::RelationPolymorphic) {
                $needsRelations = true;
            } elseif ($resolved === UiTypeId::Favorite || $fieldKey === 'is_favorite') {
                $needsFavorites = true;
            } elseif ($resolved === UiTypeId::SharedEmails || $fieldKey === 'shared_with') {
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
}
