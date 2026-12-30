<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\InstallerException;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use App\Shared\Infrastructure\Filesystem\SafeFilesystemException;

/**
 * Filesystem helper for cleaning directories, managing installer permissions, and atomic secret writes.
 *
 * @package App\Core\Installer\Service
 */
final class InstallerFileSystemHelper
{
    private const array SENSITIVE_BASENAMES = [
        'paired_peers.php',
        'paired_peers.json',
        'join_state.php',
        'join_state.json',
        '.env',
        '.env.docker',
        '.secrets.env',
        'database.php',
        'security.php',
        'api.php',
    ];

    private const array SENSITIVE_EXTENSIONS = ['key', 'pem', 'env', 'secret'];

    /**
     * Recursively cleans all contents inside a directory without deleting the directory itself.
     */
    public static function cleanDirectory(string $target): void
    {
        if (!is_dir($target)) {
            return;
        }
        $items = self::invokeQuietly(static fn(): array|false => scandir($target)) ?: [];
        foreach ($items as $item) {
            if ($item !== '.' && $item !== '..') {
                self::cleanDirectoryEntry($target . '/' . $item, $item);
            }
        }
    }

    private static function cleanDirectoryEntry(string $fullPath, string $item): void
    {
        if (is_link($fullPath)) {
            if (!self::removeFileIfExists($fullPath)) {
                self::removeDirectoryIfEmpty($fullPath);
            }
            return;
        }
        if (is_dir($fullPath)) {
            self::cleanDirectory($fullPath);
            self::removeDirectoryIfEmpty($fullPath);
        } elseif (is_file($fullPath) && $item !== '.gitkeep') {
            self::removeFileIfExists($fullPath);
        }
    }

    /**
     * Recursively applies directory and file permissions while protecting private key and secret files.
     */
    public static function setPermissionsRecursive(string $target): void
    {
        if (is_link($target) || !file_exists($target) || self::isSensitivePath($target)) {
            return;
        }
        if (is_dir($target)) {
            self::safeChmod($target, 02750);
            self::safeChgrp($target, 'www-data');
            $items = self::invokeQuietly(static fn(): array|false => scandir($target)) ?: [];
            foreach ($items as $item) {
                if ($item !== '.' && $item !== '..') {
                    self::setPermissionsRecursive($target . '/' . $item);
                }
            }
            return;
        }

        $currentPerms = self::invokeQuietly(static fn(): int|false => fileperms($target));
        $currentMode = is_int($currentPerms) ? ($currentPerms & 0777) : 0644;
        if ($currentMode > 0600) {
            self::safeChmod($target, 0640);
            self::safeChgrp($target, 'www-data');
        }
    }

    /**
     * Ensures a writable directory exists without using the `@` suppression operator.
     */
    public static function ensureDirectory(string $dir, int $mode = 0750): void
    {
        try {
            SafeDirectory::ensure($dir, $mode);
        } catch (SafeFilesystemException $e) {
            throw new InstallerException(sprintf("Failed to create directory '%s'.", $dir), 0, $e);
        }
    }

    /**
     * Atomically writes sensitive data (keys, passwords, tokens) ensuring restrictive mode before writing bytes.
     */
    public static function writeSecretFile(string $path, string $content, int $mode = 0600): void
    {
        self::ensureDirectory(dirname($path), 0750);
        $tmpPath = dirname($path) . '/.tmp_sec_' . bin2hex(random_bytes(8));
        $prevUmask = umask(0077);
        $handle = false;
        try {
            $handle = self::invokeQuietly(static fn(): mixed => fopen($tmpPath, 'xb'));
            if (!is_resource($handle)) {
                throw new InstallerException(sprintf("Failed to create temporary secret file for '%s'.", $path));
            }
            self::safeChmod($tmpPath, 0600);
            $written = self::invokeQuietly(static fn(): int|false => fwrite($handle, $content));
            fclose($handle);
            $handle = false;
            if ($written === false || $written !== strlen($content)) {
                throw new InstallerException(sprintf("Failed to write secret payload to '%s'.", $path));
            }
            self::safeChmod($tmpPath, $mode);
            if (is_file($path) && PHP_OS_FAMILY === 'Windows') {
                self::safeChmod($path, 0600);
            }
            if (!self::invokeQuietly(static fn(): bool => rename($tmpPath, $path))) {
                throw new InstallerException(sprintf("Failed to atomically persist secret file '%s'.", $path));
            }
            self::safeChmod($path, $mode);
        } catch (\Exception $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            self::removeFileIfExists($tmpPath);
            throw $e;
        } finally {
            umask($prevUmask);
        }
    }

    /**
     * Atomically writes a non-secret configuration or template file with specified permissions.
     */
    public static function writeFile(string $path, string $content, int $mode = 0640): void
    {
        self::ensureDirectory(dirname($path), 0750);
        $tmpPath = dirname($path) . '/.tmp_cfg_' . bin2hex(random_bytes(8));
        $written = self::invokeQuietly(static fn(): int|false => file_put_contents($tmpPath, $content));
        if ($written === false || $written !== strlen($content)) {
            self::removeFileIfExists($tmpPath);
            throw new InstallerException(sprintf("Failed to write configuration file '%s'.", $path));
        }
        self::safeChmod($tmpPath, $mode);
        if (!self::invokeQuietly(static fn(): bool => rename($tmpPath, $path))) {
            self::removeFileIfExists($tmpPath);
            throw new InstallerException(sprintf("Failed to atomically move file to '%s'.", $path));
        }
        self::safeChmod($path, $mode);
    }

