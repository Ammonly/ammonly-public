<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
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
        PDO $pdo,
        array $rows,
        array $relationFields,
        ?PermissionContext $context = null,
    ): array {
        if ($rows === [] || $relationFields === []) {
            return $rows;
        }

        [$groups, $fieldGroups] = $this->collectTargets($rows, $relationFields);
        if ($groups === []) {
            return $rows;
        }

        $resolvedByGroup = [];
        foreach ($groups as $groupKey => $group) {
            $cols = $group['cols'];
            $resolvedByGroup[$groupKey] = $this->batchLoader->batchLoadFormattedLabels(
                $pdo,
                [
                    'table'  => $group['table'],
                    'pk'     => $group['pk'],
                    'cols'   => $cols,
                    'module' => $group['module'],
                ],
                array_values($group['ids']),
                static fn(array $row): ?string => self::joinLabelColumns($row, $cols),
                $context
            );
        }

        return $this->applyLabels($rows, $relationFields, $fieldGroups, $resolvedByGroup);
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
    private function collectTargets(array $rows, array $relationFields): array
    {
        $groups = [];
        $fieldGroups = [];
        foreach ($relationFields as $field) {
            $spec = $this->parseFieldSpec($field);
            if ($spec === null) {
                continue;
            }
            $fieldGroups[$field->fieldKey] = $spec['groupKey'];
            $this->collectFieldIds($rows, $field->fieldKey, $spec, $groups);
        }

        return [$groups, $fieldGroups];
    }

    /** @return array{groupKey: string, table: string, pk: string, cols: list<string>, module: string}|null */
    private function parseFieldSpec(FieldMetadata $field): ?array
    {
        $table = trim($field->relationTable);
        $pk = $field->relationKey !== '' ? trim($field->relationKey) : 'id';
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
    private function collectFieldIds(array $rows, string $fieldKey, array $spec, array &$groups): void
    {
        $labelKey = $fieldKey . '_label';
        $groupKey = $spec['groupKey'];
        foreach ($rows as $row) {
            if (isset($row[$labelKey]) || !array_key_exists($fieldKey, $row)) {
                continue;
            }
            $val = $row[$fieldKey];
            if ($val === null || $val === '' || $val === []) {
                continue;
            }
            $this->appendValueIds($val, $groupKey, $spec, $groups);
        }
    }

    /**
     * @param array{groupKey: string, table: string, pk: string, cols: list<string>, module: string} $spec
     * @param array<string, array{
     *     table: string, pk: string, cols: list<string>, module: string, ids: array<string, string>
     * }>                                                                                            $groups
     */
    private function appendValueIds(mixed $val, string $groupKey, array $spec, array &$groups): void
    {
        $items = is_array($val) ? $val : [$val];
        foreach ($items as $itemVal) {
            $idStr = trim((string) $itemVal);
            if ($idStr !== '' && $idStr !== '0') {
                $groups[$groupKey] ??= [
                    'table'  => $spec['table'],
                    'pk'     => $spec['pk'],
                    'cols'   => $spec['cols'],
                    'module' => $spec['module'],
                    'ids'    => [],
                ];
                $groups[$groupKey]['ids'][$idStr] = $idStr;
            }
        }
    }

    /**
     * @param list<array<string, mixed>>           $rows
     * @param list<FieldMetadata>                  $relationFields
     * @param array<string, string>                $fieldGroups
     * @param array<string, array<string, string>> $resolvedByGroup
     * @return list<array<string, mixed>>
     */
    private function applyLabels(
        array $rows,
        array $relationFields,
        array $fieldGroups,
        array $resolvedByGroup,
    ): array {
        foreach ($rows as &$row) {
            foreach ($relationFields as $field) {
                $key = $field->fieldKey;
                $labelKey = $key . '_label';
                $groupKey = $fieldGroups[$key] ?? null;
                if ($groupKey === null || isset($row[$labelKey]) || !array_key_exists($key, $row)) {
                    continue;
                }
                $label = $this->formatLabel($row[$key], $resolvedByGroup[$groupKey] ?? []);
                if ($label !== null) {
                    $row[$labelKey] = $label;
                }
            }
        }
        unset($row);

        return $rows;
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
