<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Dedicated Exception thrown when a requested block component is not found in DI container.
 *
 * @package App\Core\Exception
 */
final class BlockNotFoundException extends RuntimeException
{
}
