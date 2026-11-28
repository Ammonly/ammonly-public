<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Filesystem;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use Yiisoft\Files\FileHelper;

/**
 * Robust filesystem file operations wrapper using Yiisoft FileHelper with contextual exceptions.
 *
 * @package App\Shared\Infrastructure\Filesystem
 */
final class SafeFile
{
    /**
     * Atomically or securely writes content to target file path.
     *
     * @param string $filePath Target file path.
     * @param string $content File content string.
     * @param int $flags Flags passed to file_put_contents (e.g. LOCK_EX, FILE_APPEND).
     * @throws SafeFilesystemException If parent directory cannot be prepared or file cannot be written.
     */
    public static function write(string $filePath, string $content, int $flags = LOCK_EX): void
    {
        $dir = dirname($filePath);
        SafeDirectory::ensure($dir, 0775);

        try {
            $result = self::runQuietly(static fn(): int|false => file_put_contents($filePath, $content, $flags));
            if ($result === false) {
                throw new SafeFilesystemException(sprintf('Failed to write content to file "%s".', $filePath));
            }
        } catch (SafeFilesystemException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new SafeFilesystemException(
                sprintf('Failed to write content to file "%s": %s', $filePath, $e->getMessage()),
                0,
                $e
            );
        }
    }

    /**
     * Safely reads content from target file path.
     *
     * @param string $filePath File to read.
     * @return string File contents.
     * @throws SafeFilesystemException If file does not exist or cannot be read.
     */
    public static function read(string $filePath): string
    {
        if (!is_file($filePath)) {
            throw new SafeFilesystemException(sprintf('File "%s" does not exist.', $filePath));
        }

        $content = self::runQuietly(static fn(): string|false => file_get_contents($filePath));
        if ($content === false) {
            throw new SafeFilesystemException(sprintf('Unable to read content from file "%s".', $filePath));
        }

        return $content;
    }

    /**
     * Safely deletes file or symlink (including dangling symlinks) if present.
     *
     * @param string $filePath File path to remove.
     * @return bool True if file was removed, false if file did not exist.
     * @throws SafeFilesystemException If file deletion encounters an error.
     */
    public static function remove(string $filePath): bool
    {
        if (!is_file($filePath) && !is_link($filePath) && !file_exists($filePath)) {
            return false;
        }

        try {
            FileHelper::unlink($filePath);
            return true;
        } catch (Exception $e) {
            throw new SafeFilesystemException(
                sprintf('Failed to remove file "%s": %s', $filePath, $e->getMessage()),
                0,
                $e
            );
        }
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function runQuietly(callable $operation): mixed
    {
        set_error_handler(static fn(): bool => true);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
