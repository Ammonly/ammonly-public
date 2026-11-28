<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for cascading resolution of module files across local overrides and reference modules.
 */
interface ModuleFileResolverInterface
{
    /**
     * Resolves absolute path to a file by cascading:
     * 1. Local module directory: src/Modules/{Context}/{ModuleName}/{relativePath}
     * 2. Declared reference module: src/Modules/{Context}/{ReferenceModule}/{relativePath}
     *
     * @param string $moduleName Target module name.
     * @param string $relativePath Relative file path within module.
     * @return string|null Absolute file path or null if not found.
     */
    public function resolveFile(string $moduleName, string $relativePath): ?string;

    /**
     * Checks whether the local module defines an explicit override for the given relative path.
     */
    public function hasLocalOverride(string $moduleName, string $relativePath): bool;

    /**
     * Resolves all available SQL migration/dataset files for a module, merging reference baselines.
     *
     * @param string $moduleName Target module name.
     * @return array<string, string> Map of SQL categories (schema, sections, fields, etc.) to absolute paths.
     */
    public function resolveSqlFiles(string $moduleName): array;

    /**
     * Returns the base directory of the specified module.
     */
    public function getModuleDir(string $moduleName): ?string;
}
