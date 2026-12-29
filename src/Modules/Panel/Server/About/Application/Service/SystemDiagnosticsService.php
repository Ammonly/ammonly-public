<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Panel\Server\About\Application\Service\Detector\CacheMetricsDetector;
use App\Modules\Panel\Server\About\Application\Service\Detector\PhpAndSqlMetricsDetector;
use App\Modules\Panel\Server\About\Application\Service\Detector\ServerMetricsDetector;
use App\Modules\Panel\Server\About\Application\Service\Detector\WebEnvironmentMetricsDetector;
use App\Modules\Panel\Server\About\Application\Service\Detector\WorkloadMetricsDetector;
use App\Modules\Panel\Server\About\Domain\Model\RequirementCheckResult;
use App\Modules\Panel\Server\About\Domain\Model\SystemRequirement;
use App\Modules\Panel\Server\About\Domain\Repository\SystemRequirementsRepositoryInterface;
use App\Modules\Panel\Server\About\Infrastructure\Repository\SqlServerMetricsProbeRepository;
use PDO;

/**
 * System Diagnostics and Environment Inspector Service.
 *
 * Performs live runtime inspection of the server hardware, web server, PHP engine,
 * database configuration, opcode / user cache, file permissions, and security headers.
 *
 * @package App\Modules\Panel\Server\About\Application\Service
 */
