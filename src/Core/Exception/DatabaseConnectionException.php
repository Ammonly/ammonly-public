<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Database Connection Exception.
 *
 * Thrown when database connection setup or configuration fails.
 *
 * @package App\Core\Exception
 */
final class DatabaseConnectionException extends RuntimeException
{
}
