<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Read-only persistence contract for resolving module record metadata, field catalogs,
 * and authorized single/list template context records.
 *
 * @package App\Core\Template\Domain\Repository
 */
interface TemplateRecordReadRepositoryInterface
{
    /**
     * Resolves the physical module record table and its column names for a tier prefix and module name.
     *
     * @return array{0: string, 1: list<string>}|null
     */
    public function resolveModuleTableAndColumns(string $tablePrefix, string $moduleName): ?array;

    /**
     * Fetches active field definitions (`field_key`, `label`, `category`) for a module's variable catalog.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fetchModuleFieldsCatalog(string $tablePrefix, string $moduleName): array;

    /**
     * Fetches a single record row projecting only `$selectableColumns` with optional lifecycle, company,
     * and owner scope predicates.
     *
     * @param list<string> $selectableColumns
     * @return array<string, mixed>|null
     */
    public function fetchAuthorizedRecordRow(
        string $table,
        array $selectableColumns,
        bool $requireSpecialAccess,
        int $recordId,
        ?int $companyScopeId = null,
        ?int $ownerScopeUserId = null,
    ): ?array;

    /**
     * Fetches a bounded list of record rows projecting only `$selectableColumns` with optional lifecycle,
     * ID filter, company, and owner scope predicates.
     *
     * @param list<string> $selectableColumns
     * @param array<int>   $recordIds
     * @return list<array<string, mixed>>
     */
    public function fetchAuthorizedRecordList(
        string $table,
        array $selectableColumns,
        bool $requireSpecialAccess,
        array $recordIds = [],
        ?int $companyScopeId = null,
        ?int $ownerScopeUserId = null,
        int $limit = 500,
    ): array;
}
