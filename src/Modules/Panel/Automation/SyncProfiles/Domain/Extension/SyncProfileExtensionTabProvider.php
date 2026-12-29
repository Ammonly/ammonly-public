<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\SyncProfiles\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Extension\ModuleExtensionTabProviderInterface;

/**
 * Extension Tab Provider for Sync Profiles Configuration Manager Widget.
 *
 * Injects the dedicated 8/12 visual sync profile manager into detail and edit views.
 *
 * @package App\Modules\Panel\Automation\SyncProfiles\Domain\Extension
 */
final readonly class SyncProfileExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return strtolower($moduleName) === 'sync_profiles';
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        return [
            [
                'id'        => 'sync_profile_monitor',
                'label'     => 'Monitor synchronizacji',
                'category'  => 'app',
                'icon'      => 'bi bi-activity',
                'partial'   => 'modules/sync_profiles/partials/sync_profile_tab.twig',
                'has_add'   => false,
                'add_title' => '',
                'views'     => ['detail'],
            ],
        ];
    }
}
