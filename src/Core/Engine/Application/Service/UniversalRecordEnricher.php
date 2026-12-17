<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Support\PicklistBadgeMetadataResolver;
use App\Core\Engine\Application\Service\Support\TreeSelectLabelResolver;
use App\Core\Engine\Application\Transformer\PolymorphicRelationTransformer;
use App\Core\Engine\Application\Transformer\UiTypeTransformerPipeline;
use App\Core\Engine\Application\Transformer\VirtualCompositeTransformer;
use App\Core\Engine\Application\Transformer\VirtualRelationOmniboxTransformer;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridResult;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Domain\Service\SettingsSecretMasker;
use App\Core\Template\Application\Service\StorefrontPreviewTokenService;
use Exception;
use PDO;

/**
 * Enriches field metadata and transforms raw DB records with tenant- and lifecycle-scoped relation labels.
 */
final class UniversalRecordEnricher implements ResettableCacheInterface
{
    private const string UITYPE_RELATION_POLYMORPHIC = 'relation_polymorphic';
    private readonly PolymorphicRelationLabelResolver $polyResolver;
    private readonly StandardRelationBatchEnricher $standardRelationEnricher;
    private readonly RelationMmBadgesBatchEnricher $mmBadgesEnricher;

    public function __construct(
        private readonly ?MetadataRepositoryInterface $metadata = null,
        private readonly ?UiTypeTransformerPipeline $transformers = null,
        ?PolymorphicRelationLabelResolver $polyResolver = null,
        private readonly ?PermissionGuard $guard = null,
        ?ScopedRecordLabelBatchLoader $labelBatchLoader = null,
    ) {
        $loader = $labelBatchLoader ?? new ScopedRecordLabelBatchLoader($this->guard);
        $this->standardRelationEnricher = new StandardRelationBatchEnricher($loader);
        $this->polyResolver = $polyResolver ?? new PolymorphicRelationLabelResolver($this->guard, $loader);
        $this->mmBadgesEnricher = new RelationMmBadgesBatchEnricher($this->guard);
    }

    public static function clearRelationLabelCache(): void
    {
        ScopedRecordLabelBatchLoader::clearCache();
        PolymorphicRelationLabelResolver::clearCache();
    }

    public static function resetMemoryState(): void { self::clearRelationLabelCache(); }

    /** @param array<int, FieldMetadata> $fields */
    public function transformRecords(
        GridResult $result, array $fields, ?PDO $pdo = null, ?PermissionContext $context = null,
    ): GridResult {
        [$fieldMap, $polyFields, $relationFields, $mmFields] = $this->partitionFields($fields);
        $rows = $result->rows;
        if ($pdo !== null && $rows !== []) {
            $rows = $this->hydrateBatchLabels($pdo, $rows, $polyFields, $relationFields, $mmFields, $context);
            $rows = (new AuditLogRecordEnricher($this->metadata, $this->polyResolver, $this->guard))
                ->enrichRows($rows, $pdo, $context);
        }
        if ($rows !== []) {
            $rows = $this->hydrateTreeSelectLabels($pdo, $rows, $fields, true);
        }

        $transformed = [];
        foreach ($rows as $row) {
            $transformedRow = $this->transformRow($row, $fieldMap);
            StorefrontPreviewTokenService::enrichViewTemplateRow($transformedRow, $row, $pdo, $context);
            $transformed[] = $transformedRow;
        }

        return new GridResult(
            $transformed, $result->totalRecords, $result->gridRequest, $result->columns,
            $result->statusCounts, $result->availableLetters, $result->facetsIncluded
        );
    }

