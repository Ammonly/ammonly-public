<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Installer;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for dynamically resolving, verifying or allocating internal INT UNSIGNED module identifiers.
 *
 * Ensures system modules (1..999) and user dynamic modules (>=1000) avoid ID collisions.
 *
 * @package App\Core\Engine\Domain\Installer
 */
interface ModuleIdResolverInterface
{
    /**
     * Resolves integer module ID by unique programmatic module name.
     *
     * @param string $moduleName Unique programmatic name (e.g. 'companies').
     * @return int|null Existing ID or null if not yet installed.
     */
    public function resolveModuleId(string $moduleName): ?int;

    /**
     * Allocates or asserts module ID, ensuring partition rules (system <= 999, dynamic >= 1000).
     *
     * @param string   $moduleName  Programmatic module name.
     * @param int|null $preferredId Optional specific ID if core system module.
     * @return int Resolved or allocated module ID.
     */
    public function allocateModuleId(string $moduleName, ?int $preferredId = null): int;
}
