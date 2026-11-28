<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Filesystem;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use Yiisoft\Files\FileHelper;

/**
 * Ensures directories exist using native Yiisoft\Files\FileHelper and verifies write permissions.
 *
 * @package App\Shared\Infrastructure\Filesystem
 */
final class SafeDirectory
{
    /**
     * Ensures that a writable directory exists, creating it recursively when missing.
     *
     * @param string $directory Absolute directory path.
     * @param int    $mode      Permission mode applied to newly created directories.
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
}
