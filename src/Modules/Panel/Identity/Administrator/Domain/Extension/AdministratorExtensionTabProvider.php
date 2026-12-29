<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;
use App\Core\Engine\Domain\Model\Support\AdministratorExtensionTabsBuilder;

/**
 * Extension Tab Provider for Administrator module.
 *
 * @package App\Modules\Panel\Identity\Administrator\Domain\Extension
 */
final readonly class AdministratorExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return in_array(strtolower($moduleName), ['users', 'system_users'], true);
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        $tabs = [];
        AdministratorExtensionTabsBuilder::appendTabs($tabs);
        return $tabs;
    }
}