    /**
     * Creates a private `0700` staging directory inside the system temporary directory.
     */
    public static function createPrivateTempDir(string $prefix): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/' . $prefix . bin2hex(random_bytes(6));
        $prevUmask = umask(0077);
        try {
            $created = self::invokeQuietly(static fn(): bool => mkdir($dir, 0700, false));
            if (!$created || !is_dir($dir)) {
                throw new InstallerException(sprintf("Failed to create private staging directory '%s'.", $dir));
            }
            self::safeChmod($dir, 0700);
        } finally {
            umask($prevUmask);
        }

        return $dir;
    }

    public static function removeDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        self::cleanDirectory($dir);
        self::removeFileIfExists($dir . '/.gitkeep');
        self::removeDirectoryIfEmpty($dir);
    }

    public static function removeFileIfExists(string $path): bool
    {
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        if (PHP_OS_FAMILY === 'Windows' && !is_link($path)) {
            self::safeChmod($path, 0600);
        }

        return (bool) self::invokeQuietly(static fn(): bool => unlink($path));
    }

    public static function removeDirectoryIfEmpty(string $path): bool
    {
        if (!is_dir($path)) {
            return true;
        }

        return (bool) self::invokeQuietly(static fn(): bool => rmdir($path));
    }

    public static function safeChmod(string $path, int $mode): bool
    {
        return (bool) self::invokeQuietly(static fn(): bool => chmod($path, $mode));
    }

    public static function safeChgrp(string $path, string $group): bool
    {
        return (bool) self::invokeQuietly(static fn(): bool => chgrp($path, $group));
    }

    public static function safeCopy(string $src, string $dst): bool
    {
        return (bool) self::invokeQuietly(static fn(): bool => copy($src, $dst));
    }

    public static function safeTouch(string $path, int $mtime): bool
    {
        return (bool) self::invokeQuietly(static fn(): bool => touch($path, $mtime));
    }

    public static function safeReadFile(string $path): string
    {
        if (!is_file($path) || !is_readable($path)) {
            return '';
        }
        $raw = self::invokeQuietly(static fn(): string|false => file_get_contents($path));

        return is_string($raw) ? $raw : '';
    }

    public static function safeFileSize(string $path): int
    {
        if (!is_file($path)) {
            return 0;
        }
        $size = self::invokeQuietly(static fn(): int|false => filesize($path));

        return is_int($size) ? $size : 0;
    }

    public static function safeFileMtime(string $path): int
    {
        if (!is_file($path)) {
            return 0;
        }
        $mtime = self::invokeQuietly(static fn(): int|false => filemtime($path));

        return is_int($mtime) ? $mtime : 0;
    }

    public static function safeDiskFreeSpace(string $path): int
    {
        $bytes = self::invokeQuietly(static fn(): float|false => disk_free_space($path));

        return $bytes !== false ? (int) $bytes : 0;
    }

    public static function safeAppendFile(string $path, string $content, int $flags = FILE_APPEND | LOCK_EX): bool
    {
        $written = self::invokeQuietly(static fn(): int|false => file_put_contents($path, $content, $flags));

        return $written !== false;
    }

    /**
     * Resolves a potentially relative file path consistently against `$rootDir`.
     */
    public static function resolvePathAgainstRoot(string $rawPath, string $rootDir): string
    {
        if ($rawPath === '' || is_file($rawPath)) {
            return $rawPath;
        }
        $candidate = rtrim($rootDir, '/\\') . '/' . ltrim($rawPath, '/\\');

        return is_file($candidate) ? $candidate : $rawPath;
    }

    private static function isSensitivePath(string $path): bool
    {
        $normalized = strtolower(str_replace('\\', '/', $path));
        if (
            str_ends_with($normalized, '/storage/cluster')
            || str_contains($normalized, '/storage/cluster/')
            || str_ends_with($normalized, '/storage/tls')
            || str_contains($normalized, '/storage/tls/')
        ) {
            return true;
        }

        $base = strtolower(basename($normalized));
        if (in_array($base, self::SENSITIVE_BASENAMES, true) || str_starts_with($base, '.env')) {
            return true;
        }

        $ext = strtolower((string) pathinfo($base, PATHINFO_EXTENSION));

        return in_array($ext, self::SENSITIVE_EXTENSIONS, true);
    }

    /**
     * Checks whether a local loopback TCP port is currently bound.
     */
    public static function isLocalPortBound(int $port, float $timeoutSeconds = 0.2): bool
    {
        $sock = self::invokeQuietly(static function () use ($port, $timeoutSeconds): mixed {
            $errno = 0;
            $errstr = '';

            return fsockopen('127.0.0.1', $port, $errno, $errstr, $timeoutSeconds);
        });
        if (is_resource($sock)) {
            fclose($sock);

            return true;
        }

        return false;
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function invokeQuietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
