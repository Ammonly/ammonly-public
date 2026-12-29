<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for 360° Record Timeline stream hydration, author identity resolution, and audit metadata.
 *
 * @package App\Core\RecordWidget\Domain\Repository
 */
interface RecordTimelineQueryRepositoryInterface
{
    /**
     * Resolves display names and usernames for a batch of author IDs within the active company security clause.
     *
     * @param list<int>            $authorIds
     * @param array<string, mixed> $companyParams
     * @return array<int, array{name: string, username: string}>
     */
    public function findAuthorIdentities(
        string $usersTable,
        array $authorIds,
        string $companySuffix,
        array $companyParams,
    ): array;

    /**
     * Resolves the physical `table_name` of an active module (`special_access = 1`) from `{prefix}core_module_records`.
     */
    public function findActiveModuleTableName(string $coreModuleTable, string $moduleName): string;

    /**
     * Resolves the numeric `id` of a module by slug from `{prefix}core_module_records` (`0` when absent).
     */
    public function findModuleIdByName(string $coreModuleTable, string $moduleName): int;

    /**
     * Resolves `field_key => label` pairs for a module from tier field and module catalog tables.
     *
     * @return array<string, string>
     */
    public function loadModuleFieldLabels(string $fieldTable, string $moduleTable, string $moduleName): array;

    /**
     * Executes a parameterized timeline SELECT query and returns associative rows (safe empty list on failure).
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchTimelineRows(string $sql, array $params = []): array;
}
