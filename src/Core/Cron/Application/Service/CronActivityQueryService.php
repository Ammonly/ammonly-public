<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Application\Contract\CronActivityQueryServiceInterface;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * Service querying CRON task execution activity, performance metrics, and time series charts.
 *
 * @package App\Core\Cron\Application\Service
 */
final readonly class CronActivityQueryService implements CronActivityQueryServiceInterface
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s';
    private const string COLOR_DURATION = '#206bc4';

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    /** {@inheritdoc} */
    public function getActivityPayload(int $jobId, string $range = '24h', string $chartType = 'bar'): array
    {
        $normalizedRange = in_array($range, ['1h', '6h', '12h', '24h', '7d', '30d', 'all'], true) ? $range : '24h';
        $cutoff = self::resolveCutoffDate($normalizedRange);
        $taskMeta = $this->fetchTaskMetadata($jobId);

        return [
            'job_id'      => $jobId,
            'job_name'    => (string) ($taskMeta['name'] ?? ''),
            'job_label'   => (string) ($taskMeta['label'] ?? "Task #{$jobId}"),
            'range'       => $normalizedRange,
            'range_label' => self::resolveRangeLabel($normalizedRange),
            'chart_type'  => $chartType,
            'summary'     => $this->fetchSummary($jobId, $cutoff),
            'chart_data'  => $this->fetchTimeSeries($jobId, $normalizedRange, $cutoff, $chartType),
            'recent_logs' => $this->fetchRecentLogs($jobId, 10),
        ];
    }

    /** Resolves human-readable English label for a range token. */
    public static function resolveRangeLabel(string $range): string
    {
        return match ($range) {
            '1h'    => 'Last 1h',
            '6h'    => 'Last 6h',
            '12h'   => 'Last 12h',
            '7d'    => 'Last 7 days',
            '30d'   => 'Last 30 days',
            'all'   => 'All time',
            default => 'Last 24h',
        };
    }

    /** Resolves boundary cutoff datetime for a range token. */
    public static function resolveCutoffDate(string $range): ?string
    {
        return match ($range) {
            '1h'    => date(self::DATE_FORMAT, (int) strtotime('-1 hour')),
            '6h'    => date(self::DATE_FORMAT, (int) strtotime('-6 hours')),
            '12h'   => date(self::DATE_FORMAT, (int) strtotime('-12 hours')),
            '7d'    => date(self::DATE_FORMAT, (int) strtotime('-7 days')),
            '30d'   => date(self::DATE_FORMAT, (int) strtotime('-30 days')),
            'all'   => null,
            default => date(self::DATE_FORMAT, (int) strtotime('-24 hours')),
        };
    }

    /** @return array<string, mixed> */
    private function fetchTaskMetadata(int $jobId): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_cron_records');
        $sql = "SELECT `id`, `name`, `label`, `expression`, `is_active`, `last_run_at`, `next_run_at` "
            . "FROM {$table} WHERE `id` = :id LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $jobId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : [];
        } catch (Exception $e) {
            error_log('[CronActivityQueryService] fetchTaskMetadata failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @return array{
     *     total_runs: int,
     *     success_runs: int,
     *     fail_runs: int,
     *     success_rate_percent: float,
     *     avg_duration_ms: float,
     *     min_duration_ms: int,
     *     max_duration_ms: int
     * }
     */
    private function fetchSummary(int $jobId, ?string $cutoff): array
    {
        if ($this->pdo === null) {
            return [
                'total_runs'           => 0,
                'success_runs'         => 0,
                'fail_runs'            => 0,
                'success_rate_percent' => 100.0,
                'avg_duration_ms'      => 0.0,
                'min_duration_ms'      => 0,
                'max_duration_ms'      => 0,
            ];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_cron_records');
        $sql = 'SELECT COUNT(*) AS total_runs, '
            . 'SUM(CASE WHEN `status` = 1 THEN 1 ELSE 0 END) AS success_runs, '
            . 'SUM(CASE WHEN `status` = 0 THEN 1 ELSE 0 END) AS fail_runs, '
            . 'COALESCE(AVG(`duration_ms`), 0) AS avg_duration_ms, '
            . 'COALESCE(MIN(`duration_ms`), 0) AS min_duration_ms, '
            . 'COALESCE(MAX(`duration_ms`), 0) AS max_duration_ms '
            . "FROM {$table} WHERE `job_id` = :job_id";
        $bindings = [':job_id' => $jobId];
        if ($cutoff !== null) {
            $sql .= ' AND `created_at` >= :cutoff';
            $bindings[':cutoff'] = $cutoff;
        }

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[CronActivityQueryService] fetchSummary failed: ' . $e->getMessage());
            $row = [];
        }

        $total = (int) ($row['total_runs'] ?? 0);
        $success = (int) ($row['success_runs'] ?? 0);

        return [
            'total_runs'           => $total,
            'success_runs'         => $success,
            'fail_runs'            => (int) ($row['fail_runs'] ?? 0),
            'success_rate_percent' => $total > 0 ? round(($success / $total) * 100, 1) : 100.0,
            'avg_duration_ms'      => round((float) ($row['avg_duration_ms'] ?? 0), 1),
            'min_duration_ms'      => (int) ($row['min_duration_ms'] ?? 0),
            'max_duration_ms'      => (int) ($row['max_duration_ms'] ?? 0),
        ];
    }

    /**
     * @return array{labels: list<string>, full_labels: list<string>, datasets: list<array<string, mixed>>}
     */
    private function fetchTimeSeries(int $jobId, string $range, ?string $cutoff, string $chartType): array
    {
        $slots = $this->generateSlots($range);
        $aggregated = $this->querySlotAggregations($jobId, $cutoff, $range);
        $labels = [];
        $fullLabels = [];
        $successData = [];
        $failData = [];
        $durationData = [];

        foreach ($slots as $slotKey => $slotMeta) {
            $labels[] = $slotMeta['label'];
            $fullLabels[] = $slotMeta['full_label'];
            $agg = $aggregated[$slotKey] ?? null;
            $successData[] = (int) ($agg['success_count'] ?? 0);
            $failData[] = (int) ($agg['fail_count'] ?? 0);
            $durationData[] = round((float) ($agg['avg_duration'] ?? 0), 1);
        }

        $seriesType = in_array($chartType, ['line', 'area'], true) ? 'line' : 'bar';
        $areaStyle = $chartType === 'area' ? ['opacity' => 0.25] : null;

        return [
            'labels'      => $labels,
            'full_labels' => $fullLabels,
            'datasets'    => [
                [
                    'name'            => 'Success',
                    'label'           => 'Success',
                    'type'            => $seriesType,
                    'stack'           => 'runs',
                    'data'            => $successData,
                    'backgroundColor' => '#2fb344',
                    'itemStyle'       => ['color' => '#2fb344'],
                    'areaStyle'       => $areaStyle,
                ],
                [
                    'name'            => 'Errors',
                    'label'           => 'Errors',
                    'type'            => $seriesType,
                    'stack'           => 'runs',
                    'data'            => $failData,
                    'backgroundColor' => '#d63939',
                    'itemStyle'       => ['color' => '#d63939'],
                    'areaStyle'       => $areaStyle,
                ],
                [
                    'name'            => 'Duration (ms)',
                    'label'           => 'Duration (ms)',
                    'type'            => 'line',
                    'yAxisIndex'      => 1,
                    'data'            => $durationData,
                    'backgroundColor' => self::COLOR_DURATION,
                    'borderColor'     => self::COLOR_DURATION,
                    'itemStyle'       => ['color' => self::COLOR_DURATION],
                    'smooth'          => true,
                ],
            ],
        ];
    }

    /** @return array<string, array{label: string, full_label: string}> */
    private function generateSlots(string $range): array
    {
        $now = time();
        if (in_array($range, ['7d', '30d', 'all'], true)) {
            $days = match ($range) {
                '30d'   => 30,
                'all'   => 60,
                default => 7,
            };

            return $this->buildDaySlots($now, $days);
        }

        $hours = match ($range) {
            '1h'    => 1,
            '6h'    => 6,
            '12h'   => 12,
            default => 24,
        };

        return $hours === 1 ? $this->buildMinuteSlots($now) : $this->buildHourSlots($now, $hours);
    }

    /** @return array<string, array{label: string, full_label: string}> */
    private function buildDaySlots(int $now, int $days): array
    {
        $slots = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $ts = (int) strtotime("-{$i} days", $now);
            $slots[date('Y-m-d', $ts)] = ['label' => date('d.m', $ts), 'full_label' => date('Y-m-d', $ts)];
        }

        return $slots;
    }

    /** @return array<string, array{label: string, full_label: string}> */
    private function buildMinuteSlots(int $now): array
    {
        $slots = [];
        for ($i = 59; $i >= 0; $i--) {
            $ts = $now - ($i * 60);
            $slots[date('Y-m-d H:i', $ts)] = ['label' => date('H:i', $ts), 'full_label' => date('Y-m-d H:i', $ts)];
        }

        return $slots;
    }

    /** @return array<string, array{label: string, full_label: string}> */
    private function buildHourSlots(int $now, int $hours): array
    {
        $slots = [];
        for ($i = $hours - 1; $i >= 0; $i--) {
            $ts = (int) strtotime("-{$i} hours", $now);
            $slots[date('Y-m-d H:00', $ts)] = [
                'label'      => date('H:00', $ts),
                'full_label' => date('Y-m-d H:00 - H:59', $ts),
            ];
        }

        return $slots;
    }

    /** @return array<string, array{success_count: int, fail_count: int, avg_duration: float}> */
    private function querySlotAggregations(int $jobId, ?string $cutoff, string $range): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_cron_records');
        $format = match (true) {
            in_array($range, ['7d', '30d', 'all'], true) => '%Y-%m-%d',
            $range === '1h'                              => '%Y-%m-%d %H:%i',
            default                                      => '%Y-%m-%d %H:00',
        };
        $sql = "SELECT DATE_FORMAT(`created_at`, '{$format}') AS slot_key, "
            . 'SUM(CASE WHEN `status` = 1 THEN 1 ELSE 0 END) AS success_count, '
            . 'SUM(CASE WHEN `status` = 0 THEN 1 ELSE 0 END) AS fail_count, '
            . 'COALESCE(AVG(`duration_ms`), 0) AS avg_duration '
            . "FROM {$table} WHERE `job_id` = :job_id";
        $bindings = [':job_id' => $jobId];
        if ($cutoff !== null) {
            $sql .= ' AND `created_at` >= :cutoff';
            $bindings[':cutoff'] = $cutoff;
        }
        $sql .= ' GROUP BY slot_key ORDER BY slot_key ASC';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($bindings);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[CronActivityQueryService] querySlotAggregations failed: ' . $e->getMessage());

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $key = (string) ($row['slot_key'] ?? '');
            $result[$key] = [
                'success_count' => (int) ($row['success_count'] ?? 0),
                'fail_count'    => (int) ($row['fail_count'] ?? 0),
                'avg_duration'  => (float) ($row['avg_duration'] ?? 0),
            ];
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function fetchRecentLogs(int $jobId, int $limit = 10): array
    {
        if ($this->pdo === null) {
            return [];
        }

        $table = SqlIdentifierValidator::quote($this->tablePrefix . 'logs_cron_records');
        $sql = 'SELECT `id`, `status`, `duration_ms`, `memory_peak_bytes`, `created_at`, `error_message` '
            . "FROM {$table} WHERE `job_id` = :job_id ORDER BY `id` DESC LIMIT :limit";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':job_id', $jobId, PDO::PARAM_INT);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            error_log('[CronActivityQueryService] fetchRecentLogs failed: ' . $e->getMessage());

            return [];
        }
    }
}
