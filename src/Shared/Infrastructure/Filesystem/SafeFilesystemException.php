<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Filesystem;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Dedicated filesystem exception for SafeFile and SafeDirectory operations.
 *
 * @package App\Shared\Infrastructure\Filesystem
 */
final class SafeFilesystemException extends RuntimeException
{
}
