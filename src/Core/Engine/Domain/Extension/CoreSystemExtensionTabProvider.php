<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Extension;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Provider of core platform extension tabs (Picklists, Languages, Widgets, Modules, Calendar).
 *
 * @package App\Core\Engine\Domain\Extension
 */
final readonly class CoreSystemExtensionTabProvider implements ModuleExtensionTabProviderInterface
{
    private const array SUPPORTED = [
        'system_picklists',
        'system_languages',
        'system_widgets',
        'system_profiles',
        'profiles',
        'system_modules',
        'modules',
        'calendar',
    ];

    /** {@inheritdoc} */
    public function supports(string $moduleName): bool
    {
        return in_array(strtolower($moduleName), self::SUPPORTED, true);
    }

    /** {@inheritdoc} */
    public function getTabs(string $moduleName, string $moduleType): array
    {
        return match (strtolower($moduleName)) {
            'system_profiles', 'profiles' => [
                [
                    'id'                  => 'permissions_matrix',
                    'label'               => 'Permissions & Actions',
                    'category'            => 'app',
                    'icon'                => 'bi bi-shield-lock',
                    'partial'             => 'profile/partials/profile_permissions_tab.twig',
                    'has_add'             => false,
                    'add_title'           => '',
                    'views'               => ['detail', 'edit', 'create'],
                    'available_on_create' => true,
                ],
            ],
            'system_picklists' => [
                [
                    'id'                  => 'values',
                    'label'               => 'Values',
                    'category'            => 'app',
                    'icon'                => 'bi bi-list-ul',
                    'partial'             => 'engine/partials/picklist_values_manager.twig',
                    'has_add'             => true,
                    'add_title'           => 'add_value',
                    'views'               => ['detail', 'edit', 'create'],
                    'available_on_create' => true,
                ],
            ],
            'system_languages' => [
                [
                    'id'        => 'timeline',
                    'label'     => 'Timeline',
                    'category'  => 'app',
                    'icon'      => 'bi bi-clock-history',
                    'partial'   => 'engine/partials/timeline_manager.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail'],
                ],
            ],
            'system_widgets' => [
                [
                    'id'        => 'grid_relations',
                    'label'     => 'Usage in Modules',
                    'category'  => 'app',
                    'icon'      => 'bi bi-grid-1x2-fill',
                    'partial'   => 'engine/partials/widget_grid_relations_manager.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['all'],
                ],
            ],
            'system_modules', 'modules' => [
                [
                    'id'        => 'default_views_studio',
                    'label'     => 'Default Views Configuration',
                    'category'  => 'app',
                    'icon'      => 'bi bi-sliders2-vertical',
                    'partial'   => 'engine/partials/module_default_views_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['detail', 'edit'],
                ],
            ],
            'calendar' => [
                [
                    'id'        => 'calendar_view',
                    'label'     => 'Calendar',
                    'category'  => 'app',
                    'icon'      => 'bi bi-calendar3',
                    'partial'   => 'engine/partials/calendar_extension_tab.twig',
                    'has_add'   => false,
                    'add_title' => '',
                    'views'     => ['create', 'edit'],
                ],
            ],
            default => [],
        };
    }
}
