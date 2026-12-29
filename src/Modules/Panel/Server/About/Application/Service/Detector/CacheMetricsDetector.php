<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Application\Service\Detector;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\About\Domain\Model\RequirementCheckResult;
use App\Modules\Panel\Server\About\Domain\Model\SystemRequirement;

/**
 * Opcode, APCu and File Cache Diagnostics Detector.
 *
 * @package App\Modules\Panel\Server\About\Application\Service\Detector
 */
final readonly class CacheMetricsDetector
{
    /**
     * CacheMetricsDetector constructor.
     *
     * @param string $basePath Base application filesystem directory.
     */
    public function __construct(
        private string $basePath
    ) {
    }

    /**
     * Detects cache metric based on requirement key.
     *
     * @param SystemRequirement $req System requirement definition.
     * @return RequirementCheckResult Check result.
     */
    public function detect(SystemRequirement $req): RequirementCheckResult
    {
        return match ($req->requirementKey) {
            'cache_opcache'          => $this->checkOpcacheEngine($req),
            'cache_opcache_memory'   => $this->checkOpcacheMemory($req),
            'cache_opcache_interned' => $this->checkOpcacheInterned($req),
            'cache_opcache_files'    => $this->checkOpcacheFiles($req),
            'cache_apcu'             => $this->checkApcuEngine($req),
            'cache_apcu_memory'      => $this->checkApcuMemory($req),
            'cache_file_storage'     => $this->checkFileCacheStorage($req),
            default                  => new RequirementCheckResult($req, 'Active', 'pass', 'Cache check passed.'),
        };
    }

    public function checkOpcacheEngine(SystemRequirement $req): RequirementCheckResult
    {
        $enabled = (function_exists('opcache_get_status') && is_array(opcache_get_status(false)))
            || (bool) ini_get('opcache.enable');
        $val = $enabled ? 'Enabled' : 'Disabled';
        return new RequirementCheckResult(
            $req,
            $val,
            $enabled ? 'pass' : 'fail',
            $enabled ? 'Bytecode compilation and acceleration is active.' : 'Zend OPcache is disabled.'
        );
    }

    public function checkOpcacheMemory(SystemRequirement $req): RequirementCheckResult
    {
        $mem = (int) (ini_get('opcache.memory_consumption') ?: 128);
        $val = "{$mem} MB";
        $status = 'fail';
        if ($mem >= 128) {
            $status = 'pass';
        } elseif ($mem >= 64) {
            $status = 'warning';
        }
        return new RequirementCheckResult(
            $req,
            $val,
            $status,
            $mem >= 128 ? 'OPcache memory buffer is optimal.' : 'Recommended to increase to at least 128M.'
        );
    }

    public function checkOpcacheInterned(SystemRequirement $req): RequirementCheckResult
    {
        $mem = (int) (ini_get('opcache.interned_strings_buffer') ?: 16);
        $val = "{$mem} MB";
        $status = 'fail';
        if ($mem >= 16) {
            $status = 'pass';
        } elseif ($mem >= 8) {
            $status = 'warning';
        }
        return new RequirementCheckResult(
            $req,
            $val,
            $status,
            $mem >= 16 ? 'Interned strings memory pool is optimal.' : 'Recommended at least 16M interned strings.'
        );
    }

    public function checkOpcacheFiles(SystemRequirement $req): RequirementCheckResult
    {
        $files = (int) (ini_get('opcache.max_accelerated_files') ?: 10000);
        $val = "{$files}";
        $status = $files >= 10000 ? 'pass' : 'warning';
        return new RequirementCheckResult(
            $req,
            $val,
            $status,
            $files >= 10000 ? 'OPcache file limit is sufficient.' : 'Recommended at least 10000 files in opcache.'
        );
    }

    public function checkApcuEngine(SystemRequirement $req): RequirementCheckResult
    {
        $enabled = extension_loaded('apcu') && (bool) ini_get('apc.enabled');
        $val = $enabled ? 'Enabled' : 'Disabled';
        return new RequirementCheckResult(
            $req,
            $val,
            $enabled ? 'pass' : 'warning',
            $enabled ? 'APCu cache memory is available.' : 'APCu extension is not active.'
        );
    }

    public function checkApcuMemory(SystemRequirement $req): RequirementCheckResult
    {
        $shm = (string) (ini_get('apc.shm_size') ?: '64M');
        $bytes = $this->parseBytes($shm);
        $status = 'fail';
        if ($bytes >= 33554432) {
            $status = 'pass';
        } elseif ($bytes >= 16777216) {
            $status = 'warning';
        }
        return new RequirementCheckResult(
            $req,
            $shm,
            $status,
            $bytes >= 33554432 ? 'APCu memory allocation is optimal.' : 'Recommended SHM allocation min 32M.'
        );
    }

    public function checkFileCacheStorage(SystemRequirement $req): RequirementCheckResult
    {
        $path = $this->basePath . '/storage/cache';
        $writable = is_dir($path) && is_writable($path);
        $perms = is_dir($path) ? substr(sprintf('%o', fileperms($path)), -4) : 'N/A';
        return new RequirementCheckResult(
            $req,
            $writable ? "chmod {$perms}" : 'No permission',
            $writable ? 'pass' : 'fail',
            $writable ? 'Directory storage/cache is writable.' : 'Permission error writing to storage/cache.'
        );
    }

    private function parseBytes(string $val): int
    {
        return \App\Shared\Infrastructure\Format\ByteUnitConverter::parseBytes($val);
    }
}
