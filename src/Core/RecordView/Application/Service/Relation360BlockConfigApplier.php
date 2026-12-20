<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\RecordView\Infrastructure\Repository\SqlRelation360BlockMetadataRepository;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use PDO;

/**
 * Applies per-user saved filter conditions, status filters, row limits, single-row 3-column projections,
 * default-collapsed state, and "More" (`overflow_relations`) flags to 360° right-column relation blocks.
 */
final readonly class Relation360BlockConfigApplier
{
    private SqlRelation360BlockMetadataRepository $metaRepo;

    public function __construct(?SqlRelation360BlockMetadataRepository $metaRepo = null)
    {
        $this->metaRepo = $metaRepo ?? new SqlRelation360BlockMetadataRepository();
    }

    /** @param list<array<string, mixed>> $blocks @param array<string, mixed> $viewConfig */
    public function apply(
        PDO $pdo, string $prefix, array $blocks, array $viewConfig,
        PermissionContext $context, PermissionGuard $guard,
    ): array {
        $expandedBlocks = is_array($viewConfig['expanded_blocks'] ?? null) ? $viewConfig['expanded_blocks'] : [];
        $overflowRels = is_array($viewConfig['overflow_relations'] ?? null) ? $viewConfig['overflow_relations'] : [];
        $blockConfigs = is_array($viewConfig['relation_block_configs'] ?? null)
            ? $viewConfig['relation_block_configs'] : [];
        $defaultLimit = max(3, min(25, RuntimeSettingResolver::getInt(
            'record_360_relation_default_limit', $pdo, $prefix, 25
        )));
        $rawAllowed = RuntimeSettingResolver::getIntList('record_360_relation_allowed_limits', $pdo, $prefix);
        $baseLimits = $rawAllowed !== [] ? $rawAllowed : [3, 5, 10, 15, 25];

        $layoutCtx = [
            'expanded' => $expandedBlocks, 'overflow' => $overflowRels,
            'default_limit' => $defaultLimit, 'base_limits' => $baseLimits,
        ];
        $enriched = [];
        foreach ($blocks as $rel) {
            $tMod = strtolower(trim((string) ($rel['target_module'] ?? '')));
            if ($tMod === '') {
                continue;
            }
            $meta = $this->metaRepo->loadForTargetModule($pdo, $prefix, $tMod, $context, $guard);
            $rawCfg = is_array($blockConfigs[$tMod] ?? null) ? $blockConfigs[$tMod] : [];
            $enriched[] = $this->enrichSingleBlock($rel, $tMod, $meta, $rawCfg, $layoutCtx);
        }

        return $enriched;
    }

    /**
     * @param array<string, mixed> $rel
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $rawCfg
     * @param array{
     *     expanded: list<string>, overflow: list<string>, default_limit: int, base_limits: list<int>
     * } $layoutCtx
     * @return array<string, mixed>
     */
    private function enrichSingleBlock(
        array $rel, string $tMod, array $meta, array $rawCfg, array $layoutCtx,
    ): array {
        $pool = [];
        if (is_array($rel['all_items'] ?? null)) {
            $pool = $rel['all_items'];
        } elseif (is_array($rel['items'] ?? null)) {
            $pool = $rel['items'];
        }
        $defaultLimit = $layoutCtx['default_limit'];
        [$statusField, $statuses] = $this->supplementStatusOptions($meta, $pool);
        $filters = is_array($meta['filters'] ?? null) ? $meta['filters'] : [];
        $availCols = is_array($meta['columns'] ?? null) ? $meta['columns'] : [];
        $colLabelMap = [];
        foreach ($availCols as $c) {
            $colLabelMap[(string) $c['key']] = (string) $c['label'];
        }

        $reqFilterId = max(0, (int) ($rawCfg['filter_id'] ?? 0));
        $activeFilter = array_find($filters, static fn(array $f): bool => (int) ($f['id'] ?? 0) === $reqFilterId);
        $filterId = $activeFilter !== null ? $reqFilterId : 0;
        $statusFilter = trim((string) ($rawCfg['status'] ?? ''));
        $limit = isset($rawCfg['limit']) ? max(1, min(25, (int) $rawCfg['limit'])) : $defaultLimit;
        $allowedLimits = array_values(array_unique([...$layoutCtx['base_limits'], $defaultLimit, $limit]));
        sort($allowedLimits);

        $explicitCols = $this->intersectReadableColumns($rawCfg['columns'] ?? [], $colLabelMap, $pool);
        $filterCols = $activeFilter !== null
            ? $this->intersectReadableColumns($activeFilter['visible_fields'] ?? [], $colLabelMap, $pool)
            : [];
        $effectiveCols = $explicitCols !== [] ? $explicitCols : $filterCols;

        $unfilteredCount = (int) ($rel['total_count'] ?? count($pool));
        $matched = $this->filterAndSortPool($pool, $activeFilter, $statusField, $statusFilter);
        $isFiltered = $activeFilter !== null || $statusFilter !== '';
        $rel['unfiltered_count'] = $unfilteredCount;
        if ($isFiltered) {
            $rel['total_count'] = count($matched);
        }

        $projectedAll = array_map(
            fn(array $item): array => $this->projectSingleRowCells($item, $effectiveCols, $statusField),
            array_slice($matched, 0, 100)
        );
        $rel['items'] = array_slice($projectedAll, 0, $limit);
        $rel['paged_items'] = $projectedAll;
        $rel['page_limit'] = $limit;
        $rel['default_limit'] = $defaultLimit;
        $rel['allowed_limits'] = $allowedLimits;
        $rel['is_expanded'] = in_array('relation:' . $tMod, $layoutCtx['expanded'], true);
        $rel['is_overflow'] = in_array($tMod, $layoutCtx['overflow'], true);
        $rel['has_custom_config'] = $isFiltered || $limit !== $defaultLimit || $explicitCols !== [];
        $activeCfg = [
            'filter_id' => $filterId, 'status' => $statusFilter, 'limit' => $limit, 'columns' => $explicitCols,
        ];
        $rel['active_config'] = $activeCfg;
        $rel['settings_payload'] = [
            'target_module' => $tMod, 'label' => (string) ($rel['label'] ?? $tMod),
            'status_field' => $statusField, 'statuses' => $statuses,
            'filters' => array_map(static fn(array $f): array => [
                'id' => (int) $f['id'], 'label' => (string) $f['label'],
                'is_default' => !empty($f['is_default']),
                'visible_fields' => array_slice($f['visible_fields'] ?? [], 0, 3),
            ], $filters),
            'available_columns' => array_slice($availCols, 0, 30),
            'active_config' => $activeCfg,
        ];

        return $rel;
    }

    /**
     * @param array<string, mixed>       $meta
     * @param list<array<string, mixed>> $pool
     * @return array{0: string, 1: list<array{value: string, label: string}>}
     */
    private function supplementStatusOptions(array $meta, array $pool): array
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
                if ($statusField === '') {
                    $statusField = 'status';
                }
            }
        }

        return [$statusField, $statuses];
    }

    /**
     * @param mixed                      $rawCols
     * @param array<string, string>      $colLabelMap
     * @param list<array<string, mixed>> $pool
     * @return list<string>
     */
    private function intersectReadableColumns(mixed $rawCols, array $colLabelMap, array $pool): array
    {
        if (!is_array($rawCols)) {
            return [];
        }
        $sampleFields = is_array($pool[0]['fields'] ?? null) ? $pool[0]['fields'] : [];
        $out = [];
        foreach ($rawCols as $c) {
            $k = strtolower(trim((string) $c));
            $exists = isset($colLabelMap[$k]) || array_key_exists($k, $sampleFields);
            if ($k !== '' && $exists && !in_array($k, $out, true)) {
                $out[] = $k;
                if (count($out) === 3) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $pool
     * @param array<string, mixed>|null  $activeFilter
     * @return list<array<string, mixed>>
     */
    private function filterAndSortPool(
        array $pool,
        ?array $activeFilter,
        string $statusField,
        string $statusFilter,
    ): array {
        $conditions = is_array($activeFilter['conditions'] ?? null) ? $activeFilter['conditions'] : [];
        $filtered = array_values(array_filter(
            $pool,
            fn(array $item): bool => $this->itemMatchesFilterAndStatus($item, $conditions, $statusField, $statusFilter)
        ));
        if ($activeFilter === null) {
            return $filtered;
        }
        $sortKey = (string) ($activeFilter['default_sort'] ?? 'id');
        $asc = strtoupper((string) ($activeFilter['default_order'] ?? 'DESC')) === 'ASC';
        usort($filtered, fn(array $a, array $b): int => $this->comparePoolItems($a, $b, $sortKey, $asc));

        return $filtered;
    }

    /**
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $conditions
     */
    private function itemMatchesFilterAndStatus(
        array $item, array $conditions, string $statusField, string $statusFilter,
    ): bool {
        if ($conditions !== [] && !$this->matchesAllConditions($item, $conditions)) {
            return false;
        }
        if ($statusFilter === '') {
            return true;
        }
        $rowStatus = $this->readItemField($item, $statusField !== '' ? $statusField : 'status');
        $effective = $rowStatus !== '' ? $rowStatus : (string) ($item['status'] ?? '');

        return mb_strtolower($effective) === mb_strtolower($statusFilter);
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private function comparePoolItems(array $a, array $b, string $sortKey, bool $asc): int
    {
        $va = $this->readItemField($a, $sortKey);
        $vb = $this->readItemField($b, $sortKey);
        $cmp = (is_numeric($va) && is_numeric($vb)) ? ((float) $va <=> (float) $vb) : strnatcasecmp($va, $vb);

        return $asc ? $cmp : -$cmp;
    }

    /**
     * @param array<string, mixed>       $item
     * @param list<array<string, mixed>> $conditions
     */
    private function matchesAllConditions(array $item, array $conditions): bool
    {
        foreach ($conditions as $rule) {
            $field = strtolower(trim((string) ($rule['field'] ?? '')));
            if ($field === '') {
                continue;
            }
            $op = strtolower(trim((string) ($rule['operator'] ?? 'eq')));
            $expected = $rule['value'] ?? '';
            $actual = $this->readItemField($item, $field);
            if (!$this->evaluateCondition($actual, $op, $expected)) {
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
            'eq', 'equals', '='          => in_array($actLow, $expList, true),
            'neq', 'not_equals', '!='    => !in_array($actLow, $expList, true),
            'in'                         => in_array($actLow, $expList, true),
            'not_in'                     => !in_array($actLow, $expList, true),
            'contains', 'like'           => $expStr === '' || str_contains($actLow, trim($expStr, '%')),
            'not_contains', 'not_like'   => $expStr === '' || !str_contains($actLow, trim($expStr, '%')),
            'gt', 'greater_than'         => (float) $actual > (float) $expStr,
            'gte', 'greater_or_equal'    => (float) $actual >= (float) $expStr,
            'lt', 'less_than'            => (float) $actual < (float) $expStr,
            'lte', 'less_or_equal'       => (float) $actual <= (float) $expStr,
            'is_empty', 'is_null'        => $actual === '',
            'is_not_empty', 'is_not_null'=> $actual !== '',
            'is_true'                    => in_array($actLow, ['1', 'true', 'yes'], true),
            'is_false'                   => in_array($actLow, ['0', 'false', 'no', ''], true),
            default                      => true,
        };
    }

    /**
     * @param array<string, mixed> $item
     * @param list<string>         $cols
     * @return array<string, mixed>
     */
    private function projectSingleRowCells(array $item, array $cols, string $statusField): array
    {
        if ($cols === []) {
            return $this->projectDefaultSingleRowCells($item);
        }
        $primaryVal = $this->formatColumnDisplay($item, $cols[0]);
        $item['primary_text'] = $primaryVal !== '' ? $primaryVal : (string) ($item['title'] ?? ('#' . $item['id']));
        $secondary = [];
        foreach (array_slice($cols, 1, 2) as $colKey) {
            $val = $this->formatColumnDisplay($item, $colKey);
            if ($val === '') {
                continue;
            }
            $isStatus = $colKey === $statusField || in_array($colKey, Relation360RowProjector::STATUS_CANDIDATES, true);
            $isNum = in_array($colKey, Relation360RowProjector::AMOUNT_CANDIDATES, true)
                || in_array($colKey, Relation360RowProjector::HOURS_CANDIDATES, true)
                || in_array($colKey, Relation360RowProjector::DATE_CANDIDATES, true);
            $secondary[] = ['text' => $val, 'is_status' => $isStatus, 'is_numeric' => $isNum];
        }
        $item['secondary_cells'] = $secondary;

        return $item;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function projectDefaultSingleRowCells(array $item): array
    {
        $item['primary_text'] = (string) ($item['title'] ?? ('#' . ($item['id'] ?? 0)));
        $secondary = [];
        $status = trim((string) ($item['status'] ?? ''));
        $jobTitle = trim((string) ($item['job_title'] ?? ''));
        if ($status !== '') {
            $secondary[] = ['text' => $status, 'is_status' => true, 'is_numeric' => false];
        } elseif ($jobTitle !== '') {
            $secondary[] = ['text' => $jobTitle, 'is_status' => false, 'is_numeric' => false];
        }

        if ($item['amount'] !== null) {
            $cur = trim((string) ($item['currency'] ?? ''));
            $txt = number_format((float) $item['amount'], 2, '.', ' ') . ($cur !== '' ? (' ' . $cur) : '');
            $secondary[] = ['text' => $txt, 'is_status' => false, 'is_numeric' => true];
        } elseif ($item['hours'] !== null) {
            $secondary[] = [
                'text' => number_format((float) $item['hours'], 1, '.', '') . ' h',
                'is_status' => false, 'is_numeric' => true,
            ];
        } elseif (trim((string) ($item['date'] ?? '')) !== '') {
            $secondary[] = [
                'text' => substr(trim((string) $item['date']), 0, 10),
                'is_status' => false, 'is_numeric' => true,
            ];
        }
        $item['secondary_cells'] = array_slice($secondary, 0, 2);

        return $item;
    }

    /** @param array<string, mixed> $item */
    private function formatColumnDisplay(array $item, string $colKey): string
    {
        if (in_array($colKey, ['first_name', 'last_name'], true)) {
            $full = trim($this->readItemField($item, 'first_name') . ' ' . $this->readItemField($item, 'last_name'));
            if ($full !== '') {
                return $full;
            }
        }
        $raw = $this->readItemField($item, $colKey);
        $formatted = $raw;
        $isDateCol = in_array($colKey, Relation360RowProjector::DATE_CANDIDATES, true);
        if ($raw !== '' && in_array($colKey, Relation360RowProjector::AMOUNT_CANDIDATES, true) && is_numeric($raw)) {
            $cur = trim((string) ($item['currency'] ?? ''));
            $formatted = number_format((float) $raw, 2, '.', ' ') . ($cur !== '' ? (' ' . $cur) : '');
        } elseif ($raw !== '' && $isDateCol && strlen($raw) >= 10) {
            $formatted = substr($raw, 0, 10);
        }

        return $formatted;
    }

    /** @param array<string, mixed> $item */
    private function readItemField(array $item, string $key): string
    {
        $fields = is_array($item['fields'] ?? null) ? $item['fields'] : [];
        if (array_key_exists($key, $fields)) {
            return trim((string) $fields[$key]);
        }

        return isset($item[$key]) && is_scalar($item[$key]) ? trim((string) $item[$key]) : '';
    }
}
