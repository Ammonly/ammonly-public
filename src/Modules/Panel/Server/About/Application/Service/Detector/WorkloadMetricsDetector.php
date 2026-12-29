<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service\Detector;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\About\Domain\Model\RequirementCheckResult;
use App\Modules\Panel\Server\About\Domain\Model\SystemRequirement;
use App\Modules\Panel\Server\About\Domain\Repository\WorkloadDatabaseMetricsRepositoryInterface;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlWorkloadDatabaseMetricsRepository;
use Exception;
use FilesystemIterator;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Storage and Database Workload Metrics Diagnostics Detector.
 *
 * @package App\Modules\Panel\Server\About\Application\Service\Detector
 */
final readonly class WorkloadMetricsDetector
{
    private const string STATUS_AVAILABLE = 'Available';

    private WorkloadDatabaseMetricsRepositoryInterface $metricsRepository;

    public function __construct(
        PDO|WorkloadDatabaseMetricsRepositoryInterface $pdo,
        private string $basePath,
    ) {
        $this->metricsRepository = $pdo instanceof WorkloadDatabaseMetricsRepositoryInterface
            ? $pdo
            : new SqlWorkloadDatabaseMetricsRepository($pdo);
    }

    /**
     * Detects workload metric based on requirement key.
     */
    public function detect(SystemRequirement $req): RequirementCheckResult
    {
        return match ($req->requirementKey) {
            'workload_db_size'         => $this->calculateDbSize($req),
            'workload_db_tables'       => $this->calculateDbTables($req),
            'workload_db_indexes'      => $this->calculateDbIndexes($req),
            'workload_app_size'        => $this->calculateDirSize($req, $this->basePath, 'Application directory'),
            'workload_vendor_size'     => $this->calculateDirSize(
                $req,
                $this->basePath . '/vendor',
                'Vendor library directory'
            ),
            'workload_storage_size'    => $this->calculateDirSize(
                $req,
                $this->basePath . '/storage',
                'Storage data directory'
            ),
            'workload_assets_size'     => $this->calculateDirSize(
                $req,
                $this->basePath . '/public/assets',
                'Static assets directory'
            ),
            'workload_sql_connections' => $this->checkSqlConnections($req),
            'workload_innodb_buffer'   => $this->checkInnodbBuffer($req),
            'workload_php_fpm'         => $this->detectPhpFpmProcesses($req),
            'workload_php_memory'      => $this->detectPhpPeakMemory($req),
            default                    => new RequirementCheckResult(
                $req,
                self::STATUS_AVAILABLE,
                'pass',
                'Workload metric verified.'
            ),
        };
    }

    public function calculateDbSize(SystemRequirement $req): RequirementCheckResult
    {
        try {
            $snapshot = $this->metricsRepository->probeStorageSnapshot();
            $val = sprintf('%.2f MB', $snapshot['total_mb']);

            return new RequirementCheckResult($req, $val, 'pass', 'Total database schema size.');
        } catch (Exception $e) {
            error_log('[WorkloadMetricsDetector] calculateDbSize error: ' . $e->getMessage());

            return new RequirementCheckResult($req, 'Unavailable', 'warning', 'Unable to query database size.');
        }
    }

    public function calculateDbTables(SystemRequirement $req): RequirementCheckResult
    {
        try {
            $snapshot = $this->metricsRepository->probeStorageSnapshot();
            $count = $snapshot['table_count'];
            $val = "{$count} tables";

            return new RequirementCheckResult($req, $val, $count >= 30 ? 'pass' : 'warning', 'Database table count.');
        } catch (Exception $e) {
            error_log('[WorkloadMetricsDetector] calculateDbTables error: ' . $e->getMessage());

            return new RequirementCheckResult($req, 'Unavailable', 'warning', 'Unable to query table count.');
        }
    }

    public function calculateDbIndexes(SystemRequirement $req): RequirementCheckResult
    {
        try {
            $snapshot = $this->metricsRepository->probeStorageSnapshot();
            $val = sprintf('%.2f MB', $snapshot['index_mb']);

            return new RequirementCheckResult($req, $val, 'pass', 'Table index structures.');
        } catch (Exception $e) {
            error_log('[WorkloadMetricsDetector] calculateDbIndexes error: ' . $e->getMessage());

            return new RequirementCheckResult($req, 'Unavailable', 'warning', 'Unable to query index size.');
        }
    }

    public function calculateDirSize(SystemRequirement $req, string $path, string $label): RequirementCheckResult
    {
        if (!file_exists($path)) {
            return new RequirementCheckResult($req, '0.0 MB', 'warning', "{$label} does not exist.");
        }
        $bytes = 0;
        try {
            if (is_file($path)) {
                $bytes = (int) filesize($path);
            } elseif (is_dir($path)) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iterator as $file) {
                    if ($file->isFile()) {
                        $bytes += $file->getSize();
                    }
                }
            }
        } catch (Exception $e) {
            error_log('[WorkloadMetricsDetector] calculateDirSize error: ' . $e->getMessage());

            return new RequirementCheckResult($req, 'Unavailable', 'warning', "Unable to inspect {$label}.");
        }

        $mb = round($bytes / 1048576, 1);

        return new RequirementCheckResult($req, "{$mb} MB", 'pass', "Size of {$label}.");
    }

    public function checkSqlConnections(SystemRequirement $req): RequirementCheckResult
    {
        try {
            $usage = $this->metricsRepository->probeConnectionUsage();
            $active = $usage['active'];
            $max = $usage['max'];
        } catch (Exception $e) {
            error_log('[WorkloadMetricsDetector] checkSqlConnections error: ' . $e->getMessage());

            return new RequirementCheckResult($req, 'Unavailable', 'warning', 'Unable to query SQL connections.');
        }
        $pct = $max > 0 ? round(($active / $max) * 100, 1) : 0.0;
        $val = "{$active} / {$max} ({$pct}%)";
        $status = 'fail';
        if ($pct < 80.0) {
            $status = 'pass';
        } elseif ($pct < 95.0) {
            $status = 'warning';
        }

        return new RequirementCheckResult($req, $val, $status, 'Active SQL connection threads.');
    }

    public function checkInnodbBuffer(SystemRequirement $req): RequirementCheckResult
    {
        try {
            $buffer = $this->metricsRepository->probeInnodbBufferUsage();
            $used = $buffer['used_bytes'];
            $total = $buffer['total_bytes'];
        } catch (Exception $e) {
            error_log('[WorkloadMetricsDetector] checkInnodbBuffer error: ' . $e->getMessage());

            return new RequirementCheckResult($req, 'Unavailable', 'warning', 'Unable to query InnoDB buffer pool.');
        }
        $usedMb = round($used / 1048576, 1);
        $totalMb = round($total / 1048576, 1);
        $pct = $total > 0 ? round(($used / $total) * 100, 1) : 0.0;
        $val = "{$usedMb} MB / {$totalMb} MB ({$pct}%)";

        return new RequirementCheckResult($req, $val, 'pass', 'InnoDB buffer pool utilization.');
    }

    public function detectPhpFpmProcesses(SystemRequirement $req): RequirementCheckResult
    {
        $opcacheMb = 0.0;
        if (function_exists('opcache_get_status')) {
            $status = opcache_get_status(false);
            if (is_array($status) && isset($status['memory_usage']['used_memory'])) {
                $opcacheMb = round(((int) $status['memory_usage']['used_memory']) / 1048576, 1);
            }
        }
        $peakMb = round(memory_get_peak_usage(true) / 1048576, 1);
        $val = "Memory: {$peakMb} MB (OPcache: {$opcacheMb} MB)";

        return new RequirementCheckResult($req, $val, 'pass', 'PHP runtime memory usage.');
    }

    public function detectPhpPeakMemory(SystemRequirement $req): RequirementCheckResult
    {
        $mb = round(memory_get_peak_usage(true) / 1048576, 1);

        return new RequirementCheckResult($req, "{$mb} MB", 'pass', 'Peak request memory usage.');
    }
}
