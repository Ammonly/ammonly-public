<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Thrown when an error occurs during system installation or baseline seeding.
 */
final class InstallerException extends RuntimeException
{
}
