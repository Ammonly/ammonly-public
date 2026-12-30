<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFilterDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleRelationDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleSectionDto;

/**
 * Persistence contract for module catalog rows, sections, fields, filters, and 1:M relation records.
 */
interface ModuleSchemaRepositoryInterface
{
    public function insertModuleCatalogRow(
        ModuleBasicInfoDto $basic,
        string $tierValue,
        int $tierId,
        string $now,
        int $userId,
    ): int;

    public function updateModuleCatalogRow(
        int $moduleId,
        ModuleBasicInfoDto $basic,
        string $tierValue,
        string $now,
    ): void;

    public function updateDefaultFilter(int $moduleId, ModuleFilterDto $filter, string $now): void;

    /**
     * @param list<ModuleSectionDto> $sections
     * @return array<string, int>
     */
    public function insertSectionRecords(int $moduleId, array $sections, int $userId, string $now): array;

    public function upsertSectionRecord(
        int $moduleId,
        ModuleSectionDto $section,
        int $existingId,
        int $resolvedSort,
        int $userId,
        string $now,
    ): int;

    /**
     * @return array{0: array<int, true>, 1: array<string, int>}
     */
    public function loadOwnedSections(int $moduleId): array;

    /**
     * @return array<string, int>
     */
    public function loadOwnedFieldIdsByKey(int $moduleId): array;

    /**
     * @param list<array{
     *     field: ModuleFieldDto,
     *     secId: ?int,
     *     uitypeId: int,
     *     colExpr: string,
     *     sort: int
     * }> $preparedFields
     */
    public function insertFieldRecords(int $moduleId, array $preparedFields, int $userId, string $now): void;

    /**
     * @param list<array{
     *     field: ModuleFieldDto,
     *     fieldId: int,
     *     secId: ?int,
     *     sort: int
     * }> $preparedUpdates
     */
    public function updateFieldRecords(int $moduleId, array $preparedUpdates, string $now): void;

    public function deleteFieldRecord(int $moduleId, int $fieldId): void;

    /**
     * @param list<ModuleFilterDto> $filters
     */
    public function insertFilterRecords(int $moduleId, array $filters, int $userId, string $now): void;

    /**
     * @param list<string> $names
     * @return array<string, int>
     */
    public function loadTargetModuleIdsByNames(array $names): array;

    /**
     * @param list<array{relation: ModuleRelationDto, targetId: int, sort: int}> $preparedRelations
     */
    public function insertRelationRecords(int $moduleId, array $preparedRelations, int $userId, string $now): void;
}
