<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Mail;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Shared\Infrastructure\Config\InstanceConfigPaths;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFile;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;

/**
 * Shared configurable per-recipient rate and cooldown limiter for unconfirmed outbound e-mails
 * (Double Opt-In confirmations, stock-alert verifications, and opt-in guest inquiry notifications).
 *
 * Governed via `/settings/parameters`:
 * - `mail.unconfirmed_recipient_cooldown_seconds` (default `300`)
 * - `mail.unconfirmed_recipient_max_per_hour` (default `3`)
 */
final class UnconfirmedRecipientMailGuard implements ResettableCacheInterface
{
    private const int MAX_BUCKETS = 2048;
    private const int WINDOW_SECONDS = 3600;
    private const string FILE_PREFIX = 'rml_';

    /** @var array<string, list<int>> */
    private static array $buckets = [];

    private static ?string $storageDir = null;

    public static function setStorageDir(?string $storageDir): void
    {
        self::$storageDir = $storageDir !== null && trim($storageDir) !== ''
            ? rtrim(trim($storageDir), '/\\')
            : null;
    }

    public static function getStorageDir(): string
    {
        if (self::$storageDir !== null) {
            return self::$storageDir;
        }

        $base = rtrim(InstanceConfigPaths::rootDir(), '/\\') . '/storage/runtime/recipient_mail_limits';

        return PHP_SAPI === 'cli' ? ($base . '/cli_' . (int) getmypid()) : $base;
    }

    public static function reset(): void
    {
        self::$buckets = [];
        $dir = self::getStorageDir();
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }

        $files = glob($dir . '/' . self::FILE_PREFIX . '*.json');
        if (!is_array($files)) {
            return;
        }

        foreach ($files as $file) {
            $safePath = SafeStoragePathResolver::resolve($dir, basename($file));
            if ($safePath === null) {
                continue;
            }
            try {
                SafeFile::remove($safePath);
            } catch (SafeFilesystemException $e) {
                error_log('[UnconfirmedRecipientMailGuard] Failed to remove bucket: ' . $e->getMessage());
            }
        }
    }

    public static function resetMemoryState(): void
    {
        self::$buckets = [];
    }

    /**
     * Checks whether sending an unconfirmed message to `$email` within `$scope` is permitted and records the send.
     */
    public static function tryAcquire(
        string $email,
        string $scope = 'default',
        ?int $cooldownSeconds = null,
        ?int $maxPerHour = null,
        ?int $now = null
    ): bool {
        $normalized = strtolower(trim($email));
        if ($normalized === '' || !filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $effCooldown = $cooldownSeconds ?? min(86400, max(0, (int) RuntimeSettingResolver::getFloat(
            'mail.unconfirmed_recipient_cooldown_seconds',
            default: 300.0
        )));
        $effMaxHour = $maxPerHour ?? min(100, max(1, (int) RuntimeSettingResolver::getFloat(
            'mail.unconfirmed_recipient_max_per_hour',
            default: 3.0
        )));
        $ts = $now ?? time();
        $key = trim($scope) . ':' . $normalized;

        $fileVerdict = self::tryEvaluateLockedFile($key, $ts, $effCooldown, $effMaxHour);

        return $fileVerdict ?? self::evaluateInMemory($key, $ts, $effCooldown, $effMaxHour);
    }

    private static function tryEvaluateLockedFile(string $key, int $now, int $cooldown, int $maxPerHour): ?bool
    {
        $fp = self::openLockedBucketFile($key);
        if ($fp === null) {
            return null;
        }

        $raw = stream_get_contents($fp);
        $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : [];
        $hits = self::pruneTimestamps(is_array($decoded) ? $decoded : [], $now - self::WINDOW_SECONDS);
        $allowed = self::canSend($hits, $now, $cooldown, $maxPerHour);
        if ($allowed) {
            $hits[] = $now;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($hits));
            fflush($fp);
        }

        flock($fp, LOCK_UN);
        fclose($fp);
        BoundedLruMap::put(self::$buckets, $key, $hits, self::MAX_BUCKETS, self::class);

        return $allowed;
    }

    /** @return resource|null */
    private static function openLockedBucketFile(string $key)
    {
        $dir = self::getStorageDir();
        $safePath = null;
        if (!is_link($dir)) {
            try {
                SafeDirectory::ensure($dir, 0o700);
                $safePath = SafeStoragePathResolver::resolveWritable(
                    $dir,
                    self::FILE_PREFIX . hash('sha256', $key) . '.json'
                );
            } catch (SafeFilesystemException) {
                $safePath = null;
            }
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

    private static function evaluateInMemory(string $key, int $now, int $cooldown, int $maxPerHour): bool
    {
        $hits = self::pruneTimestamps(self::$buckets[$key] ?? [], $now - self::WINDOW_SECONDS);
        if (!self::canSend($hits, $now, $cooldown, $maxPerHour)) {
            return false;
        }

        $hits[] = $now;
        BoundedLruMap::put(self::$buckets, $key, $hits, self::MAX_BUCKETS, self::class);

        return true;
    }

    /** @param list<int> $hits */
    private static function canSend(array $hits, int $now, int $cooldown, int $maxPerHour): bool
    {
        if (count($hits) >= $maxPerHour) {
            return false;
        }
        $last = $hits !== [] ? $hits[count($hits) - 1] : null;

        return $last === null || ($now - $last) >= $cooldown;
    }

    /**
     * @param array<int, mixed> $timestamps
     * @return list<int>
     */
    private static function pruneTimestamps(array $timestamps, int $cutoff): array
    {
        $valid = [];
        foreach ($timestamps as $ts) {
            if (is_int($ts) && $ts > $cutoff) {
                $valid[] = $ts;
            }
        }
        sort($valid);

        return $valid;
    }
}
