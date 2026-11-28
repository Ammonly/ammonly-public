<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Service\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Interface contract for resolving the active system architectural tier and table prefix.
 *
 * @package App\Core\Tier\Application\Service\Contract
 */
interface TierPrefixResolverInterface
{
    /**
     * Resolves the current active application tier.
     *
     * @param string|null $context Optional path, module name, or profile identifier.
     * @return AppTier Current active tier.
     */
    public function resolveTier(?string $context = null): AppTier;

    /**
     * Resolves the global table prefix for the active context.
     *
     * @param string|null $context Optional path, module name, or profile identifier.
     * @return string Two-character prefix with trailing underscore ('p_', 'h_', 'c_', or 's_').
     */
    public function resolvePrefix(?string $context = null): string;

    /**
     * Formats a table name with the resolved global prefix for the given tier.
     *
     * @param string $tableName Suffix table name (e.g. 'mod_users_records', 'core_menu_records').
     * @param string|null $context Optional tier or path context.
     * @return string Fully qualified table name with active prefix.
     */
    public function table(string $tableName, ?string $context = null): string;

    /**
     * Resolves dedicated tier specifically bound to a module, or null if universal/shared.
     *
     * @param string $moduleName Machine name or database table of the module.
     * @return AppTier|null Assigned tier or null if cross-tier / shared.
     */
    public function findModuleTier(string $moduleName): ?AppTier;

    /**
     * Resolves the primary users table for the given tier context.
     *
     * @param string|null $context Optional tier or path context.
     * @return string Dedicated users table name (p_mod_users_records,
     *                h_mod_users_records, c_mod_users_records, s_mod_users_records).
     */
    public function usersTable(?string $context = null): string;
}
