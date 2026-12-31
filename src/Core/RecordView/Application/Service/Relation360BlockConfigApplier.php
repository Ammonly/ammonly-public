<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\RecordView\Infrastructure\Repository\SqlRelation360BlockMetadataRepository;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use PDO;

/** Applies saved filters, status filters, sorting, limits, and column projections to 360° relation blocks. */
final readonly class Relation360BlockConfigApplier
{
    private SqlRelation360BlockMetadataRepository $metaRepo;
    private Relation360SingleRowCellProjector $cellProjector;

    public function __construct(
        ?SqlRelation360BlockMetadataRepository $metaRepo = null,
        ?Relation360SingleRowCellProjector $cellProjector = null,
    ) {
        $this->metaRepo = $metaRepo ?? new SqlRelation360BlockMetadataRepository();
        $this->cellProjector = $cellProjector ?? new Relation360SingleRowCellProjector();
    }

    /** @param list<array<string, mixed>> $blocks @param array<string, mixed> $viewConfig */
    public function apply(
        PDO $pdo, string $prefix, array $blocks, array $viewConfig, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $expanded = is_array($viewConfig['expanded_blocks'] ?? null) ? $viewConfig['expanded_blocks'] : [];
        $overflow = is_array($viewConfig['overflow_relations'] ?? null) ? $viewConfig['overflow_relations'] : [];
        $hideEmpty = (bool) ($viewConfig['hide_empty_relations'] ?? true);
        $blockCfgs = is_array($viewConfig['relation_block_configs'] ?? null)
            ? $viewConfig['relation_block_configs'] : [];
        $defLim = max(3, min(25, RuntimeSettingResolver::getInt(
            'record_360_relation_default_limit', $pdo, $prefix, 25
        )));
        $rawAllowed = RuntimeSettingResolver::getIntList('record_360_relation_allowed_limits', $pdo, $prefix);
        $ctx = [
            'expanded' => $expanded, 'overflow' => $overflow, 'hide_empty' => $hideEmpty,
            'default_limit' => $defLim, 'base_limits' => $rawAllowed !== [] ? $rawAllowed : [3, 5, 10, 15, 25],
        ];
        $targetMods = [];
        foreach ($blocks as $rel) {
            $tMod = strtolower(trim((string) ($rel['target_module'] ?? '')));
            if ($tMod !== '') {
                $targetMods[] = $tMod;
            }
        }
        $metaMap = $this->metaRepo->preloadForTargetModules($pdo, $prefix, $targetMods, $context, $guard);
        $enriched = [];
        foreach ($blocks as $rel) {
            $tMod = strtolower(trim((string) ($rel['target_module'] ?? '')));
            if ($tMod !== '') {
                $meta = $metaMap[$tMod] ?? $this->metaRepo->loadForTargetModule($pdo, $prefix, $tMod, $context, $guard);
                $rawCfg = is_array($blockCfgs[$tMod] ?? null) ? $blockCfgs[$tMod] : [];
                $enriched[] = $this->enrichSingleBlock($rel, $tMod, $meta, $rawCfg, $ctx);
            }
        }

        return $enriched;
    }

    /**
     * @param array<string, mixed> $rel @param array<string, mixed> $meta @param array<string, mixed> $rawCfg
     * @param array{
     *     expanded: list<string>, overflow: list<string>, hide_empty: bool,
     *     default_limit: int, base_limits: list<int>
     * } $ctx
     * @return array<string, mixed>
     */
    private function enrichSingleBlock(array $rel, string $tMod, array $meta, array $rawCfg, array $ctx): array
    {
        $rawPool = $rel['all_items'] ?? ($rel['items'] ?? []);
        $pool = is_array($rawPool) ? $rawPool : [];
        $defLim = $ctx['default_limit'];
        [$statusField, $statuses] = $this->supplementStatusOptions($meta, $pool);
        $filters = is_array($meta['filters'] ?? null) ? $meta['filters'] : [];
        $availCols = is_array($meta['columns'] ?? null) ? $meta['columns'] : [];
        $primaryLabel = trim((string) ($meta['primary_label'] ?? '')) ?: 'Name';
        $colMetaMap = [];
        foreach ($availCols as $c) {
            $colMetaMap[(string) $c['key']] = [
                'label'     => (string) $c['label'],
                'uitype_id' => (int) ($c['uitype_id'] ?? UiTypeId::StringInput->value),
            ];
        }

        $reqFilterId = max(0, (int) ($rawCfg['filter_id'] ?? 0));
        $activeFilter = array_find($filters, static fn(array $f): bool => (int) ($f['id'] ?? 0) === $reqFilterId);
        $filterId = $activeFilter !== null ? $reqFilterId : 0;
        $statusFilter = trim((string) ($rawCfg['status'] ?? ''));
        $limit = isset($rawCfg['limit']) ? max(1, min(25, (int) $rawCfg['limit'])) : $defLim;
        $showControls = !empty($rawCfg['show_controls']);
        [$sortBy, $sortDir] = $this->extractExplicitSort($rawCfg);
        $allowedLimits = array_values(array_unique([...$ctx['base_limits'], $defLim, $limit]));
        sort($allowedLimits);

        $explicitCols = $this->stripPersonDuplicateCols(
            $this->intersectReadableColumns($rawCfg['columns'] ?? [], $colMetaMap, $pool, 3), $pool
        );
        $filterCols = $activeFilter !== null ? $this->stripPersonDuplicateCols(
            $this->intersectReadableColumns($activeFilter['visible_fields'] ?? [], $colMetaMap, $pool, 4), $pool
        ) : [];
        $effectiveCols = $explicitCols !== [] ? $explicitCols : $filterCols;
        $matched = $this->filterAndSortPool($pool, $activeFilter, $statusField, $statusFilter, $sortBy, $sortDir);
        $isFiltered = $activeFilter !== null || $statusFilter !== '';
        $rel['unfiltered_count'] = (int) ($rel['total_count'] ?? count($pool));
        if ($isFiltered) {
            $rel['total_count'] = count($matched);
        }

        $isExpanded = in_array('relation:' . $tMod, $ctx['expanded'], true);
        $railSliceMax = $isExpanded ? max(8, $limit) : max(6, $limit);
        $projection = $this->cellProjector->projectRowsAndColumns(
            array_slice($matched, 0, $railSliceMax), $effectiveCols, $statusField, $colMetaMap, $explicitCols !== []
        );
        $projectedAll = $projection['rows'];
        $activeCfg = [
            'filter_id'     => $filterId,
            'status'        => $statusFilter,
            'limit'         => $limit,
            'columns'       => $explicitCols,
            'show_controls' => $showControls,
            'sort_by'       => $sortBy,
            'sort_dir'      => $sortDir,
        ];
        $isEmptyCollapse = $ctx['hide_empty'] && $rel['unfiltered_count'] === 0 && !$isFiltered;
        $isManualOverflow = in_array($tMod, $ctx['overflow'], true);

        return array_merge($rel, [
            'items' => array_slice($projectedAll, 0, $limit), 'paged_items' => $projectedAll,
            'page_limit' => $limit, 'default_limit' => $defLim, 'allowed_limits' => $allowedLimits,
            'primary_column_label' => $primaryLabel, 'display_columns' => $projection['display_columns'],
            'show_controls' => $showControls, 'sort_by' => $sortBy, 'sort_dir' => $sortDir,
            'is_expanded' => $isExpanded,
            'is_overflow' => $isManualOverflow || $isEmptyCollapse,
            'is_empty_collapse' => $isEmptyCollapse,
            'has_custom_config' => $isFiltered || $limit !== $defLim || $explicitCols !== []
                || $showControls || $sortBy !== '',
            'active_config' => $activeCfg,
            'settings_payload' => $this->buildCompactSettingsPayload(
                $tMod, (string) ($rel['label'] ?? $tMod), $statusField, $statuses, $filters, $availCols, $activeCfg
            ),
        ]);
    }

    /**
     * @param list<array<string, mixed>> $statuses
     * @param list<array<string, mixed>> $filters
     * @param list<array<string, mixed>> $availCols
     * @param array<string, mixed>       $activeCfg
     * @return array<string, mixed>
     */
    private function buildCompactSettingsPayload(
        string $tMod,
        string $label,
        string $statusField,
        array $statuses,
        array $filters,
        array $availCols,
        array $activeCfg,
    ): array {
        $fltOut = array_map(static function (array $f): array {
            $item = ['id' => (int) $f['id'], 'label' => (string) $f['label']];
            if (!empty($f['is_default'])) {
                $item['is_default'] = true;
            }
            $vis = array_slice($f['visible_fields'] ?? [], 0, 3);
            if ($vis !== []) {
                $item['visible_fields'] = $vis;
            }
            return $item;
        }, array_slice($filters, 0, 5));
        $compactCols = array_map(static fn(array $c): array => [
            'key' => (string) ($c['key'] ?? ''), 'label' => (string) ($c['label'] ?? ''),
        ], array_slice($availCols, 0, 8));
        $compactStatuses = array_map(static function (array $s): array {
            $val = (string) ($s['value'] ?? '');
            $lbl = (string) ($s['label'] ?? $val);
            return $lbl !== $val ? ['value' => $val, 'label' => $lbl] : ['value' => $val];
        }, array_slice($statuses, 0, 10));

        return [
            'target_module' => $tMod, 'label' => $label, 'status_field' => $statusField,
            'statuses' => $compactStatuses, 'filters' => $fltOut,
            'available_columns' => $compactCols, 'active_config' => $activeCfg,
        ];
    }

    /** @param array<string, mixed> $rawCfg @return array{0: string, 1: string} */
    private function extractExplicitSort(array $rawCfg): array
    {
        $rawKey = strtolower(trim((string) ($rawCfg['sort_by'] ?? '')));
        if ($rawKey !== 'primary' && preg_match(RecordViewPreferenceSanitizer::IDENT_PATTERN, $rawKey) !== 1) {
            return ['', ''];
        }
        $rawDir = strtolower(trim((string) ($rawCfg['sort_dir'] ?? 'asc')));

        return [$rawKey, in_array($rawDir, ['asc', 'desc'], true) ? $rawDir : 'asc'];
    }

    /** @param list<string> $cols @param list<array<string, mixed>> $pool @return list<string> */
    private function stripPersonDuplicateCols(array $cols, array $pool): array
    {
        $sample = is_array($pool[0]['fields'] ?? null) ? $pool[0]['fields'] : [];
        if (!array_key_exists('first_name', $sample) || !array_key_exists('last_name', $sample)) {
            return $cols;
        }

        return array_values(array_filter(
            $cols,
            static fn(string $c): bool => !in_array($c, Relation360SingleRowCellProjector::PERSON_TITLE_KEYS, true)
        ));
    }

    /**
     * @param array<string, mixed> $meta @param list<array<string, mixed>> $pool
     * @return array{0: string, 1: list<array{value: string, label: string}>}
     */
    public function supplementStatusOptions(array $meta, array $pool): array
    {
        $statusField = (string) ($meta['status_field'] ?? '');
        $statuses = is_array($meta['statuses'] ?? null) ? $meta['statuses'] : [];
        $seen = [];
        foreach ($statuses as $s) {
            $seen[mb_strtolower((string) ($s['value'] ?? ''))] = true;
        }
        foreach ($pool as $item) {
            $val = trim((string) ($item['status'] ?? ''));
            $low = mb_strtolower($val);
            if ($val !== '' && !isset($seen[$low])) {
                $seen[$low] = true;
                $statuses[] = ['value' => $val, 'label' => $val];
                $statusField = $statusField !== '' ? $statusField : 'status';
            }
        }

        return [$statusField, $statuses];
    }

    /**
     * @param array<string, array{label: string, uitype_id: int}> $colMap
     * @param list<array<string, mixed>> $pool @return list<string>
     */
    private function intersectReadableColumns(mixed $rawCols, array $colMap, array $pool, int $max): array
    {
        if (!is_array($rawCols)) {
            return [];
        }
        $sample = is_array($pool[0]['fields'] ?? null) ? $pool[0]['fields'] : [];
        $out = [];
        foreach ($rawCols as $c) {
            $k = strtolower(trim((string) $c));
            if ($k !== '' && (isset($colMap[$k]) || array_key_exists($k, $sample)) && !in_array($k, $out, true)) {
                $out[] = $k;
                if (count($out) === $max) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $pool @param array<string, mixed>|null $flt
     * @return list<array<string, mixed>>
     */
    public function filterAndSortPool(
        array $pool,
        ?array $flt,
        string $stField,
        string $stFilter,
        string $explicitSortBy = '',
        string $explicitSortDir = '',
    ): array {
        $conds = is_array($flt['conditions'] ?? null) ? $flt['conditions'] : [];
        $filtered = array_values(array_filter(
            $pool, fn(array $it): bool => $this->itemMatchesFilterAndStatus($it, $conds, $stField, $stFilter)
        ));
        if ($explicitSortBy !== '') {
            $asc = strtolower($explicitSortDir) !== 'desc';
            usort(
                $filtered,
                fn(array $a, array $b): int => $this->cellProjector->compareItems($a, $b, $explicitSortBy, $asc)
            );
        } elseif ($flt !== null) {
            $sortKey = (string) ($flt['default_sort'] ?? 'id');
            $asc = strtoupper((string) ($flt['default_order'] ?? 'DESC')) === 'ASC';
            usort($filtered, fn(array $a, array $b): int => $this->cellProjector->compareItems($a, $b, $sortKey, $asc));
        }

        return $filtered;
    }

    /** @param array<string, mixed> $item @param list<array<string, mixed>> $conds */
    private function itemMatchesFilterAndStatus(array $item, array $conds, string $stField, string $stFilter): bool
    {
        if ($conds !== [] && !$this->matchesAllConditions($item, $conds)) {
            return false;
        }
        if ($stFilter === '') {
            return true;
        }
        $rowSt = $this->cellProjector->readItemField($item, $stField !== '' ? $stField : 'status');

        return mb_strtolower($rowSt !== '' ? $rowSt : (string) ($item['status'] ?? '')) === mb_strtolower($stFilter);
    }

    /** @param array<string, mixed> $item @param list<array<string, mixed>> $conditions */
    private function matchesAllConditions(array $item, array $conditions): bool
    {
        foreach ($conditions as $rule) {
            $field = strtolower(trim((string) ($rule['field'] ?? '')));
            $op = strtolower(trim((string) ($rule['operator'] ?? 'eq')));
            $actual = $field !== '' ? $this->cellProjector->readItemField($item, $field) : '';
            if ($field !== '' && !$this->evaluateCondition($actual, $op, $rule['value'] ?? '')) {
                return false;
            }
        }

        return true;
    }

    private function evaluateCondition(string $actual, string $op, mixed $expected): bool
    {
        $actLow = mb_strtolower($actual);
        $expList = is_array($expected)
            ? array_map(static fn(mixed $v): string => mb_strtolower(trim((string) $v)), $expected)
            : [mb_strtolower(trim((string) $expected))];
        $expStr = $expList[0] ?? '';

        return match ($op) {
            'eq', 'equals', '=', 'in'           => in_array($actLow, $expList, true),
            'neq', 'not_equals', '!=', 'not_in' => !in_array($actLow, $expList, true),
            'contains', 'like'                  => $expStr === '' || str_contains($actLow, trim($expStr, '%')),
            'not_contains', 'not_like'          => $expStr === '' || !str_contains($actLow, trim($expStr, '%')),
            'gt', 'greater_than'                => (float) $actual > (float) $expStr,
            'gte', 'greater_or_equal'           => (float) $actual >= (float) $expStr,
            'lt', 'less_than'                   => (float) $actual < (float) $expStr,
            'lte', 'less_or_equal'              => (float) $actual <= (float) $expStr,
            'is_empty', 'is_null'               => $actual === '',
            'is_not_empty', 'is_not_null'       => $actual !== '',
            'is_true'                           => in_array($actLow, ['1', 'true', 'yes'], true),
            'is_false'                          => in_array($actLow, ['0', 'false', 'no', ''], true),
            default                             => true,
        };
    }
}
