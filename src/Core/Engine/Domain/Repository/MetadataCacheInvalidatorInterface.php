<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Metadata Cache Invalidator Interface.
 *
 * Defines explicit contract for invalidating schema, field, relation,
 * and picklist cache entries in persistent or memory cache tiers.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface MetadataCacheInvalidatorInterface
{
    /**
     * Invalidates cached metadata for a specific module by name and optionally its ID.
     *
     * @param string   $moduleName Machine-readable module name.
     * @param int|null $moduleId   Optional primary key ID of the module.
     */
    public function invalidateModule(string $moduleName, ?int $moduleId = null): void;

    /**
     * Flushes all cached metadata across all modules and global dictionaries.
     */
    public function invalidateAll(): void;

    /**
     * Invalidates cached picklist options for a specific module or all picklists.
     *
     * @param int|null $moduleId Optional module ID.
     */
    public function invalidatePicklists(?int $moduleId = null): void;

    /**
     * Invalidates cached filters for a specific module, filter ID, and optionally actor user ID.
     *
     * @param int      $moduleId Module primary key ID.
     * @param int|null $filterId Optional filter primary key ID.
     * @param int|null $userId   Optional user ID for personal filter column overrides.
     */
    public function invalidateFilters(int $moduleId, ?int $filterId = null, ?int $userId = null): void;
}
