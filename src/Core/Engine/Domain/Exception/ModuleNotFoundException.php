<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use RuntimeException;

/**
 * Module Not Found Domain Exception.
 *
 * Thrown when the engine cannot locate a module metadata record
 * by the given module name in p_core_module_records.
 *
 * @package App\Core\Engine\Domain\Exception
 */
final class ModuleNotFoundException extends RuntimeException
{
    /**
     * Creates a ModuleNotFoundException for a given module name.
     *
     * @param string $moduleName The unresolvable module name.
     * @return self Configured exception instance.
     */
    public static function forName(string $moduleName): self
    {
        $panelPrefix = AppTier::panel()->prefix();
        return new self(
            sprintf("Engine module not found: \"%s\". Register module in "
                . "{$panelPrefix}core_module_records.", $moduleName)
        );
    }
}
