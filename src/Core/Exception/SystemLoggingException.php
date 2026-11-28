<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * System Logging Exception.
 *
 * Thrown when system error log directory initialization or file writing fails.
 *
 * @package App\Core\Exception
 */
final class SystemLoggingException extends RuntimeException
{
}
