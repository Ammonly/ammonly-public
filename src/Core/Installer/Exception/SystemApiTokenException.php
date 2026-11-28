<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Dedicated exception for system API token generation and persistence operations.
 *
 * @package App\Core\Installer\Exception
 */
final class SystemApiTokenException extends RuntimeException
{
}
