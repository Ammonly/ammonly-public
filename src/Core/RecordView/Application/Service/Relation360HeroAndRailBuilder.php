<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Builds Zone 1 Hero Ribbon KPIs/Health and Zone 4 Right Rail (Upcoming Tasks & Stakeholders)
 * for the 360° Record Workspace.
 */
final readonly class Relation360HeroAndRailBuilder
{
    public const array STAKEHOLDER_MODULES = [
        'contacts',
        'companies',
        'partners',
    ];

    public const array TASK_RAIL_MODULES = [
        'calendar',
        'project_tasks',
    ];

    private const string ICON_ACTIVITY = 'bi bi-activity';

    private const array CLOSED_STATUSES = [
        'completed',
        'done',
        'closed',
        'cancelled',
        'resolved',
        'paid',
    ];

    /**
     * @param array<string, mixed>       $record
     * @param array<string, mixed>       $viewConfig
     * @param array<string, mixed>|null  $owner
     * @param list<array<string, mixed>> $parentLinks
     * @param array<string, string>      $health
     * @param list<array<string, mixed>> $kpis
     * @return array<string, mixed>
     */
    public function buildHeroSummary(
        array $record,
        array $viewConfig,
        ?array $owner,
        array $parentLinks,
        array $health,
        array $kpis,
    ): array {
        $statusField = is_string($viewConfig['status_field'] ?? null) ? $viewConfig['status_field'] : '';
        $statusVal = $statusField !== '' && isset($record[$statusField])
            ? trim((string) $record[$statusField])
            : '';
        if ($statusVal === '') {
            foreach (['status', 'stage', 'ticket_status', 'project_status'] as $fallback) {
                if (isset($record[$fallback]) && trim((string) $record[$fallback]) !== '') {
                    $statusVal = trim((string) $record[$fallback]);
                    break;
                }
            }
        }
        $progress = null;
        foreach (['progress', 'probability'] as $pCol) {
            if (isset($record[$pCol]) && is_numeric($record[$pCol])) {
                $progress = max(0, min(100, (int) $record[$pCol]));
                break;
            }
        }

        return [
            'status'       => $statusVal,
            'progress'     => $progress,
            'owner'        => $owner,
            'parent_links' => $parentLinks,
            'health'       => $health,
            'kpis'         => $kpis,
            'email'        => trim((string) ($record['email'] ?? '')),
            'phone'        => trim((string) ($record['phone'] ?? $record['mobile'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $viewConfig
     * @return list<array<string, string>>
     */
    public function buildHeroShellKpis(array $record, array $viewConfig): array
    {
        $kpis = [];
        $valueTile = $this->resolveValueKpiTile($record, $viewConfig, []);
        if ($valueTile !== null) {
            $kpis[] = $valueTile;
        }
        $kpis[] = [
            'slot'  => 'linked',
            'label' => 'Linked Records',
            'value' => '0',
            'icon'  => 'bi bi-diagram-3',
            'color' => 'info',
        ];
        $kpis[] = [
            'slot'  => 'actions',
            'label' => 'Open Actions',
            'value' => '0',
            'icon'  => 'bi bi-calendar2-check',
            'color' => 'success',
        ];
        $kpis[] = [
            'slot'  => 'activity',
            'label' => 'Activity Stream',
            'value' => '0',
            'icon'  => self::ICON_ACTIVITY,
            'color' => 'secondary',
        ];

        return array_slice($kpis, 0, 4);
    }

    /**
     * @param array<string, mixed>       $record
     * @param array<string, mixed>       $viewConfig
     * @param list<array<string, mixed>> $relations
     * @param list<array<string, mixed>> $tasks
     * @return list<array<string, string>>
     */
    public function buildHeroKpis(
        array $record,
        array $viewConfig,
        array $relations,
        array $tasks,
        int $timelineCount,
    ): array {
        $kpis = [];
        $valueTile = $this->resolveValueKpiTile($record, $viewConfig, $relations);
        if ($valueTile !== null) {
            $kpis[] = $valueTile;
        }

        $totalLinked = array_sum(array_map(static fn(array $r): int => (int) ($r['total_count'] ?? 0), $relations));
        $kpis[] = [
            'slot'  => 'linked',
            'label' => 'Linked Records',
            'value' => (string) $totalLinked,
            'icon'  => 'bi bi-diagram-3',
            'color' => 'info',
        ];

        $overdueCount = count(array_filter($tasks, static fn(array $t): bool => (bool) ($t['is_overdue'] ?? false)));
        $kpis[] = [
            'slot'  => 'actions',
            'label' => 'Open Actions',
            'value' => (string) count($tasks),
            'icon'  => 'bi bi-calendar2-check',
            'color' => $overdueCount > 0 ? 'danger' : 'success',
        ];
        $kpis[] = $this->resolveHoursOrActivityKpiTile($relations, $timelineCount);

        return array_slice($kpis, 0, 4);
    }

    /**
     * @param array<string, mixed>       $record
     * @param array<string, mixed>       $viewConfig
     * @param list<array<string, mixed>> $relations
     * @return array<string, string>|null
     */
    private function resolveValueKpiTile(array $record, array $viewConfig, array $relations): ?array
    {
        $currency = trim((string) ($record['currency'] ?? ''));
        $suffix = $currency !== '' ? (' ' . $currency) : '';
        $amtField = is_string($viewConfig['amount_field'] ?? null) ? $viewConfig['amount_field'] : '';
        if ($amtField !== '' && isset($record[$amtField]) && is_numeric($record[$amtField])) {
            return [
                'slot'  => 'value',
                'label' => 'Record Value',
                'value' => number_format((float) $record[$amtField], 2, '.', ' ') . $suffix,
                'icon'  => 'bi bi-cash-stack',
                'color' => 'primary',
            ];
        }

        $summedRev = 0.0;
        $hasRev = false;
        foreach ($relations as $rel) {
            if (
                in_array($rel['target_module'], ['opportunities', 'quotes', 'orders', 'invoices'], true)
                && $rel['total_amount'] !== null
            ) {
                $summedRev += (float) $rel['total_amount'];
                $hasRev = true;
            }
        }

        return $hasRev
            ? [
                'slot'  => 'value',
                'label' => 'Portfolio Value',
                'value' => number_format($summedRev, 2, '.', ' ') . $suffix,
                'icon'  => 'bi bi-graph-up-arrow',
                'color' => 'primary',
            ]
            : null;
    }

    /**
     * @param list<array<string, mixed>> $relations
     * @return array<string, string>
     */
    private function resolveHoursOrActivityKpiTile(array $relations, int $timelineCount): array
    {
        $hoursSum = 0.0;
        foreach ($relations as $rel) {
            if ($rel['target_module'] === 'work_time' && $rel['total_hours'] !== null) {
                $hoursSum += (float) $rel['total_hours'];
            }
        }

        return $hoursSum > 0
            ? [
                'slot'  => 'activity',
                'label' => 'Logged Time',
                'value' => number_format($hoursSum, 1, '.', '') . ' h',
                'icon'  => 'bi bi-stopwatch',
                'color' => 'purple',
            ]
            : [
                'slot'  => 'activity',
                'label' => 'Activity Stream',
                'value' => (string) $timelineCount,
                'icon'  => self::ICON_ACTIVITY,
                'color' => 'secondary',
            ];
    }

    /**
     * @param list<array<string, mixed>> $relations
     * @return list<array<string, mixed>>
     */
    public function extractUpcomingAndOverdueTasks(array $relations): array
    {
        $now = date('Y-m-d H:i:s');
        $tasks = [];
        foreach ($relations as $rel) {
            $tMod = (string) ($rel['target_module'] ?? '');
            if (!in_array($tMod, self::TASK_RAIL_MODULES, true)) {
                continue;
            }
            foreach (($rel['all_items'] ?? $rel['items'] ?? []) as $item) {
                $st = strtolower((string) ($item['status'] ?? ''));
                if (in_array($st, self::CLOSED_STATUSES, true)) {
                    continue;
                }
                $dateStr = (string) ($item['date'] ?? '');
                $item['is_overdue'] = $st === 'overdue' || ($dateStr !== '' && strcmp($dateStr, $now) < 0);
                $tasks[] = $item;
            }
        }
        usort($tasks, static function (array $a, array $b): int {
            $ov = ((int) ($b['is_overdue'] ?? false)) <=> ((int) ($a['is_overdue'] ?? false));

            return $ov !== 0 ? $ov : strcmp((string) ($a['date'] ?? '9999'), (string) ($b['date'] ?? '9999'));
        });

        return $tasks;
    }

    /**
     * @param list<array<string, mixed>> $parentLinks
     * @param list<array<string, mixed>> $relations
     * @return list<array<string, mixed>>
     */
    public function extractStakeholders(array $parentLinks, array $relations): array
    {
        $out = [];
        $seen = [];
        foreach ($parentLinks as $pl) {
            if (!in_array($pl['module'], self::STAKEHOLDER_MODULES, true)) {
                continue;
            }
            $k = $pl['module'] . ':' . $pl['id'];
            $seen[$k] = true;
            $out[] = [
                'module'        => $pl['module'],
                'target_module' => $pl['module'],
                'label'         => $pl['label'],
                'icon'          => $pl['icon'],
                'id'            => $pl['id'],
                'title'         => $pl['title'],
                'job_title'     => '',
                'email'         => $pl['email'],
                'phone'         => $pl['phone'],
                'url'           => $pl['url'],
                'can_edit'      => (bool) ($pl['can_edit'] ?? false),
                'edit_url'      => (string) ($pl['edit_url'] ?? ''),
            ];
        }
        foreach ($relations as $rel) {
            $tMod = (string) ($rel['target_module'] ?? '');
            if (!in_array($tMod, self::STAKEHOLDER_MODULES, true)) {
                continue;
            }
            foreach (($rel['all_items'] ?? $rel['items'] ?? []) as $item) {
                $k = $tMod . ':' . (int) ($item['id'] ?? 0);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $out[] = [
                    'module'        => $tMod,
                    'target_module' => $tMod,
                    'label'         => (string) ($rel['label'] ?? ucfirst($tMod)),
                    'icon'          => (string) ($rel['icon_class'] ?? 'bi bi-person'),
                    'id'            => (int) ($item['id'] ?? 0),
                    'title'         => (string) ($item['title'] ?? ''),
                    'job_title'     => (string) ($item['job_title'] ?? ''),
                    'email'         => (string) ($item['email'] ?? ''),
                    'phone'         => (string) ($item['phone'] ?? ''),
                    'url'           => (string) ($item['url'] ?? ''),
                    'can_edit'      => (bool) ($item['can_edit'] ?? false),
                    'edit_url'      => (string) ($item['edit_url'] ?? ''),
                ];
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $tasks
     * @param list<array<string, mixed>> $timelineEntries
     * @return array{state: string, label: string, color: string, icon: string}
     */
    public function computeActivityHealth(array $tasks, array $timelineEntries): array
    {
        $hasOverdue = array_any($tasks, static fn(array $t): bool => !empty($t['is_overdue']));
        if ($hasOverdue) {
            return [
                'state' => 'overdue',
                'label' => 'Overdue Action',
                'color' => 'danger',
                'icon'  => 'bi bi-exclamation-triangle-fill',
            ];
        }
        if ($tasks !== []) {
            return [
                'state' => 'healthy',
                'label' => 'Next Step Planned',
                'color' => 'success',
                'icon'  => 'bi bi-check-circle-fill',
            ];
        }

        return $timelineEntries === []
            ? [
                'state' => 'idle',
                'label' => 'No Next Step',
                'color' => 'warning',
                'icon'  => 'bi bi-clock-history',
            ]
            : [
                'state' => 'active',
                'label' => 'Active',
                'color' => 'info',
                'icon'  => self::ICON_ACTIVITY,
            ];
    }
}
