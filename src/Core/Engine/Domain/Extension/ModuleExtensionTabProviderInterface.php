<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Interface for domain module extension tab providers.
 *
 * Implements Open-Closed Principle (OCP) by allowing each domain module
 * to provide its custom detail view extension tabs (Gantt, Documents, Maps, etc.)
 * without modifying the core engine catalog.
 *
 * @package App\Core\Engine\Domain\Extension
 */
interface ModuleExtensionTabProviderInterface
{
    /**
     * Determines whether this provider supplies tabs for the given module.
     *
     * @param string $moduleName Machine name of the module.
     * @return bool True if provider supports the module, false otherwise.
     */
    public function supports(string $moduleName): bool;

    /**
     * Returns the list of extension tab definitions for the module.
     *
     * @param string $moduleName Machine name of the module.
     * @param string $moduleType Module type (crud, dynamic, etc.).
     * @return list<array<string, mixed>> List of tab definition arrays.
     */
    public function getTabs(string $moduleName, string $moduleType): array;
}
