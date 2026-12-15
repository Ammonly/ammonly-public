<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\RelationMmBadgesQueryRepositoryInterface;
use App\Core\Engine\Infrastructure\Repository\SqlRelationMmBadgesQueryRepository;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;

/**
 * Batch-hydrates read-only M:M badge fields (`UIType 7010` `relation_mm_badges`) in a single query (`0` N+1)
 * while enforcing `special_access = 1` and centralized `PermissionGuard` (`canView` + `canRecord`) checks.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RelationMmBadgesBatchEnricher
{
    public function __construct(
        private ?PermissionGuard $guard = null,
        private ?RelationMmBadgesQueryRepositoryInterface $queryRepository = null,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $mmFields
     * @return list<array<string, mixed>>
     */
    public function batchEnrich(
        PDO $pdo,
        array $rows,
        array $mmFields,
        ?PermissionContext $context = null,
    ): array {
        if ($rows === [] || $mmFields === []) {
            return $rows;
        }

        $sourceIds = $this->collectSourceIds($rows);
        if ($sourceIds === []) {
            return $this->assignEmptyFieldPayloads($rows, $mmFields);
        }

        foreach ($mmFields as $field) {
            $grouped = $this->fetchAuthorizedBadgesBySourceId($pdo, $field, $sourceIds, $context);
            $rows = $this->applyGroupedBadgesToRows($rows, $field, $grouped);
        }

        return $rows;
    }

    /**
     * Resolves pivot and target table specification from `FieldMetadata::$validationRules`.
     *
     * @return array{
     *     pivot_table: string,
     *     source_fk: string,
     *     target_fk: string,
     *     target_table: string,
     *     target_key: string,
     *     target_label: string,
     *     target_module: string
     * }|null
     */
    public static function resolvePivotSpec(FieldMetadata $field, ?string $tierPrefix = null): ?array
    {
        $rules = $field->validationRules;
        $rawPivot = trim((string) ($rules['pivot_table'] ?? ''));
        $srcFk = trim((string) ($rules['source_fk'] ?? ''));
        $tgtFk = trim((string) ($rules['target_fk'] ?? ''));
        $rawTargetTable = trim((string) ($field->relationTable ?? ($rules['target_table'] ?? '')));
        $tgtKey = trim((string) ($field->relationKey ?? 'id')) ?: 'id';
        $tgtLabel = trim((string) ($field->relationLabel ?? 'name')) ?: 'name';
        $tgtMod = trim((string) ($field->relationModule ?? ''));

        if ($rawPivot === '' || $srcFk === '' || $tgtFk === '' || $rawTargetTable === '') {
            return null;
        }

        $effectivePrefix = $tierPrefix
            ?? TierRegistry::extractTablePrefix(strtolower($rawTargetTable))
            ?? TierRegistry::extractTablePrefix(strtolower($rawPivot));
        $pivotTable = $effectivePrefix !== null
            ? TierRegistry::replaceTablePrefix($rawPivot, $effectivePrefix)
            : $rawPivot;
        $targetTable = $effectivePrefix !== null
            ? TierRegistry::replaceTablePrefix($rawTargetTable, $effectivePrefix)
            : $rawTargetTable;

        $hasInvalidIdent = array_any(
            [$pivotTable, $srcFk, $tgtFk, $targetTable, $tgtKey],
            static fn(string $ident): bool => !SqlIdentifierValidator::isValid($ident)
        );
        $labelCols = array_values(array_filter(array_map('trim', explode(',', $tgtLabel))));
        $hasBadCol = array_any($labelCols, static fn(string $c): bool => !SqlIdentifierValidator::isValid($c));
        if ($hasInvalidIdent || $labelCols === [] || $hasBadCol) {
            return null;
        }

        return [
            'pivot_table'   => $pivotTable,
            'source_fk'     => $srcFk,
            'target_fk'     => $tgtFk,
            'target_table'  => $targetTable,
            'target_key'    => $tgtKey,
            'target_label'  => implode(',', $labelCols),
            'target_module' => $tgtMod,
        ];
    }

    /**
     * @param list<int> $sourceIds
     * @return array<int, list<array{id: int, label: string, module: string, linkable: bool}>>
     */
    private function fetchAuthorizedBadgesBySourceId(
        PDO $pdo,
        FieldMetadata $field,
        array $sourceIds,
        ?PermissionContext $context,
    ): array {
        $spec = self::resolvePivotSpec($field);
        $repo = $this->queryRepository ?? new SqlRelationMmBadgesQueryRepository($pdo);
        if ($spec === null || !$repo->hasPivotAndTargetTables($spec)) {
            return [];
        }

        $canViewModule = $this->canViewTargetModule($spec['target_module'], $context);
        if (!$canViewModule && $this->guard !== null && $context !== null) {
            return [];
        }

        $rawRows = $repo->fetchBatchPivotRows($spec, $sourceIds);
        $grouped = [];
        foreach ($rawRows as $r) {
            $srcId = (int) ($r['src_id'] ?? 0);
            $tgtId = (int) ($r['tgt_id'] ?? 0);
            $lbl = trim((string) ($r['tgt_label'] ?? ''));
            $readable = $this->canReadTargetRow($r, $spec['target_module'], $context);
            if ($srcId <= 0 || $tgtId <= 0 || $lbl === '' || !$readable) {
                continue;
            }
            $grouped[$srcId][] = [
                'id'       => $tgtId,
                'label'    => $lbl,
                'module'   => $spec['target_module'],
                'linkable' => $canViewModule && $spec['target_module'] !== '',
            ];
        }

        return $grouped;
    }

    private function canViewTargetModule(string $targetModule, ?PermissionContext $context): bool
    {
        if ($targetModule === '' || $this->guard === null || $context === null) {
            return true;
        }

        return $context->isAuthenticated() && $this->guard->canView($context, 'module', $targetModule);
    }

    /** @param array<string, mixed> $row */
    private function canReadTargetRow(array $row, string $targetModule, ?PermissionContext $context): bool
    {
        if ($this->guard === null || $context === null || $targetModule === '') {
            return true;
        }
        if (!$context->isAuthenticated()) {
            return false;
        }
        $subject = [
            'id'             => (int) ($row['tgt_id'] ?? 0),
            'module'         => $targetModule,
            'module_name'    => $targetModule,
            'owner'          => isset($row['owner']) ? (int) $row['owner'] : 1,
            'created_by'     => isset($row['created_by']) ? (int) $row['created_by'] : 1,
            'special_access' => isset($row['special_access']) ? (int) $row['special_access'] : 1,
        ];
        if (isset($row['company_id'])) {
            $subject['company_id'] = (int) $row['company_id'];
        }

        return $this->guard->canRecord($context, $subject, 'read');
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function collectSourceIds(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<FieldMetadata>        $mmFields
     * @return list<array<string, mixed>>
     */
    private function assignEmptyFieldPayloads(array $rows, array $mmFields): array
    {
        foreach ($rows as &$row) {
            foreach ($mmFields as $field) {
                $key = $field->fieldKey;
                $row[$key] = '';
                $row[$key . '_items'] = [];
                $row[$key . '_badges'] = [];
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * @param list<array<string, mixed>>                                                  $rows
     * @param array<int, list<array{id: int, label: string, module: string, linkable: bool}>> $grouped
     * @return list<array<string, mixed>>
     */
    private function applyGroupedBadgesToRows(array $rows, FieldMetadata $field, array $grouped): array
    {
        $key = $field->fieldKey;
        foreach ($rows as &$row) {
            $srcId = isset($row['id']) ? (int) $row['id'] : 0;
            $items = $grouped[$srcId] ?? [];
            $labels = array_map(static fn(array $it): string => $it['label'], $items);
            $row[$key] = implode(', ', $labels);
            $row[$key . '_items'] = $items;
            $row[$key . '_badges'] = array_map(
                static fn(array $it): array => [
                    'id'       => $it['id'],
                    'label'    => $it['label'],
                    'module'   => $it['module'],
                    'linkable' => $it['linkable'],
                    'color'    => 'azure',
                    'icon'     => 'bi bi-megaphone',
                ],
                $items
            );
        }
        unset($row);

        return $rows;
    }
}
