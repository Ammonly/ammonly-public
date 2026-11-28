<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Error;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use ErrorException;

/**
 * Converted PHP Error Exception.
 *
 * Encapsulates standard PHP error converting to throwable exception.
 *
 * @package App\Core\Error
 */
final class ConvertedPhpErrorException extends ErrorException
{
}
