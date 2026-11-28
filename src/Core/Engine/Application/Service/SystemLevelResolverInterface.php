<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;

/**
 * System Level Resolver Interface.
 *
 * Provides resolution of multi-tier system levels (admin, user, helpdesk, shop)
 * for level-scoped modules (logs_auth, logs_sessions, logs_audit_*).
 *
 * @package App\Core\Engine\Application\Service
 */
interface SystemLevelResolverInterface
{
    /**
     * Checks whether the given module is scoped by system level.
     *
     * @param string $moduleName Module machine name.
     * @return bool True if module supports level filtering.
     */
    public function isLevelScopedModule(string $moduleName): bool;

    /**
     * Resolves the database table prefix for the specified level.
     *
     * @param string $level System level key ('admin', 'user', 'helpdesk', etc.).
     * @return string Database table prefix (e.g. 'p_', 'h_', 'c_', 's_').
     */
    public function resolvePrefix(string $level): string;

    /**
     * Resolves the physical table name for a module according to the selected level.
     *
     * @param ModuleMetadata $module Module metadata.
     * @param string         $level  System level key.
     * @return string Physical database table name.
     */
    public function resolveTableName(ModuleMetadata $module, string $level): string;

    /**
     * Adapts module fields for the target level (e.g. adjusts user_id relation table).
     *
     * @param array<int, FieldMetadata> $fields Original field metadata list.
     * @param string                    $level  System level key.
     * @return array<int, FieldMetadata> Adapted field metadata list.
     */
    public function adaptFieldsForLevel(array $fields, string $level): array;

    /**
     * Returns the list of available system levels registered in the picklist.
     *
     * @return list<array{value: string, label: string, color: ?string, icon: ?string}>
     */
    public function getAvailableLevels(): array;
}
