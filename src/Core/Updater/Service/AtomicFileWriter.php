<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;
use HashContext;
use RuntimeException;
use Yiisoft\Files\FileHelper;

/**
 * Provides symlink-safe, 0600-precreated, atomic file and stream I/O primitives for updater services.
 *
 * @package App\Core\Updater\Service
 */
final class AtomicFileWriter
{
    private const int STREAM_CHUNK_BYTES = 65_536;

    /**
     * Pre-creates an empty private file with restricted permissions before any writer opens it.
     *
     * @throws UpdaterException If the target is a symlink, directory, or cannot be created securely.
     */
    public static function createPrivateFile(string $filePath, int $mode = 0600): void
    {
        $handle = self::openPrivateWriteStream($filePath, $mode);
        fclose($handle);
    }

    /**
     * Opens a new exclusive write stream pre-created under umask 0077 with restricted permissions.
     *
     * @return resource
     * @throws UpdaterException If parent directory or target file is unsafe or unwritable.
     */
    public static function openPrivateWriteStream(string $filePath, int $mode = 0600)
    {
        self::assertSafeWriteDestination($filePath);
        $parentDir = dirname($filePath);
        self::ensureSafeDirectory($parentDir, null, 0700);
        if (!is_writable($parentDir)) {
            throw new UpdaterException(sprintf('Target directory is not writable: %s', $parentDir));
        }

        if (is_file($filePath)) {
            self::unlinkQuietly($filePath);
        }

        $previousUmask = umask(0077);
        try {
            $handle = self::invokeFilesystem(static fn (): mixed => fopen($filePath, 'xb'));
        } finally {
            umask($previousUmask);
        }

        if (!is_resource($handle)) {
            throw new UpdaterException(sprintf('Unable to open file securely for writing: %s', $filePath));
        }

        self::invokeFilesystem(static fn (): bool => chmod($filePath, $mode));

        return $handle;
    }

    /**
     * Writes string content atomically via a private sibling temporary file and atomic rename.
     *
     * @throws UpdaterException If destination is a symlink or write/flush/rename fails.
     */
    public static function writeAtomically(string $targetPath, string $content, int $mode = 0644): void
    {
        self::assertSafeWriteDestination($targetPath);
        $parentDir = dirname($targetPath);
        self::ensureSafeDirectory($parentDir);

        $tmpPath = self::buildTempSiblingPath($targetPath);
        $handle = self::openPrivateWriteStream($tmpPath, 0600);
        $closed = false;

        try {
            self::writeAllBytes($handle, $content, $tmpPath);
            if (!fflush($handle)) {
                throw new UpdaterException(sprintf('Failed to flush temporary file: %s', $tmpPath));
            }
            fclose($handle);
            $closed = true;

            if ($mode !== 0600) {
                self::invokeFilesystem(static fn (): bool => chmod($tmpPath, $mode));
            }
            self::replaceAtomically($tmpPath, $targetPath);
        } catch (UpdaterException $e) {
            if (!$closed && is_resource($handle)) {
                fclose($handle);
            }
            self::unlinkQuietly($tmpPath);
            throw $e;
        }
    }

    /**
     * Copies a readable stream atomically into a destination path with optional byte-limit and integrity checks.
     *
     * @param resource $sourceStream
     * @return int Total bytes written.
     * @throws UpdaterException If destination is a symlink, stream read/write/integrity fails, or limit is exceeded.
     */
    public static function copyStreamAtomically(
        $sourceStream,
        string $targetPath,
        ?int $maxBytes = null,
        int $mode = 0644,
        ?int $expectedSize = null,
        ?int $expectedCrc32 = null,
    ): int {
        self::assertSafeWriteDestination($targetPath);
        $parentDir = dirname($targetPath);
        self::ensureSafeDirectory($parentDir);

        $tmpPath = self::buildTempSiblingPath($targetPath);
        $out = self::openPrivateWriteStream($tmpPath, 0600);
        $closed = false;

        try {
            $writtenTotal = self::pumpStream($sourceStream, $out, $maxBytes, $tmpPath, $expectedSize, $expectedCrc32);
            if (!fflush($out)) {
                throw new UpdaterException(sprintf('Failed to flush streamed temporary file: %s', $tmpPath));
            }
            fclose($out);
            $closed = true;

            if ($mode !== 0600) {
                self::invokeFilesystem(static fn (): bool => chmod($tmpPath, $mode));
            }
            self::replaceAtomically($tmpPath, $targetPath);

            return $writtenTotal;
        } catch (UpdaterException $e) {
            if (!$closed && is_resource($out)) {
                fclose($out);
            }
            self::unlinkQuietly($tmpPath);
            throw $e;
        }
    }

