<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use Exception;
use PDO;

/**
 * Resolves and caches human-readable display labels for polymorphic relation references
 * with batch table loading, lifecycle/tenant scoping, and actor-segregated cache keys.
 *
 * @package App\Core\Engine\Application\Service
 */
final class PolymorphicRelationLabelResolver implements ResettableCacheInterface
{
    /** @var list<string> Candidate label columns in priority order. */
    private const array LABEL_KEYS = [
        'invoice_number', 'order_number', 'quote_number', 'name', 'title', 'subject',
        'company_name', 'product_name', 'service_name', 'digital_name', 'sold_item_name', 'username',
    ];

    /** @var list<string> Candidate physical columns selected when loading labels. */
    private const array CANDIDATE_COLUMNS = [
        'invoice_number', 'order_number', 'quote_number', 'name', 'title', 'subject', 'company_name',
        'product_name', 'service_name', 'digital_name', 'sold_item_name', 'first_name', 'last_name', 'username',
    ];

    private readonly ScopedRecordLabelBatchLoader $batchLoader;

    public function __construct(
        ?PermissionGuard $guard = null,
        ?ScopedRecordLabelBatchLoader $batchLoader = null,
    ) {
        $this->batchLoader = $batchLoader ?? new ScopedRecordLabelBatchLoader($guard);
    }

