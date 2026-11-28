<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;

/**
 * Dedicated exception for system updater, update script runner, and rollback operations.
 *
 * @package App\Core\Updater\Exception
 */
final class UpdaterException extends Exception
{
}
