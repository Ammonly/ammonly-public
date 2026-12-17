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
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;
use PDO;

/**
 * Resolves and caches human-readable display labels for polymorphic relation references.
 */
final class PolymorphicRelationLabelResolver implements ResettableCacheInterface
{
    /** @var list<string> */
    private const array LABEL_KEYS = [
        'invoice_number', 'invoice_no', 'order_number', 'salesorder_no', 'quote_number', 'quote_no',
        'name', 'accountname', 'vendorname', 'title', 'subject', 'ticket_title', 'notes_title',
        'company_name', 'contract_name', 'project_name', 'projectname', 'potentialname', 'campaignname',
        'product_name', 'productname', 'service_name', 'servicename', 'digital_name', 'sold_item_name',
        'stage_name', 'projectmilestonename', 'task_name', 'projecttaskname',
        'ticket_no', 'contract_no', 'number', 'code', 'label', 'username',
    ];
    /** @var list<string> */
    private const array CANDIDATE_COLUMNS = [...self::LABEL_KEYS, 'first_name', 'last_name', 'firstname', 'lastname'];

    private readonly ScopedRecordLabelBatchLoader $batchLoader;

    public function __construct(
        ?PermissionGuard $guard = null,
        ?ScopedRecordLabelBatchLoader $batchLoader = null,
    ) {
        $this->batchLoader = $batchLoader ?? new ScopedRecordLabelBatchLoader($guard);
    }

    public static function clearCache(): void { ScopedRecordLabelBatchLoader::clearCache(); }

    public static function resetMemoryState(): void { self::clearCache(); }

    public function resolve(
        PDO $pdo, mixed $val, MetadataRepositoryInterface $metadata, ?PermissionContext $context = null,
    ): ?string {
        $parsed = PolymorphicRelationTransformer::parse($val);
        if ($parsed === null || $parsed['module'] === '' || $parsed['id'] <= 0) {
            return null;
        }
        $resolved = $this->batchResolveByModules($pdo, [$parsed['module'] => [$parsed['id']]], $metadata, $context);

        return $resolved[$parsed['module']][$parsed['id']] ?? null;
    }

    /**
     * @param array<string, list<int>> $idsByModule
     * @return array<string, array<int, string>>
     */
    public function batchResolveByModules(
        PDO $pdo, array $idsByModule, MetadataRepositoryInterface $metadata, ?PermissionContext $context = null,
    ): array {
        return $this->batchResolveWithLinkability($pdo, $idsByModule, $metadata, $context)['labels'];
    }