final readonly class SystemDiagnosticsService implements SystemDiagnosticsServiceInterface
{
    private const array CATEGORY_META = [
        'server'     => ['label' => 'Server & Hardware',     'icon' => 'bi bi-server'],
        'browser'    => ['label' => 'Browser & Environment',      'icon' => 'bi bi-display'],
        'www'        => ['label' => 'Web Server & Network',  'icon' => 'bi bi-globe2'],
        'php'        => ['label' => 'PHP & Extensions',      'icon' => 'bi bi-filetype-php'],
        'sql'        => ['label' => 'SQL Database',          'icon' => 'bi bi-database'],
        'cache'      => ['label' => 'Memory & Cache',        'icon' => 'bi bi-lightning-charge'],
        'filesystem' => ['label' => 'Files & Permissions',   'icon' => 'bi bi-folder-check'],
        'security'   => ['label' => 'Security Audit',        'icon' => 'bi bi-shield-lock'],
        'workload'   => ['label' => 'Resources & Workload',   'icon' => 'bi bi-activity'],
    ];

    private const array STORAGE_WORKLOAD_KEYS = [
        'workload_db_size',
        'workload_db_tables',
        'workload_db_indexes',
        'workload_app_size',
        'workload_vendor_size',
        'workload_storage_size',
        'workload_assets_size',
    ];

    private ServerMetricsDetector $serverDetector;
    private WorkloadMetricsDetector $workloadDetector;
    private CacheMetricsDetector $cacheDetector;
    private PhpAndSqlMetricsDetector $phpSqlDetector;
    private WebEnvironmentMetricsDetector $webEnvDetector;

    /**
     * SystemDiagnosticsService constructor.
     *
     * @param SystemRequirementsRepositoryInterface $repository Requirements repository.
     * @param PDO                                  $pdo        Database connection instance.
     * @param string                               $basePath   Base application filesystem directory.
     * @param ServerMetricsDetector|null           $serverDetector Optional server metrics detector.
     * @param WorkloadMetricsDetector|null         $workloadDetector Optional workload metrics detector.
     * @param CacheMetricsDetector|null            $cacheDetector Optional cache metrics detector.
     * @param PhpAndSqlMetricsDetector|null        $phpSqlDetector Optional PHP and SQL metrics detector.
     * @param WebEnvironmentMetricsDetector|null   $webEnvDetector Optional web environment metrics detector.
     */
    public function __construct(
        private SystemRequirementsRepositoryInterface $repository,
        private PDO                                  $pdo,
        private string                               $basePath,
        ?ServerMetricsDetector                       $serverDetector = null,
        ?WorkloadMetricsDetector                     $workloadDetector = null,
        ?CacheMetricsDetector                        $cacheDetector = null,
        ?PhpAndSqlMetricsDetector                    $phpSqlDetector = null,
        ?WebEnvironmentMetricsDetector               $webEnvDetector = null
    ) {
        $this->serverDetector = $serverDetector ?? new ServerMetricsDetector($this->basePath);
        $this->workloadDetector = $workloadDetector ?? new WorkloadMetricsDetector($this->pdo, $this->basePath);
        $this->cacheDetector = $cacheDetector ?? new CacheMetricsDetector($this->basePath);
        $this->phpSqlDetector = $phpSqlDetector
            ?? new PhpAndSqlMetricsDetector(new SqlServerMetricsProbeRepository($this->pdo));
        $this->webEnvDetector = $webEnvDetector ?? new WebEnvironmentMetricsDetector();
    }

    /**
     * Executes live benchmark inspection and returns formatted diagnostic report.
     *
     * @param string|null $filterCategory Optional category filter.
     * @param bool        $forceRefresh    Whether to bypass cached metrics and run live benchmark.
     * @return array<string, mixed> Structured diagnostics payload.
     */
    public function runDiagnostics(?string $filterCategory = null, bool $forceRefresh = false): array
    {
        $catFilter = $this->resolveCategoryFilter($filterCategory);
        $safeSegment = ($filterCategory !== null && preg_match('/^[a-z0-9_]{1,32}$/', $filterCategory) === 1)
            ? $filterCategory
            : 'all';
        $cacheDir = rtrim($this->basePath, '/\\') . '/storage/cache';
        $relativeCache = 'diagnostics_' . $safeSegment . '.json';
        $readableCache = SafeStoragePathResolver::resolve($cacheDir, $relativeCache);

        if (!$forceRefresh && $readableCache !== null) {
            $cached = $this->loadCachedReport($readableCache);
            if ($cached !== null) {
                return $cached;
            }
        }

        $requirements = $this->repository->getActiveRequirements($catFilter);
        $results = [];
        $passed = 0;
        $warnings = 0;
        $failures = 0;

        foreach ($requirements as $req) {
            if (!$this->shouldIncludeRequirement($req, $filterCategory)) {
                continue;
            }

            $result = $this->evaluateRequirement($req);
            $cat = $req->category;

            if (!isset($results[$cat])) {
                $meta = self::CATEGORY_META[$cat] ?? ['label' => ucfirst($cat), 'icon' => 'bi bi-gear'];
                $results[$cat] = [
                    'key'   => $cat,
                    'label' => $meta['label'],
                    'icon'  => $meta['icon'],
                    'items' => [],
                ];
            }

            $results[$cat]['items'][] = $result->toArray();

            match ($result->status) {
                'pass'    => $passed++,
                'warning' => $warnings++,
                default   => $failures++,
            };
        }

        $total = $passed + $warnings + $failures;
        $score = $total > 0 ? (int) round(($passed / $total) * 100) : 100;

        $report = [
            'summary' => [
                'total_checks' => $total,
                'passed'       => $passed,
                'warnings'     => $warnings,
                'failures'     => $failures,
                'health_score' => $score,
            ],
            'categories' => $results,
        ];

        $this->persistCachedReport($cacheDir, $relativeCache, $report);

        return $report;
    }

    /** @param array<string, mixed> $report */
    private function persistCachedReport(string $cacheDir, string $relativeCache, array $report): void
    {
        $writableCache = SafeStoragePathResolver::resolveWritable($cacheDir, $relativeCache);
        if ($writableCache === null || !is_dir(dirname($writableCache)) || !is_writable(dirname($writableCache))) {
            return;
        }
        $encoded = json_encode($report, JSON_UNESCAPED_UNICODE);
        if (is_string($encoded) && file_put_contents($writableCache, $encoded) === false) {
            error_log('[SystemDiagnosticsService] Failed to write diagnostics cache file.');
        }
    }

    /**
     * Resolves high-level category filter code from specific subcategory.
     */
    private function resolveCategoryFilter(?string $filterCategory): ?string
    {
        if ($filterCategory === null || $filterCategory === 'overview' || $filterCategory === 'all') {
            return null;
        }

        return match ($filterCategory) {
            'php_core', 'php_ext'                  => 'php',
            'cache_opcache', 'cache_apcu'          => 'cache',
            'server_hardware', 'server_paths'      => 'server',
            'workload_storage', 'workload_runtime' => 'workload',
            default                                => $filterCategory,
        };
    }

    /**
     * Determines whether a specific requirement matches the selected subcategory filter.
     */
    private function shouldIncludeRequirement(SystemRequirement $req, ?string $filterCategory): bool
    {
        if ($filterCategory === null || $filterCategory === 'overview' || $filterCategory === 'all') {
            return true;
        }

        return match ($filterCategory) {
            'php_core' => !str_starts_with($req->requirementKey, 'php_ext_'),
            'php_ext' => str_starts_with($req->requirementKey, 'php_ext_'),
            'cache_opcache' => str_starts_with($req->requirementKey, 'cache_opcache'),
            'cache_apcu' => !str_starts_with($req->requirementKey, 'cache_opcache'),
            'server_hardware' => !str_starts_with($req->requirementKey, 'server_path_')
                && $req->requirementKey !== 'server_process_user',
            'server_paths' => str_starts_with($req->requirementKey, 'server_path_')
                || $req->requirementKey === 'server_process_user',
            'workload_storage' => in_array($req->requirementKey, self::STORAGE_WORKLOAD_KEYS, true),
            'workload_runtime' => !in_array($req->requirementKey, self::STORAGE_WORKLOAD_KEYS, true),
            default => true,
        };
    }

    /**
     * Loads valid cached diagnostic report payload if available.
     *
     * @return array<string, mixed>|null Decoded payload or null.
     */
    private function loadCachedReport(string $cacheFile): ?array
    {
        if (file_exists($cacheFile) && (time() - (int) filemtime($cacheFile) < 3600)) {
            $cached = (string) file_get_contents($cacheFile);
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode($cached, true);
            if (is_array($decoded) && isset($decoded['summary'], $decoded['categories'])) {
                return $decoded;
            }
        }
        return null;
    }

    /**
     * Evaluates a single system requirement based on its category and key.
     *
     * @param SystemRequirement $req System requirement definition.
     * @return RequirementCheckResult Evaluated result.
     */
    public function evaluateRequirement(SystemRequirement $req): RequirementCheckResult
    {
        return match ($req->category) {
            'server'     => $this->serverDetector->detect($req),
            'browser'    => $this->webEnvDetector->checkBrowserEnvironment($req),
            'www'        => $this->webEnvDetector->checkWww($req),
            'php'        => $this->phpSqlDetector->checkPhp($req),
            'sql'        => $this->phpSqlDetector->checkSql($req),
            'cache'      => $this->cacheDetector->detect($req),
            'filesystem' => $this->checkFilesystem($req),
            'security'   => $this->webEnvDetector->checkSecurity($req),
            'workload'   => $this->workloadDetector->detect($req),
            default      => new RequirementCheckResult($req, 'N/A', 'warning', 'Unknown category check.'),
        };
    }

    private function checkFilesystem(SystemRequirement $req): RequirementCheckResult
    {
        return match ($req->requirementKey) {
            'fs_storage_writable'   => $this->serverDetector->checkDirWritable($req, $this->basePath . '/storage'),
            'fs_cache_writable'     => $this->serverDetector->checkDirWritable(
                $req,
                $this->basePath . '/storage/cache'
            ),
            'fs_logs_writable'      => $this->serverDetector->checkDirWritable($req, $this->basePath . '/storage/logs'),
            'fs_entrypoint_protect' => $this->checkEntrypointProtected($req, $this->basePath . '/public/index.php'),
            default                 => new RequirementCheckResult($req, 'OK', 'pass', 'Filesystem check passed.'),
        };
    }

    private function checkEntrypointProtected(SystemRequirement $req, string $path): RequirementCheckResult
    {
        if (!is_file($path)) {
            return new RequirementCheckResult($req, 'Missing', 'failure', 'Entrypoint public/index.php not found.');
        }

        return is_writable($path)
            ? new RequirementCheckResult($req, 'Writable', 'warning', 'Entrypoint should be read-only in production.')
            : new RequirementCheckResult($req, 'Read-only', 'pass', 'Entrypoint is protected from write access.');
    }
}
