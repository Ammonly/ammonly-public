<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Process\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Process\Domain\Model\ModuleProcessConfig;
use App\Core\Process\Domain\Model\StageOptionMetadata;
use App\Core\Process\Infrastructure\Repository\SqlProcessMetadataRepository;

/**
 * Pure domain calculation engine for Process Analytics snapshots:
 *  - Quota target attainment actual accumulation
 *  - Nominal vs weighted monthly forecast bucketing
 *  - Stage conversion funnel & average stage velocity (hours)
 *  - Transition / loss reasons breakdown
 *
 * @package App\Core\Process\Application\Service
 */
final readonly class ProcessAnalyticsAggregator
{
    /**
     * @param array<string, mixed>               $target
     * @param list<array<string, mixed>>         $rows
     * @param array<string, StageOptionMetadata> $stageMap
     */
    public function accumulateTargetActual(
        array $target,
        array $rows,
        ModuleProcessConfig $cfg,
        array $stageMap,
    ): float {
        $wantCat = strtolower((string) ($target['qualification_stage_category'] ?? 'won'));
        $pStart = (string) ($target['period_start'] ?? '');
        $pEnd = (string) ($target['period_end'] ?? '');
        $assignee = !empty($target['assignee_user_id']) ? (int) $target['assignee_user_id'] : null;
        $isCount = ((string) ($target['metric_type'] ?? 'sum_field')) === 'count_records';
        $mField = (string) ($target['metric_field'] ?? $cfg->amountField ?? '');
        $dateCol = $cfg->closeDateField ?? 'created_at';
        $sum = 0.0;

        foreach ($rows as $r) {
            $stageVal = (string) ($r[$cfg->stageField] ?? '');
            $cat = $stageMap[$stageVal]->stageCategory ?? StageOptionMetadata::CATEGORY_OPEN;
            $dt = substr((string) ($r[$dateCol] ?? $r['created_at'] ?? ''), 0, 10);
            $inPeriod = ($pStart === '' || $dt >= $pStart) && ($pEnd === '' || $dt <= $pEnd);
            $ownerOk = $assignee === null || (int) ($r['owner'] ?? 0) === $assignee;
            if ($cat === $wantCat && $inPeriod && $ownerOk) {
                $sum += $isCount ? 1.0 : (float) ($r[$mField] ?? 0.0);
            }
        }

        return $sum;
    }

    /**
     * @param list<array<string, mixed>>         $rows
     * @param array<string, StageOptionMetadata> $stageMap
     * @return list<array<string, mixed>>
     */
    public function computeMonthlyForecast(
        array $rows,
        ModuleProcessConfig $cfg,
        array $stageMap,
        bool $canReadAmount,
        bool $canReadWeighted,
    ): array {
        $buckets = [];
        $dateCol = $cfg->closeDateField ?? 'created_at';
        $amtCol = $canReadAmount ? $cfg->amountField : null;
        $wCol = ($canReadAmount && $canReadWeighted) ? $cfg->weightedAmountField : null;

        foreach ($rows as $r) {
            $stageVal = (string) ($r[$cfg->stageField] ?? '');
            $cat = $stageMap[$stageVal]->stageCategory ?? StageOptionMetadata::CATEGORY_OPEN;
            if (in_array($cat, ['lost', 'cancelled'], true)) {
                continue;
            }
            $month = substr((string) ($r[$dateCol] ?? $r['created_at'] ?? ''), 0, 7) ?: 'Unscheduled';
            $buckets[$month] ??= ['month' => $month, 'nominal' => 0.0, 'weighted' => 0.0, 'count' => 0];
            $nominal = $amtCol !== null ? (float) ($r[$amtCol] ?? 0.0) : 0.0;
            $weighted = $this->resolveForecastWeightedValue($r, $wCol, $nominal, $canReadWeighted);
            $buckets[$month]['nominal'] = round($buckets[$month]['nominal'] + $nominal, 2);
            $buckets[$month]['weighted'] = round($buckets[$month]['weighted'] + $weighted, 2);
            $buckets[$month]['count']++;
        }
        ksort($buckets);

        return array_values($buckets);
    }

    /**
     * @param list<array<string, mixed>>                          $rows
     * @param array<string, StageOptionMetadata>                  $stageMap
     * @param array<string, array{count: int, sum_amount: float}> $sqlTotals
     * @return list<array<string, mixed>>
     */
    public function computeFunnelAndVelocity(
        array $rows,
        ModuleProcessConfig $cfg,
        array $stageMap,
        bool $canReadAmount,
        array $sqlTotals = [],
    ): array {
        $stats = $this->seedFunnelBuckets($stageMap);
        $tsCol = $cfg->stageEnteredAtField ?? 'updated_at';
        $amtCol = $canReadAmount ? $cfg->amountField : null;
        foreach ($rows as $r) {
            $sKey = (string) ($r[$cfg->stageField] ?? '');
            $stats[$sKey] ??= [
                'stage' => $sKey, 'label' => $sKey, 'category' => 'open',
                'count' => 0, 'sum_amount' => 0.0, 'hours_samples' => [],
            ];
            $stats[$sKey]['count']++;
            $stats[$sKey]['sum_amount'] += $amtCol !== null ? (float) ($r[$amtCol] ?? 0.0) : 0.0;
            $this->appendStageDwellSample($stats[$sKey]['hours_samples'], $r[$tsCol] ?? null);
        }

        $funnel = [];
        foreach ($stats as $sKey => $entry) {
            $funnel[] = $this->formatFunnelEntry($entry, $sqlTotals[$sKey] ?? null, $canReadAmount);
        }

        return $funnel;
    }

    /**
     * @param list<array<string, mixed>>         $rows
     * @param array<string, StageOptionMetadata> $stageMap
     * @return list<array<string, mixed>>
     */
    public function computeReasonsBreakdown(
        array $rows,
        ModuleProcessConfig $cfg,
        array $stageMap,
        SqlProcessMetadataRepository $procRepo,
        string $prefix,
    ): array {
        $rField = $cfg->transitionReasonField;
        if ($rField === null) {
            return [];
        }
        $labelMap = [];
        foreach ($stageMap as $meta) {
            if ($meta->requiresReasonPicklistId !== null) {
                foreach ($procRepo->findPicklistOptionsById($meta->requiresReasonPicklistId, $prefix) as $opt) {
                    $labelMap[$opt['value']] = $opt['label'];
                }
            }
        }

        $counts = [];
        foreach ($rows as $r) {
            $reason = trim((string) ($r[$rField] ?? ''));
            if ($reason !== '') {
                $counts[$reason] ??= ['reason' => $reason, 'label' => $labelMap[$reason] ?? $reason, 'count' => 0];
                $counts[$reason]['count']++;
            }
        }

        return array_values($counts);
    }

    /** @param array<string, mixed> $row */
    private function resolveForecastWeightedValue(
        array $row,
        ?string $wCol,
        float $nominal,
        bool $canReadWeighted,
    ): float {
        if ($wCol !== null) {
            return (float) ($row[$wCol] ?? $nominal);
        }

        return $canReadWeighted ? $nominal : 0.0;
    }

    /**
     * @param array<string, StageOptionMetadata> $stageMap
     * @return array<string, array<string, mixed>>
     */
    private function seedFunnelBuckets(array $stageMap): array
    {
        $stats = [];
        foreach ($stageMap as $key => $meta) {
            $stats[$key] = [
                'stage' => $key, 'label' => $meta->label, 'category' => $meta->stageCategory,
                'count' => 0, 'sum_amount' => 0.0, 'hours_samples' => [],
            ];
        }

        return $stats;
    }

    /** @param list<float> $samples */
    private function appendStageDwellSample(array &$samples, mixed $rawTimestamp): void
    {
        $ts = is_string($rawTimestamp) && $rawTimestamp !== '' ? strtotime($rawTimestamp) : false;
        if ($ts !== false) {
            $samples[] = max(0.0, (time() - $ts) / 3600.0);
        }
    }

    /**
     * @param array<string, mixed>                      $entry
     * @param array{count: int, sum_amount: float}|null $sqlStage
     * @return array<string, mixed>
     */
    private function formatFunnelEntry(array $entry, ?array $sqlStage, bool $canReadAmount): array
    {
        /** @var list<float> $samples */
        $samples = $entry['hours_samples'];
        $entryCount = (int) $entry['count'];
        $count = $sqlStage !== null ? max($entryCount, $sqlStage['count']) : $entryCount;
        $sumAmount = 0.0;
        if ($canReadAmount) {
            $useSql = $sqlStage !== null && $sqlStage['count'] >= $entryCount;
            $sumAmount = $useSql ? $sqlStage['sum_amount'] : round((float) $entry['sum_amount'], 2);
        }

        return [
            'stage'            => $entry['stage'],
            'label'            => $entry['label'],
            'category'         => $entry['category'],
            'count'            => $count,
            'sum_amount'       => $sumAmount,
            'avg_velocity_hrs' => $samples !== [] ? round(array_sum($samples) / count($samples), 1) : 0.0,
        ];
    }
}