    /** @param array<string, mixed> $record @param array<int, FieldMetadata> $fields @return array<string, mixed> */
    public function enrichSingleRecord(
        array $record, array $fields, ?PDO $pdo = null, ?PermissionContext $context = null,
    ): array {
        $enriched = $record;
        [$fieldMap, $polyFields, $relationFields, $mmFields] = $this->partitionFields($fields);

        if ($pdo !== null) {
            (new AuditLogRecordEnricher($this->metadata, $this->polyResolver, $this->guard))
                ->enrichSingleRow($enriched, $pdo, $context);
            $hydrated = $this->hydrateBatchLabels($pdo, [$enriched], $polyFields, $relationFields, $mmFields, $context);
            $enriched = $hydrated[0];
        }
        $treeHydrated = $this->hydrateTreeSelectLabels($pdo, [$enriched], $fields, false);
        $enriched = $treeHydrated[0];

        foreach ($fields as $field) {
            if ($field->isVirtualRelationOmnibox() && !array_key_exists($field->fieldKey, $enriched)) {
                $enriched[$field->fieldKey] = '';
            }
            $this->applySingleRecordFieldFormatting($enriched, $field, $fields);
        }
        $this->maskSecretSettingFields($enriched, $record, $fieldMap);
        StorefrontPreviewTokenService::enrichViewTemplateRow($enriched, $record, $pdo, $context);

        return $enriched;
    }

    public function resolvePolymorphicRelationLabel(PDO $pdo, mixed $val, ?PermissionContext $context = null): ?string
    {
        return $this->metadata !== null ? $this->polyResolver->resolve($pdo, $val, $this->metadata, $context) : null;
    }

    public function getMetadataRepository(): ?MetadataRepositoryInterface { return $this->metadata; }