    /**
     * Copies a regular source file atomically into a destination path with validated permissions.
     *
     * @throws UpdaterException If source or target is a symlink or copy/rename fails.
     */
    public static function copyFileAtomically(string $sourcePath, string $targetPath, int $mode = 0644): void
    {
        if (is_link($sourcePath) || !is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new UpdaterException(sprintf('Source file is missing, unreadable, or a symlink: %s', $sourcePath));
        }

        $sourceHandle = self::invokeFilesystem(static fn (): mixed => fopen($sourcePath, 'rb'));
        if (!is_resource($sourceHandle)) {
            throw new UpdaterException(sprintf('Unable to open source file for reading: %s', $sourcePath));
        }

        try {
            self::copyStreamAtomically($sourceHandle, $targetPath, null, $mode);
        } finally {
            fclose($sourceHandle);
        }
    }

    /**
     * Validates an octal permission string (e.g. '0644', '0755') and rejects unsafe special/world-writable bits.
     *
     * @throws UpdaterException If permissions string is malformed or world-writable.
     */
    public static function parseValidatedOctalMode(string $permissions): int
    {
        $trimmed = trim($permissions);
        if (preg_match('/^0?[0-7]{3}$/', $trimmed) !== 1) {
            throw new UpdaterException(sprintf('Invalid octal file permissions value: %s', $permissions));
        }

        $mode = (int) octdec($trimmed);
        if (($mode & 0002) !== 0) {
            throw new UpdaterException(sprintf('World-writable file permissions are forbidden: %s', $permissions));
        }

        return $mode;
    }

    /**
     * Ensures a non-symlink directory exists, applying `$createMode` only when creating it or `$mode` unconditionally.
     *
     * @throws UpdaterException If the directory path is a symlink, file, or cannot be created.
     */
    public static function ensureSafeDirectory(string $directory, ?int $mode = null, int $createMode = 0755): void
    {
        if (is_link($directory)) {
            throw new UpdaterException(sprintf('Refusing to use symlinked directory: %s', $directory));
        }
        if (file_exists($directory) && !is_dir($directory)) {
            throw new UpdaterException(sprintf('Directory path is occupied by a non-directory file: %s', $directory));
        }

        if (!is_dir($directory)) {
            try {
                FileHelper::ensureDirectory($directory, $mode ?? $createMode);
            } catch (RuntimeException $e) {
                throw new UpdaterException(sprintf('Unable to create directory %s: %s', $directory, $e->getMessage()));
            }
        }

        if ($mode !== null && is_dir($directory)) {
            self::invokeFilesystem(static fn (): bool => chmod($directory, $mode));
        }
    }

    /**
     * Removes a regular non-symlink file if present without emitting PHP warnings.
     */
    public static function unlinkQuietly(string $path): void
    {
        if (!is_link($path) && is_file($path)) {
            self::invokeFilesystem(static fn (): bool => unlink($path));
        }
    }

