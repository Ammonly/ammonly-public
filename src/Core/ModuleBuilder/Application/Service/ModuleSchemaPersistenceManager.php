<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\ModuleBuilder\Domain\Exception\ModuleBuilderException;
use App\Core\ModuleBuilder\Domain\Model\ModuleFieldDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleFilterDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleRelationDto;
use App\Core\ModuleBuilder\Domain\Model\ModuleSectionDto;
use App\Core\ModuleBuilder\Domain\Repository\ModuleSchemaRepositoryInterface;
use App\Core\ModuleBuilder\Domain\Service\UiTypeMetadataCatalog;
use App\Core\ModuleBuilder\Infrastructure\Repository\SqlModuleSchemaRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * Persists and synchronizes module sections, fields, filters, and relations with strict section ownership checks.
 */
final readonly class ModuleSchemaPersistenceManager
{
    private string $tablePrefix;
    private ModuleSchemaRepositoryInterface $repository;

    public function __construct(
        PDO|ModuleSchemaRepositoryInterface $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $pdo instanceof ModuleSchemaRepositoryInterface
            ? $pdo
            : new SqlModuleSchemaRepository($pdo, $this->tablePrefix);
    }

    public function repository(): ModuleSchemaRepositoryInterface
    {
        return $this->repository;
    }

    /** @param list<ModuleSectionDto> $sections @return array<string, int> */
    public function insertSections(int $moduleId, array $sections, int $userId, string $now): array
    {
        return $this->repository->insertSectionRecords($moduleId, $sections, $userId, $now);
    }

    /** @param list<ModuleFieldDto> $fields @param array<string, int> $secMap */
    public function insertFields(
        int $moduleId,
        array $fields,
        array $secMap,
        string $tableAlias,
        int $userId,
        string $now,
    ): void {
        [$firstSecId, $ownedSectionIds, $sort, $prepared] = [
            array_first($secMap),
            $this->repository->loadOwnedSections($moduleId)[0],
            10,
            [],
        ];
        foreach ($fields as $field) {
            $field->validateIdentifiers($this->tablePrefix);
            $secId = $this->resolveFieldSectionId($moduleId, $field, $secMap, $firstSecId, $ownedSectionIds);
            $prepared[] = [
                'field' => $field,
                'secId' => $secId,
                'uitypeId' => $this->resolveFieldUitypeId($field),
                'colExpr' => $this->resolveFieldColumnExpression($field, $tableAlias),
                'sort' => $sort,
            ];
            $sort += 10;
        }
        if ($prepared !== []) {
            $this->repository->insertFieldRecords($moduleId, $prepared, $userId, $now);
        }
    }

    /** @param list<ModuleFilterDto> $filters */
    public function insertFilters(int $moduleId, array $filters, int $userId, string $now): void
    {
        $this->repository->insertFilterRecords($moduleId, $filters, $userId, $now);
    }

    /** @param list<ModuleRelationDto> $relations */
    public function insertRelations(int $moduleId, array $relations, int $userId, string $now): void
    {
        if ($relations === []) {
            return;
        }
        $names = array_values(array_unique(array_filter(array_map(
            static fn(ModuleRelationDto $r): string => strtolower(trim($r->targetModule)),
            $relations
        ))));
        $targetIdsByName = $this->repository->loadTargetModuleIdsByNames($names);
        if ($targetIdsByName === []) {
            return;
        }
        [$prepared, $sort] = [[], 10];
        foreach ($relations as $rel) {
            $tgtId = $targetIdsByName[strtolower(trim($rel->targetModule))] ?? null;
            if ($tgtId !== null) {
                $prepared[] = [
                    'relation' => $rel,
                    'targetId' => $tgtId,
                    'sort' => $rel->sortOrder > 0 ? $rel->sortOrder : $sort,
                ];
                $sort += 10;
            }
        }
        $this->repository->insertRelationRecords($moduleId, $prepared, $userId, $now);
    }

    /** @param list<ModuleSectionDto> $sections @return array<string, int> */
    public function syncSections(int $moduleId, array $sections, int $userId, string $now): array
    {
        [$secMap, $sort] = [[], 10];
        [$ownedSectionIds, $ownedIdsByName] = $this->repository->loadOwnedSections($moduleId);
        foreach ($sections as $sec) {
            $existingId = ($sec->id !== null && $sec->id > 0)
                ? $this->assertOwnedSectionId($moduleId, $sec->id, $ownedSectionIds)
                : ($ownedIdsByName[$sec->name] ?? 0);
            $resolvedSort = $sec->sortOrder > 0 ? $sec->sortOrder : $sort;
            $savedId = $this->repository->upsertSectionRecord(
                $moduleId,
                $sec,
                $existingId,
                $resolvedSort,
                $userId,
                $now
            );
            $secMap[$sec->name] = $savedId;
            $ownedSectionIds[$savedId] = true;
            $ownedIdsByName[$sec->name] = $savedId;
            $sort += 10;
        }

        return $secMap;
    }

    /** @param list<ModuleFieldDto> $fields @param array<string, int> $secMap */
    public function syncFields(
        int $moduleId,
        array $fields,
        array $secMap,
        string $tableAlias,
        int $userId,
        string $now,
    ): void {
        [$firstSecId, $ownedSectionIds] = [array_first($secMap), $this->repository->loadOwnedSections($moduleId)[0]];
        $existingFieldsByKey = $this->repository->loadOwnedFieldIdsByKey($moduleId);
        [$sort, $updates, $newFields] = [10, [], []];
        foreach ($fields as $field) {
            $field->validateIdentifiers($this->tablePrefix);
            $secId = $this->resolveFieldSectionId($moduleId, $field, $secMap, $firstSecId, $ownedSectionIds);
            $fieldId = ($field->id !== null && $field->id > 0)
                ? $field->id
                : ($existingFieldsByKey[$field->fieldKey] ?? null);
            if ($fieldId !== null) {
                $updates[] = ['field' => $field, 'fieldId' => $fieldId, 'secId' => $secId, 'sort' => $sort];
            } else {
                $newFields[] = $field;
            }
            $sort += 10;
        }
        $this->repository->updateFieldRecords($moduleId, $updates, $now);
        if ($newFields !== []) {
            $this->insertFields($moduleId, $newFields, $secMap, $tableAlias, $userId, $now);
        }
    }

    /** Deletes a field belonging strictly to the target module. */
    public function deleteField(int $moduleId, int $fieldId): void
    {
        $this->repository->deleteFieldRecord($moduleId, $fieldId);
    }

    /** @param array<int, true> $ownedSectionIds */
    private function assertOwnedSectionId(int $moduleId, int $sectionId, array $ownedSectionIds): int
    {
        if ($sectionId <= 0 || !isset($ownedSectionIds[$sectionId])) {
            throw new ModuleBuilderException("Section ID {$sectionId} does not belong to module ID {$moduleId}.");
        }

        return $sectionId;
    }

    /** @param array<string, int> $secMap @param array<int, true> $ownedSectionIds */
    private function resolveFieldSectionId(
        int $moduleId,
        ModuleFieldDto $field,
        array $secMap,
        ?int $firstSecId,
        array $ownedSectionIds,
    ): ?int {
        $candidate = ($field->sectionName !== null && isset($secMap[$field->sectionName]))
            ? $secMap[$field->sectionName]
            : ($field->sectionId ?? $firstSecId);

        return $candidate !== null ? $this->assertOwnedSectionId($moduleId, $candidate, $ownedSectionIds) : null;
    }

    private function resolveFieldUitypeId(ModuleFieldDto $field): int
    {
        if ($field->uitypeId !== null && $field->uitypeId > 0) {
            return $field->uitypeId;
        }
        $meta = UiTypeMetadataCatalog::get($field->uitypeName);

        return $meta !== null ? (int) $meta['id'] : UiTypeId::StringInput->value;
    }

    private function resolveFieldColumnExpression(ModuleFieldDto $field, string $tableAlias): string
    {
        if ($field->columnExpression !== '') {
            return $field->columnExpression;
        }

        return ($tableAlias !== '' ? $tableAlias . '.' : '') . $field->fieldKey;
    }
}
