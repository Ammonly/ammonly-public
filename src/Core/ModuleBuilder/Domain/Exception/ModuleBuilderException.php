<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;

/**
 * Domain exception for visual Module Builder and dynamic schema generation operations.
 *
 * @package App\Core\ModuleBuilder\Domain\Exception
 */
final class ModuleBuilderException extends Exception
{
}