    /** @param array<string, mixed> $data */
    public function enrichFieldRecordData(array &$data): void
    {
        if (isset($data['module_id'], $data['field_key']) && empty($data['column_expression'])) {
            try {
                $target = $this->metadata?->findModuleById((int) $data['module_id']);
                $data['column_expression'] = ($target !== null ? $target->tableAlias : 'c') . '.' . $data['field_key'];
            } catch (Exception) {
                $data['column_expression'] = 'c.' . $data['field_key'];
            }
        }
        if (!empty($data['relation_module']) && empty($data['relation_table'])) {
            try {
                $rel = $this->metadata?->findModule((string) $data['relation_module']);
                if ($rel !== null) {
                    $data['relation_table'] = $rel->tableName;
                    $data['relation_key'] = $rel->primaryKey ?: 'id';
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
        $data['is_sortable'] = $data['is_sortable'] ?? 1;
        $data['is_filterable'] = $data['is_filterable'] ?? 1;
        $data['is_system'] = $data['is_system'] ?? 0;
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array{0: array<string, FieldMetadata>, 1: list<FieldMetadata>, 2: list<FieldMetadata>,
     *     3: list<FieldMetadata>}
     */
    private function partitionFields(array $fields): array
    {
        [$fieldMap, $polyFields, $relationFields, $mmFields] = [[], [], [], []];
        foreach ($fields as $field) {
            $fieldMap[$field->fieldKey] = $field;
            if ($field->isRelationMmBadges()) {
                $mmFields[] = $field;
            } elseif ($field->uitypeName === self::UITYPE_RELATION_POLYMORPHIC) {
                $polyFields[] = $field;
            } elseif (
                $field->hasRelation() && $field->relationTable !== '' && trim((string) $field->relationLabel) !== ''
            ) {
                $relationFields[] = $field;
            }
        }
        return [$fieldMap, $polyFields, $relationFields, $mmFields];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata> $polyFields
     * @param list<FieldMetadata> $relationFields
     * @param list<FieldMetadata> $mmFields
     * @return list<array<string, mixed>>
     */
    private function hydrateBatchLabels(
        PDO $pdo, array $rows, array $polyFields, array $relationFields, array $mmFields, ?PermissionContext $context,
    ): array {
        if ($polyFields !== [] && $this->metadata !== null) {
            $rows = $this->polyResolver->batchEnrich($pdo, $rows, $polyFields, $this->metadata, $context);
        }
        if ($relationFields !== []) {
            $rows = $this->standardRelationEnricher->batchEnrich($pdo, $rows, $relationFields, $context);
        }
        if ($mmFields !== []) {
            $rows = $this->mmBadgesEnricher->batchEnrich($pdo, $rows, $mmFields, $context);
        }
        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<int, FieldMetadata> $fields
     * @return list<array<string, mixed>>
     */
    private function hydrateTreeSelectLabels(?PDO $pdo, array $rows, array $fields, bool $isGridList): array
    {
        $treeFields = array_values(array_filter($fields, static fn(FieldMetadata $f): bool => in_array(
            $f->uitypeName, ['tree_select', 'tree_categories', 'hierarchical_tree'], true
        )));
        if ($treeFields === []) {
            return $rows;
        }
        foreach ($rows as &$row) {
            foreach ($treeFields as $tf) {
                $key = $tf->fieldKey;
                if (!array_key_exists($key, $row) || ($pdo === null && $tf->filterOptions === [])) {
                    continue;
                }
                $labels = TreeSelectLabelResolver::resolveLabels($pdo, $tf, $row[$key], $this->metadata);
                $row[$key . '_labels'] = $labels;
                if ($isGridList) {
                    $row[$key . '_label'] = implode(', ', $labels);
                }
            }
        }
        unset($row);
        return $rows;
    }

    /** @param array<string, mixed> $row @param array<string, FieldMetadata> $fieldMap @return array<string, mixed> */
    private function transformRow(array $row, array $fieldMap): array
    {
        $newRow = [];
        foreach ($fieldMap as $fKey => $fMeta) {
            if ($fMeta->isVirtualRelationOmnibox() && !array_key_exists($fKey, $row)) {
                $row[$fKey] = '';
            }
        }
        foreach ($row as $key => $value) {
            if ($key === 'id' || !isset($fieldMap[$key])) {
                $newRow[$key] = $value;
                continue;
            }
            $this->transformFieldEntry($newRow, $row, $key, $value, $fieldMap[$key], $fieldMap);
        }
        $this->maskSecretSettingFields($newRow, $row, $fieldMap);

        return $newRow;
    }

    /**
     * @param array<string, mixed> $newRow
     * @param array<string, mixed> $row
     * @param array<string, FieldMetadata> $fieldMap
     */
    private function transformFieldEntry(
        array &$newRow, array $row, string $key, mixed $value, FieldMetadata $field, array $fieldMap = [],
    ): void {
        if ($this->tryTransformVirtualOrMmField($newRow, $row, $key, $value, $field, $fieldMap)) {
            return;
        }
        $labelKey = $key . '_label';
        $scalarVal = is_scalar($value) ? (string) $value : '';
        $fallback = $this->transformers !== null ? $this->transformers->transformRead($value, $field) : $scalarVal;
        $displayValue = isset($row[$labelKey]) ? (string) $row[$labelKey] : $fallback;
        $newRow[$key] = $displayValue;
        PicklistBadgeMetadataResolver::attachBadge($newRow, $row, $key, $value, $field);
        if ($field->hasRelation() && !empty($field->relationModule)) {
            $this->appendDirectRelationMetadata($newRow, $row, $key, $value, $labelKey, $displayValue, $field);
        } elseif ($field->uitypeName === self::UITYPE_RELATION_POLYMORPHIC) {
            $this->appendPolymorphicRelationMetadata($newRow, $row, $key, $value, $labelKey);
        }
    }

    /**
     * @param array<string, mixed> $newRow
     * @param array<string, mixed> $row
     * @param array<string, FieldMetadata> $fieldMap
     */
    private function tryTransformVirtualOrMmField(
        array &$newRow, array $row, string $key, mixed $value, FieldMetadata $field, array $fieldMap,
    ): bool {
        $handled = true;
        if ($field->isRelationMmBadges()) {
            $newRow[$key] = is_scalar($value) ? (string) $value : '';
        } elseif ($field->isVirtualRelationOmnibox()) {
            $formatted = VirtualRelationOmniboxTransformer::formatOmniboxRecord($row, $field, array_values($fieldMap));
            $newRow[$key] = $formatted['text'];
            $newRow[$key . '_badges'] = $formatted['badges'];
        } elseif ($field->isVirtual()) {
            $composed = VirtualCompositeTransformer::formatCompositeRecord($row, $field);
            $newRow[$key] = $composed !== ''
                ? $composed : (string) ($this->transformers?->transformRead($value, $field) ?? $value);
        } else {
            $handled = false;
        }

        return $handled;
    }

    /** @param array<string, mixed> $newRow @param array<string, mixed> $row */
    private function appendDirectRelationMetadata(
        array &$newRow, array $row, string $key, mixed $value,
        string $labelKey, string $displayValue, FieldMetadata $field,
    ): void {
        $newRow[$key . '_id'] = $value;
        $newRow[$key . '_module'] = $field->relationModule;
        $newRow[$labelKey] = $displayValue;
        if (isset($row[$key . '_avatar'])) {
            $newRow[$key . '_avatar'] = (string) $row[$key . '_avatar'];
        }
        if (!empty($row[$key . '_unlinked'])) {
            $newRow[$key . '_unlinked'] = true;
        }
    }

    /** @param array<string, mixed> $newRow @param array<string, mixed> $row */
    private function appendPolymorphicRelationMetadata(
        array &$newRow, array $row, string $key, mixed $value, string $labelKey,
    ): void {
        $parsed = PolymorphicRelationTransformer::parse($value);
        if ($parsed !== null) {
            [$newRow[$key . '_id'], $newRow[$key . '_module']] = [(string) $parsed['id'], $parsed['module']];
        }
        if (isset($row[$labelKey])) {
            $newRow[$labelKey] = (string) $row[$labelKey];
        }
        if (!empty($row[$key . '_unlinked'])) {
            $newRow[$key . '_unlinked'] = true;
        }
    }

    /** @param array<string, mixed> $enriched @param array<int, FieldMetadata> $allFields */
    private function applySingleRecordFieldFormatting(
        array &$enriched, FieldMetadata $field, array $allFields = [],
    ): void {
        $key = $field->fieldKey;
        if ($field->isRelationMmBadges()) {
            return;
        }
        if ($field->isVirtualRelationOmnibox()) {
            $formatted = VirtualRelationOmniboxTransformer::formatOmniboxRecord($enriched, $field, $allFields);
            $enriched[$key] = $formatted['text'];
            $enriched[$key . '_badges'] = $formatted['badges'];
            return;
        }
        if ($field->isVirtual()) {
            $enriched[$key] = VirtualCompositeTransformer::formatCompositeRecord($enriched, $field);
            return;
        }

        $val = $enriched[$key] ?? null;
        PicklistBadgeMetadataResolver::attachBadge($enriched, $enriched, $key, $val, $field);

        if ($this->shouldTransformSingleRecordField($field, $key, $val) && array_key_exists($key, $enriched)) {
            $enriched[$key] = $this->transformers?->transformRead($val, $field) ?? $val;
        }
    }

    private function shouldTransformSingleRecordField(FieldMetadata $field, string $key, mixed $val): bool
    {
        return $this->transformers !== null
            && $this->transformers->hasTransformer($field->uitypeName)
            && !in_array($key, ['id', 'special_access', 'record_status', 'is_superuser'], true)
            && !$field->hasRelation()
            && $field->uitypeName !== self::UITYPE_RELATION_POLYMORPHIC
            && !is_array($val);
    }

    /**
     * @param array<string, mixed> $targetRow
     * @param array<string, mixed> $rawRow
     * @param array<string, FieldMetadata> $fieldMap
     */
    private function maskSecretSettingFields(array &$targetRow, array $rawRow, array $fieldMap): void
    {
        foreach ($fieldMap as $key => $field) {
            $sk = $field->validationRules['secret_key_field'] ?? null;
            if (is_string($sk) && isset($rawRow[$sk], $targetRow[$key])) {
                $targetRow[$key] = SettingsSecretMasker::maskIfSecret((string) $rawRow[$sk], (string) $targetRow[$key]);
            }
        }
        if (isset($rawRow['setting_key'], $targetRow['setting_value'])) {
            $targetRow['setting_value'] = SettingsSecretMasker::maskIfSecret(
                (string) $rawRow['setting_key'], (string) $targetRow['setting_value']
            );
        }
    }
}
