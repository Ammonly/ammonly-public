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

/** Applies saved filters, status filters, limits, and deduplicated column projections to 360° relation blocks. */
final readonly class Relation360BlockConfigApplier
{
    private const array PERSON_TITLE_KEYS = ['first_name', 'last_name', 'formatted_name', 'full_name'];
    private const array PICKLIST_UITYPES = [6001, 6002, 6010];

    private SqlRelation360BlockMetadataRepository $metaRepo;

    public function __construct(?SqlRelation360BlockMetadataRepository $metaRepo = null)
    {
        $this->metaRepo = $metaRepo ?? new SqlRelation360BlockMetadataRepository();
    }

    /** @param list<array<string, mixed>> $blocks @param array<string, mixed> $viewConfig */
    public function apply(
        PDO $pdo, string $prefix, array $blocks, array $viewConfig, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $expanded = is_array($viewConfig['expanded_blocks'] ?? null) ? $viewConfig['expanded_blocks'] : [];
        $overflow = is_array($viewConfig['overflow_relations'] ?? null) ? $viewConfig['overflow_relations'] : [];
        $blockCfgs = is_array($viewConfig['relation_block_configs'] ?? null)
            ? $viewConfig['relation_block_configs'] : [];
        $defLim = max(3, min(25, RuntimeSettingResolver::getInt(
            'record_360_relation_default_limit', $pdo, $prefix, 25
        )));
        $rawAllowed = RuntimeSettingResolver::getIntList('record_360_relation_allowed_limits', $pdo, $prefix);
        $ctx = [
            'expanded' => $expanded, 'overflow' => $overflow,
            'default_limit' => $defLim, 'base_limits' => $rawAllowed !== [] ? $rawAllowed : [3, 5, 10, 15, 25],
        ];
        $enriched = [];
        foreach ($blocks as $rel) {
            $tMod = strtolower(trim((string) ($rel['target_module'] ?? '')));
            if ($tMod !== '') {
                $meta = $this->metaRepo->loadForTargetModule($pdo, $prefix, $tMod, $context, $guard);
                $rawCfg = is_array($blockCfgs[$tMod] ?? null) ? $blockCfgs[$tMod] : [];
                $enriched[] = $this->enrichSingleBlock($rel, $tMod, $meta, $rawCfg, $ctx);
            }
        }

        return $enriched;
    }

    /**
     * @param array<string, mixed> $rel @param array<string, mixed> $meta @param array<string, mixed> $rawCfg
     * @param array{expanded: list<string>, overflow: list<string>, default_limit: int, base_limits: list<int>} $ctx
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
        $colMetaMap = [];
        foreach ($availCols as $c) {
            $colMetaMap[(string) $c['key']] = [
                'label' => (string) $c['label'], 'uitype_id' => (int) ($c['uitype_id'] ?? 1001),
            ];
        }

        $reqFilterId = max(0, (int) ($rawCfg['filter_id'] ?? 0));
        $activeFilter = array_find($filters, static fn(array $f): bool => (int) ($f['id'] ?? 0) === $reqFilterId);
        $filterId = $activeFilter !== null ? $reqFilterId : 0;
        $statusFilter = trim((string) ($rawCfg['status'] ?? ''));
        $limit = isset($rawCfg['limit']) ? max(1, min(25, (int) $rawCfg['limit'])) : $defLim;
        $allowedLimits = array_values(array_unique([...$ctx['base_limits'], $defLim, $limit]));
        sort($allowedLimits);

        $explicitCols = $this->stripPersonDuplicateCols(
            $this->intersectReadableColumns($rawCfg['columns'] ?? [], $colMetaMap, $pool, 3), $pool
        );
        $filterCols = $activeFilter !== null ? $this->stripPersonDuplicateCols(
            $this->intersectReadableColumns($activeFilter['visible_fields'] ?? [], $colMetaMap, $pool, 4), $pool
        ) : [];
        $effectiveCols = $explicitCols !== [] ? $explicitCols : $filterCols;
        $matched = $this->filterAndSortPool($pool, $activeFilter, $statusField, $statusFilter);
        $isFiltered = $activeFilter !== null || $statusFilter !== '';
        $rel['unfiltered_count'] = (int) ($rel['total_count'] ?? count($pool));
        if ($isFiltered) {
            $rel['total_count'] = count($matched);
        }

        $projectedAll = array_map(
            fn(array $it): array => $this->projectSingleRowCells(
                $it, $effectiveCols, $statusField, $colMetaMap, $explicitCols !== []
            ),
            array_slice($matched, 0, 100)
        );
        $activeCfg = [
            'filter_id' => $filterId, 'status' => $statusFilter, 'limit' => $limit, 'columns' => $explicitCols,
        ];
        $fltOut = array_map(static fn(array $f): array => [
            'id' => (int) $f['id'], 'label' => (string) $f['label'], 'is_default' => !empty($f['is_default']),
            'visible_fields' => array_slice($f['visible_fields'] ?? [], 0, 3),
        ], $filters);

        return array_merge($rel, [
            'items' => array_slice($projectedAll, 0, $limit), 'paged_items' => $projectedAll,
            'page_limit' => $limit, 'default_limit' => $defLim, 'allowed_limits' => $allowedLimits,
            'is_expanded' => in_array('relation:' . $tMod, $ctx['expanded'], true),
            'is_overflow' => in_array($tMod, $ctx['overflow'], true),
            'has_custom_config' => $isFiltered || $limit !== $defLim || $explicitCols !== [],
            'active_config' => $activeCfg,
            'settings_payload' => [
                'target_module' => $tMod, 'label' => (string) ($rel['label'] ?? $tMod), 'status_field' => $statusField,
                'statuses' => $statuses, 'filters' => $fltOut, 'available_columns' => array_slice($availCols, 0, 50),
                'active_config' => $activeCfg,
            ],
        ]);
    }

    /** @param list<string> $cols @param list<array<string, mixed>> $pool @return list<string> */
    private function stripPersonDuplicateCols(array $cols, array $pool): array
    {
        $sample = is_array($pool[0]['fields'] ?? null) ? $pool[0]['fields'] : [];
        if (!array_key_exists('first_name', $sample) || !array_key_exists('last_name', $sample)) {
            return $cols;
        }

        return array_values(array_filter(
            $cols, static fn(string $c): bool => !in_array($c, self::PERSON_TITLE_KEYS, true)
        ));
    }

    /**
     * @param array<string, mixed> $meta @param list<array<string, mixed>> $pool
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
    private function filterAndSortPool(array $pool, ?array $flt, string $stField, string $stFilter): array
    {
        $conds = is_array($flt['conditions'] ?? null) ? $flt['conditions'] : [];
        $filtered = array_values(array_filter(
            $pool, fn(array $it): bool => $this->itemMatchesFilterAndStatus($it, $conds, $stField, $stFilter)
        ));
        if ($flt !== null) {
            $sortKey = (string) ($flt['default_sort'] ?? 'id');
            $asc = strtoupper((string) ($flt['default_order'] ?? 'DESC')) === 'ASC';
            usort($filtered, fn(array $a, array $b): int => $this->comparePoolItems($a, $b, $sortKey, $asc));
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
        $rowSt = $this->readItemField($item, $stField !== '' ? $stField : 'status');

        return mb_strtolower($rowSt !== '' ? $rowSt : (string) ($item['status'] ?? '')) === mb_strtolower($stFilter);
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    private function comparePoolItems(array $a, array $b, string $sortKey, bool $asc): int
    {
        $va = $this->readItemField($a, $sortKey);
        $vb = $this->readItemField($b, $sortKey);
        $cmp = (is_numeric($va) && is_numeric($vb)) ? ((float) $va <=> (float) $vb) : strnatcasecmp($va, $vb);

        return $asc ? $cmp : -$cmp;
    }

    /** @param array<string, mixed> $item @param list<array<string, mixed>> $conditions */
    private function matchesAllConditions(array $item, array $conditions): bool
    {
        foreach ($conditions as $rule) {
            $field = strtolower(trim((string) ($rule['field'] ?? '')));
            $op = strtolower(trim((string) ($rule['operator'] ?? 'eq')));
            $actual = $field !== '' ? $this->readItemField($item, $field) : '';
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

    /**
     * @param array<string, mixed> $item @param list<string> $cols
     * @param array<string, array{label: string, uitype_id: int}> $colMetaMap @return array<string, mixed>
     */
    private function projectSingleRowCells(
        array $item, array $cols, string $statusField, array $colMetaMap, bool $alignAllSlots,
    ): array {
        if ($cols === []) {
            return $this->projectDefaultSingleRowCells($item);
        }
        $primaryText = trim((string) ($item['title'] ?? '')) ?: ('#' . (int) ($item['id'] ?? 0));
        $item['primary_text'] = $primaryText;
        $secondary = [];
        foreach ($cols as $colKey) {
            if ($this->columnDuplicatesPrimaryLink($item, $colKey, $primaryText)) {
                continue;
            }
            $val = $this->formatColumnDisplay($item, $colKey);
            if ($val !== '' || $alignAllSlots) {
                $secondary[] = $this->buildSecondaryCellDescriptor($colKey, $val, $statusField, $colMetaMap);
                if (count($secondary) === 3) {
                    break;
                }
            }
        }
        $item['secondary_cells'] = $secondary;

        return $item;
    }

    /** @param array<string, mixed> $item */
    private function columnDuplicatesPrimaryLink(array $item, string $colKey, string $primaryText): bool
    {
        $hasPerson = $this->readItemField($item, 'first_name') !== ''
            || $this->readItemField($item, 'last_name') !== '';
        if ($hasPerson && in_array($colKey, self::PERSON_TITLE_KEYS, true)) {
            return true;
        }
        if (!in_array($colKey, Relation360RowProjector::TITLE_CANDIDATES, true)) {
            return false;
        }
        $val = $this->formatColumnDisplay($item, $colKey);

        return $val !== '' && mb_strtolower($val) === mb_strtolower($primaryText);
    }

    /** @param array<string, array{label: string, uitype_id: int}> $colMetaMap @return array<string, mixed> */
    private function buildSecondaryCellDescriptor(
        string $colKey, string $val, string $statusField, array $colMetaMap,
    ): array {
        $uiId = (int) ($colMetaMap[$colKey]['uitype_id'] ?? 1001);
        $isStatus = $colKey === $statusField || in_array($colKey, Relation360RowProjector::STATUS_CANDIDATES, true);
        $isNum = in_array($colKey, Relation360RowProjector::AMOUNT_CANDIDATES, true)
            || in_array($colKey, Relation360RowProjector::HOURS_CANDIDATES, true)
            || in_array($colKey, Relation360RowProjector::DATE_CANDIDATES, true)
            || in_array($uiId, [1006, 2001, 2002, 3001, 3003], true);

        return [
            'key' => $colKey, 'label' => (string) ($colMetaMap[$colKey]['label'] ?? $colKey),
            'text' => $val !== '' ? $val : '—', 'is_empty' => $val === '',
            'is_status' => $isStatus, 'is_picklist' => in_array($uiId, self::PICKLIST_UITYPES, true),
            'is_numeric' => $isNum,
        ];
    }

    /** @param array<string, mixed> $item @return array<string, mixed> */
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
        $metricTxt = $this->resolveDefaultMetricText($item);
        if ($metricTxt !== '') {
            $secondary[] = ['text' => $metricTxt, 'is_status' => false, 'is_numeric' => true];
        }
        $item['secondary_cells'] = array_slice($secondary, 0, 2);

        return $item;
    }

    /** @param array<string, mixed> $item */
    private function resolveDefaultMetricText(array $item): string
    {
        if ($item['amount'] !== null) {
            $cur = trim((string) ($item['currency'] ?? ''));

            return number_format((float) $item['amount'], 2, '.', ' ') . ($cur !== '' ? (' ' . $cur) : '');
        }
        if ($item['hours'] !== null) {
            return number_format((float) $item['hours'], 1, '.', '') . ' h';
        }
        $phone = trim((string) ($item['phone'] ?? ''));

        return $phone !== '' ? $phone : substr(trim((string) ($item['date'] ?? '')), 0, 10);
    }

    /** @param array<string, mixed> $item */
    private function formatColumnDisplay(array $item, string $colKey): string
    {
        $raw = $this->readItemField($item, $colKey);
        if ($raw !== '' && in_array($colKey, Relation360RowProjector::AMOUNT_CANDIDATES, true) && is_numeric($raw)) {
            $cur = trim((string) ($item['currency'] ?? ''));
            return number_format((float) $raw, 2, '.', ' ') . ($cur !== '' ? (' ' . $cur) : '');
        }
        return ($raw !== '' && in_array($colKey, Relation360RowProjector::DATE_CANDIDATES, true) && strlen($raw) >= 10)
            ? substr($raw, 0, 10) : $raw;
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