    public static function clearCache(): void
    {
        ScopedRecordLabelBatchLoader::clearCache();
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    public function resolve(
        PDO $pdo,
        mixed $val,
        MetadataRepositoryInterface $metadata,
        ?PermissionContext $context = null,
    ): ?string {
        $parsed = PolymorphicRelationTransformer::parse($val);
        if ($parsed === null || $parsed['module'] === '' || $parsed['id'] <= 0) {
            return null;
        }

        $resolved = $this->batchResolveByModules(
            $pdo,
            [$parsed['module'] => [$parsed['id']]],
            $metadata,
            $context
        );

        return $resolved[$parsed['module']][$parsed['id']] ?? null;
    }

    /**
     * Batch-resolves display labels grouped by module name (1 SQL query per target table).
     *
     * @param array<string, list<int>> $idsByModule
     * @return array<string, array<int, string>>
     */
    public function batchResolveByModules(
        PDO $pdo,
        array $idsByModule,
        MetadataRepositoryInterface $metadata,
        ?PermissionContext $context = null,
    ): array {
        $result = [];
        foreach ($idsByModule as $moduleName => $ids) {
            $cleanIds = array_values(array_unique(array_filter(
                array_map('intval', $ids),
                static fn(int $id): bool => $id > 0
            )));
            if ($cleanIds === []) {
                continue;
            }
            $moduleLabels = $this->loadModuleLabelsBatch($pdo, $moduleName, $cleanIds, $metadata, $context);
            if ($moduleLabels !== []) {
                $result[$moduleName] = $moduleLabels;
            }
        }

        return $result;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return list<array<string, mixed>>
     */
    public function batchEnrich(
        PDO $pdo,
        array $rows,
        array $polyFields,
        MetadataRepositoryInterface $metadata,
        ?PermissionContext $context = null,
    ): array {
        $rows = $this->hydrateFromDedicatedRelationTable($pdo, $rows, $polyFields, $metadata);
        $neededByModule = $this->collectIdsByModule($rows, $polyFields);
        if ($neededByModule === []) {
            return $rows;
        }

        $resolved = $this->batchResolveByModules($pdo, $neededByModule, $metadata, $context);

        return $this->applyLabelsToRows($rows, $polyFields, $resolved);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return array<string, list<int>>
     */
    private function collectIdsByModule(array $rows, array $polyFields): array
    {
        $needed = [];
        foreach ($polyFields as $field) {
            $key = $field->fieldKey;
            $labelKey = $key . '_label';
            foreach ($rows as $row) {
                if (isset($row[$labelKey])) {
                    continue;
                }
                $parsed = PolymorphicRelationTransformer::parse($row[$key] ?? null);
                if ($parsed !== null && $parsed['module'] !== '' && $parsed['id'] > 0) {
                    $needed[$parsed['module']][$parsed['id']] = $parsed['id'];
                }
            }
        }

        $grouped = [];
        foreach ($needed as $moduleName => $idMap) {
            $grouped[$moduleName] = array_values($idMap);
        }

        return $grouped;
    }

    /**
     * @param list<array<string, mixed>>        $rows
     * @param list<FieldMetadata>               $polyFields
     * @param array<string, array<int, string>> $resolved
     * @return list<array<string, mixed>>
     */
    private function applyLabelsToRows(array $rows, array $polyFields, array $resolved): array
    {
        foreach ($rows as &$row) {
            foreach ($polyFields as $field) {
                $key = $field->fieldKey;
                $labelKey = $key . '_label';
                if (isset($row[$labelKey])) {
                    continue;
                }
                $parsed = PolymorphicRelationTransformer::parse($row[$key] ?? null);
                if ($parsed !== null && isset($resolved[$parsed['module']][$parsed['id']])) {
                    $row[$labelKey] = $resolved[$parsed['module']][$parsed['id']];
                }
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function loadModuleLabelsBatch(
        PDO $pdo,
        string $moduleName,
        array $ids,
        MetadataRepositoryInterface $metadata,
        ?PermissionContext $context,
    ): array {
        $labels = [];
        try {
            $mod = $metadata->findModule($moduleName);
            $fields = $metadata->findFields($mod->id);
            $cols = $this->resolveLabelColumns($mod, $fields);
            $pk = $mod->primaryKey !== '' ? $mod->primaryKey : 'id';
            $loaded = $this->batchLoader->batchLoadFormattedLabels(
                $pdo,
                ['table' => $mod->tableName, 'pk' => $pk, 'cols' => $cols, 'module' => $moduleName],
                $ids,
                fn(array $row, string $idKey): string => $this->deriveRowLabel($row, (int) $idKey),
                $context
            );
            foreach ($loaded as $idKey => $label) {
                $intId = (int) $idKey;
                if ($intId > 0) {
                    $labels[$intId] = $label;
                }
            }
        } catch (Exception $e) {
            error_log('Failed to load polymorphic labels batch: ' . $e->getMessage());
        }

        return $labels;
    }

    /** @param array<string, mixed> $row */
    public function deriveRowLabel(array $row, int $id): string
    {
        if (!empty($row['first_name']) || !empty($row['last_name'])) {
            return trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        }

        foreach (self::LABEL_KEYS as $key) {
            if (!empty($row[$key])) {
                return (string) $row[$key];
            }
        }

        return '#' . $id;
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return list<string>
     */
    private function resolveLabelColumns(ModuleMetadata $module, array $fields): array
    {
        $pk = $module->primaryKey !== '' ? $module->primaryKey : 'id';
        if ($fields === []) {
            return array_values(array_unique(array_merge([$pk], self::CANDIDATE_COLUMNS)));
        }

        $physicalFields = array_values(array_filter(
            $fields,
            fn(FieldMetadata $f): bool => !$this->isNonPhysicalField($f)
                && SqlIdentifierValidator::isValid($f->fieldKey)
        ));
        $cols = [$pk];
        foreach ($physicalFields as $field) {
            if (in_array($field->fieldKey, self::CANDIDATE_COLUMNS, true) || $field->isTitleField()) {
                $cols[] = $field->fieldKey;
            }
        }
        if (count($cols) === 1) {
            foreach ($physicalFields as $field) {
                $cols[] = $field->fieldKey;
            }
        }

        return array_values(array_unique($cols));
    }

    /**
     * Determines whether a field is virtual, relational, or non-persisted in the main table.
     */
    private function isNonPhysicalField(FieldMetadata $field): bool
    {
        return in_array($field->fieldKey, ['is_favorite', 'structures', 'is_pinned'], true)
            || in_array($field->uitypeName, ['favorite', 'relation_1m_picklist', 'virtual_composite'], true)
            || $field->isVirtual();
    }

    /**
     * Hydrates polymorphic relation values from dedicated indexed relation table.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return list<array<string, mixed>>
     */
    private function hydrateFromDedicatedRelationTable(
        PDO $pdo,
        array $rows,
        array $polyFields,
        MetadataRepositoryInterface $metadata
    ): array {
        if ($rows === [] || $polyFields === []) {
            return $rows;
        }

        $recordIds = $this->collectMissingRecordIds($rows, $polyFields);
        if ($recordIds === []) {
            return $rows;
        }

        $manager = new PolymorphicRelationManager();
        $relations = $manager->batchFetchRelations($pdo, $polyFields[0]->moduleId, $recordIds);
        if ($relations !== []) {
            $this->applyResolvedRelations($rows, $relations, $metadata);
        }

        return $rows;
    }

    /**
     * Collects record IDs with missing polymorphic relation keys.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return list<int>
     */
    private function collectMissingRecordIds(array $rows, array $polyFields): array
    {
        $recordIds = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            foreach ($polyFields as $field) {
                if (empty($row[$field->fieldKey])) {
                    $recordIds[] = $id;
                    break;
                }
            }
        }

        return $recordIds;
    }

    /**
     * Applies batch resolved relations to row fields.
     *
     * @param list<array<string, mixed>>                                                  $rows
     * @param array<int, array<string, array{target_module_id: int, target_record_id: int}>> $relations
     */
    private function applyResolvedRelations(
        array &$rows,
        array $relations,
        MetadataRepositoryInterface $metadata
    ): void {
        foreach ($rows as &$row) {
            $id = (int) ($row['id'] ?? 0);
            if (!isset($relations[$id])) {
                continue;
            }
            foreach ($relations[$id] as $relKey => $relData) {
                if (empty($row[$relKey])) {
                    try {
                        $targetMod = $metadata->findModuleById($relData['target_module_id']);
                        $row[$relKey] = "{$targetMod->name}:{$relData['target_record_id']}";
                    } catch (Exception $e) {
                        error_log($e->getMessage());
                    }
                }
            }
        }
    }
}
