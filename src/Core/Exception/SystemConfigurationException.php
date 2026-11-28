<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * System Configuration Exception.
 *
 * Thrown when required system parameters or database configurations are missing.
 *
 * @package App\Core\Exception
 */
final class SystemConfigurationException extends RuntimeException
{
}