    /**
     * @param array<string, list<int>> $idsByModule
     * @return array{labels: array<string, array<int, string>>, unlinked: array<string, array<int, bool>>}
     */
    private function batchResolveWithLinkability(
        PDO $pdo, array $idsByModule, MetadataRepositoryInterface $metadata, ?PermissionContext $context = null,
    ): array {
        $labels = [];
        $unlinked = [];
        foreach ($idsByModule as $moduleName => $ids) {
            $cleanIds = array_values(array_unique(array_filter(
                array_map('intval', $ids),
                static fn(int $id): bool => $id > 0
            )));
            if ($cleanIds === []) {
                continue;
            }
            $res = $this->loadModuleLabelsBatch($pdo, $moduleName, $cleanIds, $metadata, $context);
            if ($res['labels'] !== []) {
                $labels[$moduleName] = $res['labels'];
            }
            if ($res['unlinked'] !== []) {
                $unlinked[$moduleName] = $res['unlinked'];
            }
        }

        return ['labels' => $labels, 'unlinked' => $unlinked];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return list<array<string, mixed>>
     */
    public function batchEnrich(
        PDO $pdo, array $rows, array $polyFields, MetadataRepositoryInterface $metadata,
        ?PermissionContext $context = null,
    ): array {
        $rows = $this->hydrateFromDedicatedRelationTable($pdo, $rows, $polyFields, $metadata);
        $neededByModule = $this->collectIdsByModule($rows, $polyFields, $context !== null);
        if ($neededByModule === []) {
            return $rows;
        }
        $resolved = $this->batchResolveWithLinkability($pdo, $neededByModule, $metadata, $context);

        return $this->applyLabelsToRows($rows, $polyFields, $resolved['labels'], $resolved['unlinked']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return array<string, list<int>>
     */
    private function collectIdsByModule(array $rows, array $polyFields, bool $checkPrepopulated = false): array
    {
        $needed = [];
        foreach ($polyFields as $field) {
            $key = $field->fieldKey;
            $labelKey = $key . '_label';
            foreach ($rows as $row) {
                if (isset($row[$labelKey]) && !$checkPrepopulated) {
                    continue;
                }
                $parsed = PolymorphicRelationTransformer::parse($row[$key] ?? null);
                if ($parsed !== null && $parsed['module'] !== '' && $parsed['id'] > 0) {
                    $needed[$parsed['module']][$parsed['id']] = $parsed['id'];
                }
            }
        }

        return array_map('array_values', $needed);
    }

    /**
     * @param list<array<string, mixed>>        $rows
     * @param list<FieldMetadata>               $polyFields
     * @param array<string, array<int, string>> $resolved
     * @param array<string, array<int, bool>>   $unlinked
     * @return list<array<string, mixed>>
     */
    private function applyLabelsToRows(array $rows, array $polyFields, array $resolved, array $unlinked = []): array
    {
        foreach ($rows as &$row) {
            foreach ($polyFields as $field) {
                $key = $field->fieldKey;
                $labelKey = $key . '_label';
                $parsed = PolymorphicRelationTransformer::parse($row[$key] ?? null);
                if ($parsed === null) {
                    continue;
                }
                if (!isset($row[$labelKey]) && isset($resolved[$parsed['module']][$parsed['id']])) {
                    $row[$labelKey] = $resolved[$parsed['module']][$parsed['id']];
                }
                if (!empty($unlinked[$parsed['module']][$parsed['id']])) {
                    $row[$key . '_unlinked'] = true;
                }
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param list<int> $ids
     * @return array{labels: array<int, string>, unlinked: array<int, bool>}
     */
    private function loadModuleLabelsBatch(
        PDO $pdo,
        string $moduleName,
        array $ids,
        MetadataRepositoryInterface $metadata,
        ?PermissionContext $context,
    ): array {
        $labels = [];
        $unlinked = [];
        try {
            $mod = $metadata->findModule($moduleName);
            $fields = $metadata->findFields($mod->id);
            $cols = $this->resolveLabelColumns($mod, $fields);
            $pk = $mod->primaryKey !== '' ? $mod->primaryKey : 'id';
            $loaded = $this->batchLoader->batchLoadDisplayLabelsAndLinkability(
                $pdo,
                ['table' => $mod->tableName, 'pk' => $pk, 'cols' => $cols, 'module' => $moduleName],
                $ids,
                fn(array $row, string $idKey): string => $this->deriveRowLabel($row, (int) $idKey, $fields),
                $context
            );
            foreach ($loaded['labels'] as $idKey => $label) {
                $intId = (int) $idKey;
                if ($intId > 0) {
                    $labels[$intId] = $label;
                    if (!empty($loaded['unlinked'][$idKey])) {
                        $unlinked[$intId] = true;
                    }
                }
            }
        } catch (Exception $e) {
            error_log('Failed to load polymorphic labels batch: ' . $e->getMessage());
        }

        return ['labels' => $labels, 'unlinked' => $unlinked];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<FieldMetadata>  $fields
     */
    public function deriveRowLabel(array $row, int $id, array $fields = []): string
    {
        $fromFields = $this->deriveFieldTitleLabel($row, $fields);
        if ($fromFields !== null) {
            return $fromFields;
        }
        $fromPerson = $this->derivePersonFullName($row);
        if ($fromPerson !== null) {
            return $fromPerson;
        }

        return $this->deriveFallbackColumnLabel($row, $fields) ?? ('#' . $id);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<FieldMetadata>  $fields
     */
    private function deriveFieldTitleLabel(array $row, array $fields): ?string
    {
        $subtitle = '';
        foreach ($fields as $field) {
            if ($field->isSubtitle && !empty($row[$field->fieldKey])) {
                $subtitle = trim((string) $row[$field->fieldKey]);
                break;
            }
        }
        foreach ($fields as $field) {
            if ($field->isTitle && !empty($row[$field->fieldKey])) {
                $val = trim((string) $row[$field->fieldKey]);
                $isSurname = in_array($field->fieldKey, ['last_name', 'lastname'], true);
                return ($isSurname && $subtitle !== '') ? trim($subtitle . ' ' . $val) : $val;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function derivePersonFullName(array $row): ?string
    {
        if (!empty($row['first_name']) || !empty($row['last_name'])) {
            return trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        }
        if (!empty($row['firstname']) || !empty($row['lastname'])) {
            return trim(($row['firstname'] ?? '') . ' ' . ($row['lastname'] ?? ''));
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<FieldMetadata>  $fields
     */
    private function deriveFallbackColumnLabel(array $row, array $fields): ?string
    {
        foreach (self::LABEL_KEYS as $key) {
            if (!empty($row[$key])) {
                return (string) $row[$key];
            }
        }
        foreach ($fields as $field) {
            if ($field->isTitleField() && !empty($row[$field->fieldKey])) {
                return trim((string) $row[$field->fieldKey]);
            }
        }

        return null;
    }

    /** @param list<FieldMetadata> $fields @return list<string> */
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

    private function isNonPhysicalField(FieldMetadata $field): bool
    {
        return in_array($field->fieldKey, ['is_favorite', 'structures', 'is_pinned'], true)
            || in_array($field->uitypeName, ['favorite', 'relation_1m_picklist', 'virtual_composite'], true)
            || $field->isVirtual();
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return list<array<string, mixed>>
     */
    private function hydrateFromDedicatedRelationTable(
        PDO $pdo, array $rows, array $polyFields, MetadataRepositoryInterface $metadata
    ): array {
        $recordIds = ($rows !== [] && $polyFields !== []) ? $this->collectMissingRecordIds($rows, $polyFields) : [];
        if ($recordIds === []) {
            return $rows;
        }
        $srcPrefix = null;
        $srcName = null;
        $srcTable = null;
        try {
            $srcMod = $metadata->findModuleById($polyFields[0]->moduleId);
            $srcPrefix = TierRegistry::extractTablePrefix($srcMod->tableName);
            $srcName = $srcMod->name;
            $srcTable = $srcMod->tableName;
        } catch (Exception) {
            $srcPrefix = null;
        }
        $relations = (new PolymorphicRelationManager($srcPrefix))
            ->batchFetchRelations($pdo, $polyFields[0]->moduleId, $recordIds, null, $srcName, $srcTable);
        if ($relations !== []) {
            $this->applyResolvedRelations($rows, $relations, $metadata);
        }
        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $polyFields
     * @return list<int>
     */
    private function collectMissingRecordIds(array $rows, array $polyFields): array
    {
        $recordIds = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0 && array_any($polyFields, static fn(FieldMetadata $f): bool => empty($row[$f->fieldKey]))) {
                $recordIds[] = $id;
            }
        }
        return $recordIds;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, array<string, array{target_module_id: int, target_record_id: int}>> $relations
     */
    private function applyResolvedRelations(
        array &$rows, array $relations, MetadataRepositoryInterface $metadata
    ): void {
        foreach ($rows as &$row) {
            $id = (int) ($row['id'] ?? 0);
            foreach ($relations[$id] ?? [] as $relKey => $relData) {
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
