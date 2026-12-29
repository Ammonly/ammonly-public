<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Pure domain contract for metadata cache compilation reads and physical field / line-items DDL synchronization.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface EngineMetadataAndDdlRepositoryInterface
{
    /**
     * Fetches raw catalog tables required to compile standalone OPcache tier metadata snapshots.
     *
     * @return array{
     *     module_rows: list<array<string, mixed>>,
     *     section_rows: list<array<string, mixed>>,
     *     field_rows: list<array<string, mixed>>,
     *     filter_rows: list<array<string, mixed>>,
     *     picklist_value_rows: list<array<string, mixed>>,
     *     uitype_rows: list<array<string, mixed>>,
     *     relation_1m_rows: list<array<string, mixed>>,
     *     widget_rows: list<array<string, mixed>>
     * }
     */
    public function fetchRawCompiledMetadataTables(
        ?int $resolvedTier,
        string $coOwnerFilterSelect,
    ): array;

    /**
     * Resolves physical `table_name` for `$moduleId` from `{prefix}core_module_records`.
     */
    public function findModuleTableNameById(int $moduleId): string;

    /**
     * Resolves physical `db_type` for `$uitypeId` from `{prefix}core_uitype_records`.
     */
    public function findUiTypeDbTypeById(int $uitypeId): ?string;

    /**
     * Executes `ALTER TABLE ... ADD COLUMN ... NULL` with safe SQLite type mapping and resets schema cache.
     */
    public function addNullableTableColumn(
        string $tableName,
        string $columnName,
        string $safeDbType,
        ?string $defaultValue,
    ): bool;

    /**
     * Applies a pre-validated schema DDL statement (`CREATE TABLE` / `ALTER TABLE`).
     */
    public function applySchemaDdl(string $ddlSql): void;
}
