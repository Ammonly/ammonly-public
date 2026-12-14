<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Filesystem;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use Yiisoft\Files\FileHelper;

/**
 * Ensures directories and atomic files exist safely across read-only mounts and strict PHP-FPM `umask` settings.
 *
 * @package App\Shared\Infrastructure\Filesystem
 */
final class SafeDirectory
{
    public const int PUBLIC_ASSET_FILE_MODE = 0644;

    /**
     * Ensures that a writable directory exists, creating it recursively when missing.
     *
     * @throws SafeFilesystemException When the directory cannot be created or is not writable.
     */
    public static function ensure(string $directory, int $mode): void
    {
        try {
            FileHelper::ensureDirectory($directory, $mode);
        } catch (Exception $e) {
            throw new SafeFilesystemException(sprintf('Directory "%s" cannot be created.', $directory), 0, $e);
        }

        if (!is_writable($directory)) {
            throw new SafeFilesystemException(sprintf('Directory "%s" is not writable.', $directory));
        }
    }

    /**
     * Non-throwing directory initializer safe on read-only bind mounts (`read_only: true` / `:ro`) and strict `umask`.
     */
    public static function ensureIfWritable(string $directory, int $mode = 0755): bool
    {
        $normalized = rtrim(str_replace('\\', '/', trim($directory)), '/');
        if (!self::isCandidateDirectoryPath($normalized)) {
            return false;
        }
        if (is_dir($normalized)) {
            return is_writable($normalized);
        }

        [$ancestor, $missingSegments] = self::collectMissingSegments($normalized);

        return self::isWritableAncestor($ancestor)
            && self::createMissingSegments($missingSegments, $mode)
            && !is_link($normalized)
            && is_dir($normalized)
            && is_writable($normalized);
    }

    /**
     * Atomically writes `$content` to `$targetPath` using a sibling temp file, `fflush()`, explicit `$fileMode`
     * `chmod()` (bypassing PHP-FPM `umask 0027`), and `rename()`, silently returning `false` on read-only mounts.
     */
    public static function writeFileAtomically(
        string $targetPath,
        string $content,
        int $fileMode = self::PUBLIC_ASSET_FILE_MODE,
        int $dirMode = 0755,
    ): bool {
        if (!self::canWriteTargetFile($targetPath, $dirMode)) {
            return false;
        }

        $tmpPath = $targetPath . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        $committed = self::writeTempFileAndFlush($tmpPath, $content)
            && self::chmodQuietly($tmpPath, $fileMode)
            && self::invokeQuietly(static fn(): bool => rename($tmpPath, $targetPath));
        if (!$committed) {
            self::unlinkQuietly($tmpPath);

            return false;
        }
        self::chmodQuietly($targetPath, $fileMode);

        return true;
    }

    public static function markPublicAssetReadable(string $path): bool
    {
        return self::chmodQuietly($path, self::PUBLIC_ASSET_FILE_MODE);
    }

    public static function chmodQuietly(string $path, int $mode): bool
    {
        return !is_link($path) && self::invokeQuietly(static fn(): bool => chmod($path, $mode));
    }

    /**
     * Reads a file without emitting transient PHP warnings during concurrent atomic renames on Windows/POSIX.
     */
    public static function readFileQuietly(string $path, ?int $maxLength = null): ?string
    {
        if ($path === '' || is_link($path) || !is_file($path)) {
            return null;
        }
        $raw = self::invokeQuietly(
            static fn(): string|false => $maxLength !== null
                ? file_get_contents($path, false, null, 0, $maxLength)
                : file_get_contents($path)
        );

        return is_string($raw) ? $raw : null;
    }

    private static function isCandidateDirectoryPath(string $normalized): bool
    {
        return $normalized !== ''
            && !is_link($normalized)
            && (!file_exists($normalized) || is_dir($normalized));
    }

    private static function isWritableAncestor(string $ancestor): bool
    {
        return $ancestor !== '' && !is_link($ancestor) && is_dir($ancestor) && is_writable($ancestor);
    }

    /** @return array{0: string, 1: list<string>} */
    private static function collectMissingSegments(string $normalized): array
    {
        $missing = [];
        $cursor = $normalized;
        while ($cursor !== '' && !file_exists($cursor) && !is_link($cursor)) {
            $missing[] = $cursor;
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }

        return [$cursor, array_reverse($missing)];
    }

    /** @param list<string> $segments */
    private static function createMissingSegments(array $segments, int $mode): bool
    {
        foreach ($segments as $segment) {
            if (!is_dir($segment)) {
                $created = self::invokeQuietly(static fn(): bool => mkdir($segment, $mode, false));
                if (!$created && !is_dir($segment)) {
                    return false;
                }
            }
            self::chmodQuietly($segment, $mode);
        }

        return true;
    }

    private static function canWriteTargetFile(string $targetPath, int $dirMode): bool
    {
        return !is_link($targetPath)
            && !is_dir($targetPath)
            && self::ensureIfWritable(dirname($targetPath), $dirMode)
            && (!file_exists($targetPath) || is_writable($targetPath));
    }

    private static function writeTempFileAndFlush(string $tmpPath, string $content): bool
    {
        $handle = self::invokeQuietly(static fn(): mixed => fopen($tmpPath, 'wb'));
        if (!is_resource($handle)) {
            return false;
        }
        try {
            $bytes = self::invokeQuietly(static fn(): int|false => fwrite($handle, $content));

            return $bytes === strlen($content) && self::invokeQuietly(static fn(): bool => fflush($handle));
        } finally {
            fclose($handle);
        }
    }

    private static function unlinkQuietly(string $path): void
    {
        if (!is_link($path) && is_file($path)) {
            self::invokeQuietly(static fn(): bool => unlink($path));
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function invokeQuietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
