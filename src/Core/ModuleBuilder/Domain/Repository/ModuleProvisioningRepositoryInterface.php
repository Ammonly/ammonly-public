<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\ModuleBuilder\Domain\Model\ModuleBasicInfoDto;

/**
 * Persistence contract for module administrative permissions, DDL grants, navigation menus, and metadata cleanup.
 */
interface ModuleProvisioningRepositoryInterface
{
    public function grantInitialPermissions(int $moduleId, string $moduleName, int $tierId): void;

    public function grantTableDmlToTierUser(string $tableName, string $tierUser): void;

    public function registerNavigationMenuItem(ModuleBasicInfoDto $basic, int $userId): void;

    public function deleteModuleMetadata(int $moduleId, string $routeUrl, ?string $tableName = null): void;
}
