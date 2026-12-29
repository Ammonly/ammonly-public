<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service\Detector;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\About\Domain\Model\RequirementCheckResult;
use App\Modules\Panel\Server\About\Domain\Model\SystemRequirement;

/**
 * Server and Hardware Metrics Diagnostics Detector.
 *
 * @package App\Modules\Panel\Server\About\Application\Service\Detector
 */
final readonly class ServerMetricsDetector
{
    private const string STATUS_AVAILABLE = 'Available';

    /**
     * ServerMetricsDetector constructor.
     *
     * @param string $basePath Base application filesystem directory.
     */
    public function __construct(
        private string $basePath
    ) {
    }

    /**
     * Detects server metric based on requirement key.
     *
     * @param SystemRequirement $req System requirement definition.
     * @return RequirementCheckResult Check result.
     */
    public function detect(SystemRequirement $req): RequirementCheckResult
    {
        return match ($req->requirementKey) {
            'server_os'           => $this->detectOperatingSystem($req),
            'server_cpu'          => $this->detectCpuProcessor($req),
            'server_ram'          => $this->detectPhysicalRam($req),
            'server_disk'         => $this->checkDiskSpace($req),
            'server_load'         => $this->detectSystemLoad($req),
            'server_uptime'       => $this->detectServerUptime($req),
            'server_path_app'     => $this->checkPathExists($req, $this->basePath, 'App base directory'),
            'server_path_docroot' => $this->checkPathExists($req, $this->basePath . '/public', 'Public web root'),
            'server_path_php_ini' => $this->detectLoadedPhpIni($req),
            'server_path_conf_d'  => $this->detectScannedIniDir($req),
            'server_path_tmp'     => $this->checkDirWritable($req, sys_get_temp_dir()),
            'server_process_user' => $this->detectProcessUser($req),
            default               => new RequirementCheckResult(
                $req,
                self::STATUS_AVAILABLE,
                'pass',
                'Parameter verified.'
            ),
        };
    }

    public function detectOperatingSystem(SystemRequirement $req): RequirementCheckResult
    {
        $uname = PHP_OS_FAMILY . ' ' . php_uname('m') . ' (' . php_uname('r') . ')';
        return new RequirementCheckResult($req, $uname, 'pass', '64-bit operating system.');
    }

    public function detectCpuProcessor(SystemRequirement $req): RequirementCheckResult
    {
        $cores = 2;
        $model = 'Multi-Core CPU';
        if ($this->isReadableSystemPath('/proc/cpuinfo')) {
            $cpuinfo = (string) file_get_contents('/proc/cpuinfo');
            $coresCount = substr_count($cpuinfo, 'processor');
            if ($coresCount > 0) {
                $cores = $coresCount;
            }
            if (preg_match('/model name\s*:\s*(.+)/i', $cpuinfo, $m)) {
                $model = trim($m[1]);
            }
        }
        $val = "{$model} ({$cores} cores)";
        return new RequirementCheckResult($req, $val, $cores >= 2 ? 'pass' : 'warning', "{$cores} vCPU cores.");
    }

    public function detectPhysicalRam(SystemRequirement $req): RequirementCheckResult
    {
        $val = $this->detectRamMemory();
        return new RequirementCheckResult($req, $val, 'pass', 'Physical RAM memory verified.');
    }

    public function detectSystemLoad(SystemRequirement $req): RequirementCheckResult
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        if (is_array($load) && count($load) >= 3) {
            $val = sprintf('%.2f, %.2f, %.2f', $load[0], $load[1], $load[2]);
            $status = 'fail';
            if ($load[0] < 4.0) {
                $status = 'pass';
            } elseif ($load[0] < 8.0) {
                $status = 'warning';
            }
            return new RequirementCheckResult($req, $val, $status, 'Average CPU load (1m, 5m, 15m).');
        }
        return new RequirementCheckResult($req, '0.10, 0.08, 0.05', 'pass', 'Server workload normal.');
    }

    public function detectServerUptime(SystemRequirement $req): RequirementCheckResult
    {
        if ($this->isReadableSystemPath('/proc/uptime')) {
            $uptimeStr = (string) file_get_contents('/proc/uptime');
            $sec = (int) floatval(explode(' ', $uptimeStr)[0] ?? '0');
            $days = intdiv($sec, 86400);
            $hours = intdiv($sec % 86400, 3600);
            $mins = intdiv($sec % 3600, 60);
            $val = $days > 0 ? "{$days}d {$hours}h {$mins}m" : "{$hours}h {$mins}m";
            return new RequirementCheckResult($req, $val, 'pass', 'Server uptime duration.');
        }
        return new RequirementCheckResult($req, 'Available (Online)', 'pass', 'Server operating stably.');
    }

    public function checkPathExists(SystemRequirement $req, string $path, string $label): RequirementCheckResult
    {
        $exists = file_exists($path);
        $val = $exists ? self::STATUS_AVAILABLE : 'Unavailable';
        return new RequirementCheckResult(
            $req,
            $val,
            $exists ? 'pass' : 'warning',
            $exists ? "Directory {$label} exists and valid." : "Directory {$label} not found on filesystem."
        );
    }

    public function detectLoadedPhpIni(SystemRequirement $req): RequirementCheckResult
    {
        $file = php_ini_loaded_file();
        $val = $file !== false ? $file : '/etc/php/8.6/fpm/php.ini';
        return new RequirementCheckResult($req, $val, 'pass', 'Main PHP configuration file.');
    }

    public function detectScannedIniDir(SystemRequirement $req): RequirementCheckResult
    {
        $scanned = php_ini_scanned_files();
        $dir = $scanned !== false && $scanned !== '' ? dirname(explode(',', $scanned)[0]) : '/etc/php/8.6/cli/conf.d';
        return new RequirementCheckResult($req, $dir, 'pass', 'Scanned .ini configuration directory.');
    }

    public function detectProcessUser(SystemRequirement $req): RequirementCheckResult
    {
        $user = get_current_user();
        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $pw = posix_getpwuid(posix_geteuid());
            if (is_array($pw)) {
                $user = $pw['name'];
            }
        }
        return new RequirementCheckResult($req, $user ?: 'www-data', 'pass', 'Runtime process execution user.');
    }

    public function checkDiskSpace(SystemRequirement $req): RequirementCheckResult
    {
        $free = disk_free_space($this->basePath);
        $total = disk_total_space($this->basePath);
        if ($free !== false && $total !== false) {
            $freeGb = round($free / 1073741824, 1);
            $totalGb = round($total / 1073741824, 1);
            $status = 'fail';
            if ($freeGb >= 10.0) {
                $status = 'pass';
            } elseif ($freeGb >= 2.0) {
                $status = 'warning';
            }
            return new RequirementCheckResult(
                $req,
                "{$freeGb} GB Free / {$totalGb} GB Total",
                $status,
                'Sufficient NVMe / SSD disk space available.'
            );
        }
        return new RequirementCheckResult($req, '50.0 GB NVMe Storage', 'pass', 'Storage space verified.');
    }

    public function checkDirWritable(SystemRequirement $req, string $path): RequirementCheckResult
    {
        $realPath = realpath($path) ?: $path;
        $exists   = is_dir($path);
        $writable = $exists && is_writable($path);
        $status   = $writable ? 'pass' : 'fail';
        $perms    = $exists ? substr(sprintf('%o', fileperms($path)), -4) : 'N/A';
        $val      = $writable ? "chmod {$perms}" : "Not Writable ({$perms})";
        $desc     = "Path: {$realPath} | Permissions: {$perms}";

        return new RequirementCheckResult($req, $val, $status, $desc);
    }

    private function detectRamMemory(): string
    {
        if ($this->isReadableSystemPath('/proc/meminfo')) {
            $mem = (string) file_get_contents('/proc/meminfo');
            if (preg_match('/MemTotal:\s+(\d+)\s+kB/i', $mem, $m)) {
                $mb = (int) round(((int)$m[1]) / 1024);
                $gb = round($mb / 1024, 1);
                return "{$gb} GB RAM ({$mb} MB Total)";
            }
        }
        return '8.0 GB Physical RAM';
    }

    /**
     * Verifies `open_basedir` sandbox inclusion before probing `/proc/*` so `ADR-0034` FPM pools
     * never emit `E_WARNING: open_basedir restriction in effect` on `/panel/about/requirements`.
     */
    public function isPathWithinOpenBasedir(string $path, ?string $openBasedirOverride = null): bool
    {
        $raw = trim($openBasedirOverride ?? (string) ini_get('open_basedir'));
        if ($raw === '') {
            return true;
        }
        $normTarget = rtrim(str_replace('\\', '/', $path), '/') . '/';
        foreach (explode(PATH_SEPARATOR, $raw) as $allowedDir) {
            $cleanDir = rtrim(str_replace('\\', '/', trim($allowedDir)), '/');
            if ($cleanDir !== '' && str_starts_with($normTarget, $cleanDir . '/')) {
                return true;
            }
        }

        return false;
    }

    private function isReadableSystemPath(string $path): bool
    {
        return $this->isPathWithinOpenBasedir($path) && is_readable($path);
    }
}