    /**
     * Executes a filesystem call with a scoped error handler instead of `@` error suppression.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function invokeFilesystem(callable $callback): mixed
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $callback();
        } finally {
            restore_error_handler();
        }
    }

    /** @throws UpdaterException */
    private static function assertSafeWriteDestination(string $targetPath): void
    {
        if (is_link($targetPath)) {
            throw new UpdaterException(sprintf('Refusing to write through symlink: %s', $targetPath));
        }
        if (is_dir($targetPath)) {
            throw new UpdaterException(sprintf('Refusing to overwrite directory as file: %s', $targetPath));
        }
        if (is_link(dirname($targetPath))) {
            throw new UpdaterException(sprintf('Refusing to write into symlinked directory: %s', dirname($targetPath)));
        }
    }

    private static function buildTempSiblingPath(string $targetPath): string
    {
        return $targetPath . '.tmp.' . bin2hex(random_bytes(6));
    }

    /**
     * @param resource $handle
     * @throws UpdaterException
     */
    private static function writeAllBytes($handle, string $content, string $path): void
    {
        $total = strlen($content);
        $offset = 0;
        while ($offset < $total) {
            $chunk = $offset === 0 ? $content : substr($content, $offset);
            $written = self::invokeFilesystem(static fn (): int|false => fwrite($handle, $chunk));
            if ($written === false || $written === 0) {
                throw new UpdaterException(sprintf('Incomplete write to temporary file: %s', $path));
            }
            $offset += $written;
        }
    }

    /**
     * @param resource $sourceStream
     * @param resource $destHandle
     * @throws UpdaterException
     */
    private static function pumpStream(
        $sourceStream,
        $destHandle,
        ?int $maxBytes,
        string $tmpPath,
        ?int $expectedSize = null,
        ?int $expectedCrc32 = null,
    ): int {
        $writtenTotal = 0;
        $crcContext = $expectedCrc32 !== null ? hash_init('crc32b') : null;

        while (!feof($sourceStream)) {
            $chunk = self::invokeFilesystem(
                static fn (): string|false => fread($sourceStream, self::STREAM_CHUNK_BYTES)
            );
            if ($chunk === false) {
                throw new UpdaterException('Failed reading source stream during atomic file write.');
            }
            $chunkLen = strlen($chunk);
            if ($chunkLen === 0) {
                continue;
            }
            if ($maxBytes !== null && ($writtenTotal + $chunkLen) > $maxBytes) {
                throw new UpdaterException('Extracted stream exceeded maximum uncompressed byte limit.');
            }
            if ($crcContext !== null) {
                hash_update($crcContext, $chunk);
            }
            self::writeAllBytes($destHandle, $chunk, $tmpPath);
            $writtenTotal += $chunkLen;
        }

        self::assertStreamIntegrity($writtenTotal, $expectedSize, $crcContext, $expectedCrc32);

        return $writtenTotal;
    }

    /** @throws UpdaterException */
    private static function assertStreamIntegrity(
        int $writtenTotal,
        ?int $expectedSize,
        ?HashContext $crcContext,
        ?int $expectedCrc32,
    ): void {
        if ($expectedSize !== null && $writtenTotal !== $expectedSize) {
            throw new UpdaterException(sprintf(
                'Extracted stream size mismatch (expected %d bytes, got %d bytes).',
                $expectedSize,
                $writtenTotal
            ));
        }

        if ($crcContext !== null && $expectedCrc32 !== null) {
            $actualCrc = (int) hexdec(hash_final($crcContext));
            if (($actualCrc & 0xFFFFFFFF) !== ($expectedCrc32 & 0xFFFFFFFF)) {
                throw new UpdaterException('Extracted stream CRC32 integrity verification failed.');
            }
        }
    }

    /** @throws UpdaterException */
    private static function replaceAtomically(string $tmpPath, string $targetPath): void
    {
        if (is_link($targetPath)) {
            throw new UpdaterException(sprintf('Refusing to replace symlink target: %s', $targetPath));
        }
        $renamed = self::invokeFilesystem(static fn (): bool => rename($tmpPath, $targetPath));
        if (!$renamed) {
            throw new UpdaterException(sprintf('Atomic file rename failed for target: %s', $targetPath));
        }
    }
}
