<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Engine\Application\Service\Support\{
    CanonicalApiValueSerializer, PicklistBadgeMetadataResolver, TreeSelectLabelResolver
};
use App\Core\Engine\Application\Transformer\{
    PolymorphicRelationTransformer, UiTypeTransformerPipeline, VirtualCompositeTransformer,
    VirtualRelationOmniboxTransformer
};
use App\Core\Engine\Domain\Model\{FieldMetadata, PermissionContext};
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Policy\SecretUiTypePolicy;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Grid\GridResult;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Domain\Service\SettingsSecretMasker;
use App\Core\Template\Application\Service\CmsPreviewTokenService;

/** Enriches field metadata and transforms raw DB records with tenant- and lifecycle-scoped relation labels. */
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
            CmsPreviewTokenService::enrichViewTemplateRow($transformedRow, $row, $pdo, $context);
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
            $enriched = $this->hydrateBatchLabels(
                $pdo, [$enriched], $polyFields, $relationFields, $mmFields, $context
            )[0];
        }
        $enriched = $this->hydrateTreeSelectLabels($pdo, [$enriched], $fields, false)[0];
        $allFields = array_values($fields);
        foreach ($fields as $field) {
            if ($field->isVirtualRelationOmnibox() && !array_key_exists($field->fieldKey, $enriched)) {
                $enriched[$field->fieldKey] = '';
            }
            $this->formatFieldIntoRow($enriched, $enriched, $field, $allFields, false);
        }
        $this->normalizeCanonicalSystemColumns($enriched);
        $this->maskSecretSettingFields($enriched, $record, $fieldMap);
        CmsPreviewTokenService::enrichViewTemplateRow($enriched, $record, $pdo, $context);
        return $enriched;
    }

    public function resolvePolymorphicRelationLabel(PDO $pdo, mixed $val, ?PermissionContext $context = null): ?string
    { return $this->metadata !== null ? $this->polyResolver->resolve($pdo, $val, $this->metadata, $context) : null; }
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
                    [$data['relation_table'], $data['relation_key']] = [$rel->tableName, $rel->primaryKey ?: 'id'];
                }
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }
        [$data['is_sortable'], $data['is_filterable'], $data['is_system']] = [
            $data['is_sortable'] ?? 1, $data['is_filterable'] ?? 1, $data['is_system'] ?? 0,
        ];
    }

    /**
     * @param array<int, FieldMetadata> $fields
     * @return array{0: array<string, FieldMetadata>, 1: list<FieldMetadata>,
     *     2: list<FieldMetadata>, 3: list<FieldMetadata>}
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
        return $mmFields !== [] ? $this->mmBadgesEnricher->batchEnrich($pdo, $rows, $mmFields, $context) : $rows;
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
        $allFields = array_values($fieldMap);
        foreach ($fieldMap as $fKey => $fMeta) {
            if ($fMeta->isVirtualRelationOmnibox() && !array_key_exists($fKey, $row)) {
                $row[$fKey] = '';
            }
        }
        foreach ($row as $key => $value) {
            if ($key === 'id' || !isset($fieldMap[$key])) {
                $newRow[$key] = $value;
            } else {
                $this->formatFieldIntoRow($newRow, $row, $fieldMap[$key], $allFields, true);
            }
        }
        $this->normalizeCanonicalSystemColumns($newRow);
        $this->maskSecretSettingFields($newRow, $row, $fieldMap);
        return $newRow;
    }

    /** @param array<string, mixed> $target @param array<string, mixed> $source @param list<FieldMetadata> $allFields */
    private function formatFieldIntoRow(
        array &$target, array $source, FieldMetadata $field, array $allFields, bool $isList,
    ): void {
        $key = $field->fieldKey;
        $val = $source[$key] ?? null;
        if ($this->tryTransformVirtualOrMmField($target, $source, $field, $allFields, $isList)
            || (!$isList && !array_key_exists($key, $source))
        ) {
            return;
        }
        PicklistBadgeMetadataResolver::attachBadge($target, $source, $key, $val, $field);
        if (SecretUiTypePolicy::isSecretField($field)) {
            $this->assignMaskedSecretField($target, $key, $val, $field);
            return;
        }
        if (CanonicalApiValueSerializer::isActive() && ($isList || $key !== 'id')) {
            $displayVal = $this->resolveFieldDisplayString($source, $key, $val, $field);
            $target[$key] = CanonicalApiValueSerializer::normalize($val, $field, $displayVal);
            $target[$key . '_display'] = $displayVal;
            $this->appendRelationCompanionMetadata($target, $source, $field, $val, $target[$key], $displayVal);
        } elseif ($isList) {
            $displayVal = $this->resolveFieldDisplayString($source, $key, $val, $field);
            $target[$key] = $displayVal;
            $this->appendRelationCompanionMetadata($target, $source, $field, $val, $val, $displayVal);
        } elseif (PicklistBadgeMetadataResolver::isChoiceDictionaryField($field)) {
            $target[$key . '_display'] = $this->resolveFieldDisplayString($source, $key, $val, $field);
        } elseif ($this->shouldTransformSingleRecordField($field, $key, $val)) {
            $target[$key] = $this->transformers?->transformRead($val, $field) ?? $val;
        }
    }

    /** @param array<string, mixed> $target @param array<string, mixed> $source @param list<FieldMetadata> $allFields */
    private function tryTransformVirtualOrMmField(
        array &$target, array $source, FieldMetadata $field, array $allFields, bool $isList,
    ): bool {
        $key = $field->fieldKey;
        $value = $source[$key] ?? null;
        $handled = true;
        if ($field->isRelationMmBadges()) {
            if ($isList) {
                $target[$key] = is_scalar($value) ? (string) $value : '';
            }
        } elseif ($field->isVirtualRelationOmnibox()) {
            $formatted = VirtualRelationOmniboxTransformer::formatOmniboxRecord($source, $field, $allFields);
            [$target[$key], $target[$key . '_badges']] = [$formatted['text'], $formatted['badges']];
        } elseif ($field->isVirtual()) {
            $composed = VirtualCompositeTransformer::formatCompositeRecord($source, $field);
            $target[$key] = ($composed !== '' || !$isList)
                ? $composed : (string) ($this->transformers?->transformRead($value, $field) ?? $value);
        } else {
            $handled = false;
        }
        return $handled;
    }

    /** @param array<string, mixed> $target @param array<string, mixed> $source */
    private function appendRelationCompanionMetadata(
        array &$target, array $source, FieldMetadata $field,
        mixed $rawValue, mixed $relIdVal, string $displayValue,
    ): void {
        $key = $field->fieldKey;
        $labelKey = $key . '_label';
        if ($field->hasRelation() && !empty($field->relationModule)) {
            [$target[$key . '_id'], $target[$key . '_module'], $target[$labelKey]] = [
                $relIdVal, $field->relationModule, $displayValue,
            ];
            if (isset($source[$key . '_avatar'])) {
                $target[$key . '_avatar'] = (string) $source[$key . '_avatar'];
            }
            if (!empty($source[$key . '_unlinked'])) {
                $target[$key . '_unlinked'] = true;
            }
        } elseif ($field->uitypeName === self::UITYPE_RELATION_POLYMORPHIC) {
            $parsed = PolymorphicRelationTransformer::parse($rawValue);
            if ($parsed !== null) {
                [$target[$key . '_id'], $target[$key . '_module']] = [(string) $parsed['id'], $parsed['module']];
            }
            if (isset($source[$labelKey])) {
                $target[$labelKey] = (string) $source[$labelKey];
            }
            if (!empty($source[$key . '_unlinked'])) {
                $target[$key . '_unlinked'] = true;
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function resolveFieldDisplayString(array $row, string $key, mixed $value, FieldMetadata $field): string
    {
        if (isset($row[$key . '_label'])) {
            return (string) $row[$key . '_label'];
        }
        if (isset($row[$key . '_labels']) && is_array($row[$key . '_labels'])) {
            return implode(', ', array_map('strval', $row[$key . '_labels']));
        }
        $scalarFallback = is_scalar($value) ? (string) $value : '';

        return ($this->transformers !== null && !is_array($value))
            ? (string) $this->transformers->transformRead($value, $field)
            : $scalarFallback;
    }

    /** @param array<string, mixed> $target */
    private function assignMaskedSecretField(array &$target, string $key, mixed $value, FieldMetadata $field): void
    {
        $transformed = ($this->transformers !== null && $this->transformers->hasTransformer($field->uitypeName))
            ? (string) $this->transformers->transformRead($value, $field)
            : null;
        $masked = CanonicalApiValueSerializer::maskSecretValue($value, $transformed);
        if (CanonicalApiValueSerializer::isActive()) {
            [$target[$key], $target[$key . '_display']] = [$masked, $masked ?? ''];
        } else {
            $target[$key] = $masked ?? '';
        }
    }

    /** @param array<string, mixed> $row */
    private function normalizeCanonicalSystemColumns(array &$row): void
    {
        if (!CanonicalApiValueSerializer::isActive()) {
            return;
        }
        foreach (['id', 'special_access', 'record_status'] as $intKey) {
            if (isset($row[$intKey]) && is_numeric($row[$intKey])) {
                $row[$intKey] = (int) $row[$intKey];
            }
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

    /** @param array<string, mixed> $targetRow @param array<string, mixed> $rawRow */
    private function maskSecretSettingFields(array &$targetRow, array $rawRow, array $fieldMap): void
    {
        foreach ($fieldMap as $key => $field) {
            $sk = $field->validationRules['secret_key_field'] ?? null;
            if (is_string($sk) && isset($rawRow[$sk], $targetRow[$key])) {
                $targetRow[$key] = SettingsSecretMasker::maskIfSecret((string) $rawRow[$sk], (string) $targetRow[$key]);
                if (isset($targetRow[$key . '_display'])) {
                    $targetRow[$key . '_display'] = $targetRow[$key];
                }
            }
        }
        if (isset($rawRow['setting_key'], $targetRow['setting_value'])) {
            $targetRow['setting_value'] = SettingsSecretMasker::maskIfSecret(
                (string) $rawRow['setting_key'], (string) $targetRow['setting_value']
            );
            if (isset($targetRow['setting_value_display'])) {
                $targetRow['setting_value_display'] = $targetRow['setting_value'];
            }
        }
    }
}
