<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Security\Support\RecordCapabilityEvaluator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Batch-enriches standard relation fields (`hasRelation()`) across one or many records,
 * grouping IDs by target table and key so each target table is queried at most once.
 */
final readonly class StandardRelationBatchEnricher
{
    public function __construct(
        private ScopedRecordLabelBatchLoader $batchLoader = new ScopedRecordLabelBatchLoader(),
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $relationFields
     * @return list<array<string, mixed>>
     */
    public function batchEnrich(
        PDO $pdo, array $rows, array $relationFields, ?PermissionContext $context = null,
    ): array {
        if ($rows === [] || $relationFields === []) {
            return $rows;
        }
        $verifyPrejoined = $context !== null && SqlModuleCatalogReader::isRealDriver($pdo);
        [$groups, $fieldGroups] = $this->collectTargets($pdo, $rows, $relationFields, $verifyPrejoined);
        if ($groups === []) {
            return $rows;
        }
        $resolvedByGroup = [];
        $unlinkedByGroup = [];
        foreach ($groups as $groupKey => $group) {
            $cols = $group['cols'];
            $spec = [
                'table' => $group['table'], 'pk' => $group['pk'],
                'cols' => $cols, 'module' => $group['module'],
            ];
            $res = $this->batchLoader->batchLoadDisplayLabelsAndLinkability(
                $pdo, $spec, array_values($group['ids']),
                static fn(array $row): ?string => self::joinLabelColumns($row, $cols), $context
            );
            $resolvedByGroup[$groupKey] = $res['labels'];
            $unlinkedByGroup[$groupKey] = $res['unlinked'];
        }

        return $this->applyLabels(
            $pdo, $rows, $relationFields, $fieldGroups, $resolvedByGroup, $unlinkedByGroup, $verifyPrejoined
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $relationFields
     * @return array{
     *     0: array<string, array{
     *         table: string, pk: string, cols: list<string>, module: string, ids: array<string, string>
     *     }>,
     *     1: array<string, string>
     * }
     */
    private function collectTargets(
        PDO $pdo, array $rows, array $relationFields, bool $verifyPrejoined,
    ): array {
        $groups = [];
        $fieldGroups = [];
        foreach ($relationFields as $field) {
            $spec = $this->parseFieldSpec($field);
            if ($spec !== null) {
                $fieldGroups[$field->fieldKey] = $spec['groupKey'];
                $this->collectFieldIds($pdo, $rows, $field->fieldKey, $spec, $groups, $verifyPrejoined);
            }
        }
        return [$groups, $fieldGroups];
    }

    /** @return array{groupKey: string, table: string, pk: string, cols: list<string>, module: string}|null */
    private function parseFieldSpec(FieldMetadata $field): ?array
    {
        $table = trim((string) $field->relationTable);
        $pk = ($field->relationKey !== null && $field->relationKey !== '') ? trim($field->relationKey) : 'id';
        $cols = array_values(array_filter(
            array_map('trim', explode(',', (string) $field->relationLabel)),
            static fn(string $c): bool => $c !== '' && SqlIdentifierValidator::isValid($c)
        ));
        if ($cols === [] || !SqlIdentifierValidator::isValid($table) || !SqlIdentifierValidator::isValid($pk)) {
            return null;
        }
        $module = trim((string) ($field->relationModule ?? ''));

        return [
            'groupKey' => $table . '|' . $pk . '|' . implode(',', $cols) . '|' . $module,
            'table'    => $table,
            'pk'       => $pk,
            'cols'     => $cols,
            'module'   => $module,
        ];
    }

    /**
     * @param list<array<string, mixed>>                                                             $rows
     * @param array{groupKey: string, table: string, pk: string, cols: list<string>, module: string} $spec
     * @param array<string, array{
     *     table: string, pk: string, cols: list<string>, module: string, ids: array<string, string>
     * }>                                                                                            $groups
     */
    private function collectFieldIds(
        PDO $pdo,
        array $rows,
        string $fieldKey,
        array $spec,
        array &$groups,
        bool $verifyPrejoined,
    ): void {
        $labelKey = $fieldKey . '_label';
        $checkLinkability = $verifyPrejoined && $this->requiresLinkabilityCheck($fieldKey, $spec);
        $structSpec = $fieldKey === CoOwnerSnapshotColumn::COLUMN
            ? $this->resolveStructureGroupSpec($pdo, $spec['table']) : null;
        foreach ($rows as $row) {
            if (!array_key_exists($fieldKey, $row) || (isset($row[$labelKey]) && !$checkLinkability)) {
                continue;
            }
            $this->collectSingleRowValue($row[$fieldKey], $fieldKey, $spec, $structSpec, $groups);
        }
    }

    /**
     * @param array{groupKey: string, table: string, pk: string, cols: list<string>, module: string}      $spec
     * @param array{groupKey: string, table: string, pk: string, cols: list<string>, module: string}|null $structSpec
     * @param array<string, array{
     *     table: string, pk: string, cols: list<string>, module: string, ids: array<string, string>
     * }> $groups
     */
    private function collectSingleRowValue(
        mixed $val, string $fieldKey, array $spec, ?array $structSpec, array &$groups,
    ): void {
        if ($val === null || $val === '' || $val === []) {
            return;
        }
        if ($fieldKey !== CoOwnerSnapshotColumn::COLUMN) {
            $this->appendValueIds($val, $spec['groupKey'], $spec, $groups);
            return;
        }
        $parsed = RecordCapabilityEvaluator::extractCoOwnerNamespaces($val);
        $this->appendValueIds($parsed['users'], $spec['groupKey'], $spec, $groups);
        if ($structSpec !== null && $parsed['structures'] !== []) {
            $this->appendValueIds($parsed['structures'], $structSpec['groupKey'], $structSpec, $groups);
        }
    }

    /** @param array{groupKey: string, table: string, pk: string, cols: list<string>, module: string} $spec */
    private function requiresLinkabilityCheck(string $fieldKey, array $spec): bool
    {
        return $fieldKey !== CoOwnerSnapshotColumn::COLUMN
            && $spec['module'] !== ''
            && !str_ends_with($spec['table'], 'mod_users_records')
            && !str_ends_with($spec['table'], 'mod_structure_records')
            && !str_contains($spec['table'], '_core_');
    }

    /** @return array{groupKey: string, table: string, pk: string, cols: list<string>, module: string}|null */
    private function resolveStructureGroupSpec(PDO $pdo, string $usersTable): ?array
    {
        $prefix = TierRegistry::extractTablePrefix($usersTable);
        $structTable = $prefix !== null ? $prefix . 'mod_structure_records' : '';
        if ($structTable === '' || !SqlTableSchemaHelper::hasColumn($pdo, $structTable, 'name')) {
            return null;
        }
        return [
            'groupKey' => $structTable . '|id|name|structure', 'table' => $structTable,
            'pk' => 'id', 'cols' => ['name'], 'module' => 'structure',
        ];
    }

    /**
     * @param array{groupKey: string, table: string, pk: string, cols: list<string>, module: string} $spec
     * @param array<string, array{
     *     table: string, pk: string, cols: list<string>, module: string, ids: array<string, string>
     * }> $groups
     */
    private function appendValueIds(mixed $val, string $groupKey, array $spec, array &$groups): void
    {
        foreach (is_array($val) ? $val : [$val] as $itemVal) {
            $idStr = trim((string) $itemVal);
            if ($idStr !== '' && $idStr !== '0') {
                $groups[$groupKey] ??= [
                    'table' => $spec['table'], 'pk' => $spec['pk'],
                    'cols' => $spec['cols'], 'module' => $spec['module'], 'ids' => [],
                ];
                $groups[$groupKey]['ids'][$idStr] = $idStr;
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata> $relationFields
     * @param array<string, string> $fieldGroups
     * @param array<string, array<string, string>> $resolvedByGroup
     * @param array<string, array<string, bool>> $unlinkedByGroup
     * @return list<array<string, mixed>>
     */
    private function applyLabels(
        PDO $pdo, array $rows, array $relationFields, array $fieldGroups,
        array $resolvedByGroup, array $unlinkedByGroup, bool $verifyPrejoined,
    ): array {
        $existingTables = [];
        foreach ($relationFields as $field) {
            $table = trim((string) $field->relationTable);
            if ($verifyPrejoined && $table !== '' && !isset($existingTables[$table])) {
                $existingTables[$table] = SqlTableSchemaHelper::tableExists($pdo, $table);
            }
        }
        foreach ($rows as &$row) {
            foreach ($relationFields as $field) {
                $this->applySingleFieldLabel(
                    $row,
                    $field,
                    $fieldGroups[$field->fieldKey] ?? null,
                    $resolvedByGroup,
                    $unlinkedByGroup,
                    $verifyPrejoined && ($existingTables[trim((string) $field->relationTable)] ?? false)
                );
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed>                 $row
     * @param array<string, array<string, string>> $resolvedByGroup
     * @param array<string, array<string, bool>>   $unlinkedByGroup
     */
    private function applySingleFieldLabel(
        array &$row,
        FieldMetadata $field,
        ?string $groupKey,
        array $resolvedByGroup,
        array $unlinkedByGroup,
        bool $reconcilePrejoined,
    ): void {
        $key = $field->fieldKey;
        $labelKey = $key . '_label';
        if ($groupKey === null || !array_key_exists($key, $row)) {
            return;
        }
        $rawVal = $row[$key];
        if ($rawVal === null || $rawVal === '' || $rawVal === []) {
            return;
        }
        $spec = $this->parseFieldSpec($field);
        $checkLink = $reconcilePrejoined && $spec !== null && $this->requiresLinkabilityCheck($key, $spec);
        if (isset($row[$labelKey]) && !$checkLink) {
            return;
        }
        $label = $this->resolveFieldDisplayLabel($rawVal, $field, $groupKey, $resolvedByGroup);
        if ($label !== null) {
            $row[$labelKey] = $label;
            if ($this->isAnyValueUnlinked($rawVal, $unlinkedByGroup[$groupKey] ?? [])) {
                $row[$key . '_unlinked'] = true;
            }
        } elseif ($checkLink) {
            unset($row[$labelKey]);
            $row[$key . '_unlinked'] = true;
        }
    }

    /** @param array<string, bool> $unlinkedMap */
    private function isAnyValueUnlinked(mixed $val, array $unlinkedMap): bool
    {
        if ($unlinkedMap === []) {
            return false;
        }
        $items = is_array($val) ? $val : [$val];
        foreach ($items as $itemVal) {
            $idStr = trim((string) $itemVal);
            if ($idStr !== '' && !empty($unlinkedMap[$idStr])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, array<string, string>> $resolvedByGroup */
    private function resolveFieldDisplayLabel(
        mixed $rawVal,
        FieldMetadata $field,
        string $groupKey,
        array $resolvedByGroup,
    ): ?string {
        if ($field->fieldKey !== CoOwnerSnapshotColumn::COLUMN) {
            return $this->formatLabel($rawVal, $resolvedByGroup[$groupKey] ?? []);
        }
        $prefix = TierRegistry::extractTablePrefix(trim($field->relationTable));
        $structLabels = [];
        if ($prefix !== null) {
            $structGroupKey = $prefix . 'mod_structure_records|id|name|structure';
            $structLabels = $resolvedByGroup[$structGroupKey] ?? [];
        }

        return $this->formatCoOwnerLabel($rawVal, $resolvedByGroup[$groupKey] ?? [], $structLabels);
    }

    /** @param array<string, string> $labelMap */
    private function formatLabel(mixed $val, array $labelMap): ?string
    {
        if (is_array($val)) {
            $labels = [];
            foreach ($val as $itemVal) {
                $idStr = trim((string) $itemVal);
                if ($idStr !== '' && isset($labelMap[$idStr])) {
                    $labels[] = $labelMap[$idStr];
                }
            }

            return $labels !== [] ? implode(', ', $labels) : null;
        }
        $idStr = trim((string) $val);

        return ($idStr !== '' && isset($labelMap[$idStr])) ? $labelMap[$idStr] : null;
    }

    /**
     * @param array<string, string> $userLabels
     * @param array<string, string> $structLabels
     */
    private function formatCoOwnerLabel(mixed $val, array $userLabels, array $structLabels): ?string
    {
        $parsed = RecordCapabilityEvaluator::extractCoOwnerNamespaces($val);
        $labels = [];
        foreach ($parsed['users'] as $uid) {
            $k = (string) $uid;
            if (isset($userLabels[$k])) {
                $labels[] = $userLabels[$k];
            }
        }
        foreach ($parsed['structures'] as $sid) {
            $k = (string) $sid;
            if (isset($structLabels[$k])) {
                $labels[] = $structLabels[$k];
            }
        }

        return $labels !== [] ? implode(', ', $labels) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $cols
     */
    private static function joinLabelColumns(array $row, array $cols): ?string
    {
        $parts = [];
        foreach ($cols as $col) {
            $val = isset($row[$col]) ? trim((string) $row[$col]) : '';
            if ($val !== '') {
                $parts[] = $val;
            }
        }
        $joined = implode(' ', $parts);

        return $joined !== '' ? $joined : null;
    }
}
