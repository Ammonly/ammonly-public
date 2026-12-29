<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;

/**
 * Enforces cookie-independent per-IP hourly byte quotas and global temporary staging volume caps
 * on `POST /shop/cpq/upload`, while pruning expired temporary upload files.
 */
final class CmsCpqUploadQuotaGuard
{
    private const string LEDGER_FILE = 'cpq_upload_ledger_v1.json';
    private const int HOUR_SECONDS = 3600;

    private static ?string $storageDirOverride = null;

    public static function setStorageDirForTesting(?string $dir): void
    {
        self::$storageDirOverride = $dir;
    }

    /**
     * Checks whether `$incomingBytes` from `$clientIp` fits within both per-IP hourly and global active quotas.
     */
    public static function canAcceptUpload(string $clientIp, int $incomingBytes, ?int $now = null): bool
    {
        if ($incomingBytes <= 0) {
            return false;
        }
        $ts = $now ?? time();
        [$ipLimitBytes, $globalLimitBytes, $retentionSeconds] = self::resolveLimits();
        $fp = self::openLockedLedger();
        if ($fp === null) {
            return $incomingBytes <= $ipLimitBytes;
        }

        $entries = self::readPrunedLedger($fp, $ts, $retentionSeconds);
        [$ipHourlyBytes, $globalActiveBytes] = self::aggregateUsage($entries, $clientIp, $ts);
        flock($fp, LOCK_UN);
        fclose($fp);

        return ($ipHourlyBytes + $incomingBytes) <= $ipLimitBytes
            && ($globalActiveBytes + $incomingBytes) <= $globalLimitBytes;
    }

    /**
     * Records a completed upload in the locked quota ledger and prunes expired temporary files.
     */
    public static function recordStoredUpload(
        string $clientIp,
        int $storedBytes,
        ?string $storedPath = null,
        ?int $now = null
    ): void {
        if ($storedBytes <= 0) {
            return;
        }
        $ts = $now ?? time();
        [, , $retentionSeconds] = self::resolveLimits();
        $fp = self::openLockedLedger();
        if ($fp === null) {
            return;
        }

        $entries = self::readPrunedLedger($fp, $ts, $retentionSeconds);
        $entries[] = [
            'ip'   => self::hashIp($clientIp),
            'size' => $storedBytes,
            'ts'   => $ts,
            'path' => is_string($storedPath) ? $storedPath : '',
        ];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) json_encode($entries));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function resolveLimits(): array
    {
        $ipMb = max(1, min(1024, (int) RuntimeSettingResolver::getFloat('cms.cpq_ip_hourly_quota_mb', default: 25.0)));
        $globMb = max(
            $ipMb,
            min(10240, (int) RuntimeSettingResolver::getFloat('cms.cpq_global_temp_quota_mb', default: 500.0))
        );
        $retHours = max(1, min(720, (int) RuntimeSettingResolver::getFloat(
            'cms.cpq_temp_retention_hours',
            default: 24.0
        )));

        return [$ipMb * 1_048_576, $globMb * 1_048_576, $retHours * self::HOUR_SECONDS];
    }

    /** @return resource|null */
    private static function openLockedLedger()
    {
        $dir = self::$storageDirOverride
            ?? (rtrim(InstanceConfigPaths::rootDir(), '/\\') . '/storage/runtime/cpq_quota');
        $safePath = null;
        if (!is_link($dir)) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0o700, true);
            }
            $safePath = is_dir($dir) ? SafeStoragePathResolver::resolveWritable($dir, self::LEDGER_FILE) : null;
        }
        if ($safePath === null) {
            return null;
        }
        set_error_handler(static fn(): bool => true);
        try {
            $fp = fopen($safePath, 'c+b');
        } finally {
            restore_error_handler();
        }
        if ($fp !== false && !flock($fp, LOCK_EX)) {
            fclose($fp);
            $fp = false;
        }

        return $fp !== false ? $fp : null;
    }

    /**
     * @param resource $fp
     * @return list<array{ip: string, size: int, ts: int, path: string}>
     */
    private static function readPrunedLedger($fp, int $now, int $retentionSeconds): array
    {
        $raw = stream_get_contents($fp);
        $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : [];
        $cutoff = $now - $retentionSeconds;
        $kept = [];
        $pruned = false;
        foreach (is_array($decoded) ? $decoded : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $ts = (int) ($item['ts'] ?? 0);
            $path = (string) ($item['path'] ?? '');
            if ($ts < $cutoff) {
                self::tryUnlinkExpiredTempFile($path);
                $pruned = true;
                continue;
            }
            $kept[] = [
                'ip'   => (string) ($item['ip'] ?? ''),
                'size' => max(0, (int) ($item['size'] ?? 0)),
                'ts'   => $ts,
                'path' => $path,
            ];
        }
        if ($pruned) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($kept));
            fflush($fp);
        }

        return $kept;
    }

    /**
     * @param list<array{ip: string, size: int, ts: int, path: string}> $entries
     * @return array{0: int, 1: int}
     */
    private static function aggregateUsage(array $entries, string $clientIp, int $now): array
    {
        $ipHash = self::hashIp($clientIp);
        $hourCutoff = $now - self::HOUR_SECONDS;
        $ipBytes = 0;
        $globalBytes = 0;
        foreach ($entries as $entry) {
            $globalBytes += $entry['size'];
            if ($entry['ip'] === $ipHash && $entry['ts'] >= $hourCutoff) {
                $ipBytes += $entry['size'];
            }
        }

        return [$ipBytes, $globalBytes];
    }

    private static function tryUnlinkExpiredTempFile(string $path): void
    {
        if ($path === '' || is_link($path) || !str_contains(str_replace('\\', '/', $path), '/shop_cpq/')) {
            return;
        }
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function hashIp(string $clientIp): string
    {
        return hash('sha256', 'cpq_ip:' . strtolower(trim($clientIp)));
    }
}
