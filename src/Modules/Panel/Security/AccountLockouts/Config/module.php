<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Security Account Lockouts CRUD + Monitoring Module Manifest (#270).
 *
 * Uses CrudModuleManifest format (without inline archetype fields) so multi-module
 * SQL files in src/Modules/Security/Infrastructure/Sql/ remain preserved across all 4 tiers.
 */
return [
    'id'               => 270,
    'name'             => 'account_lockouts',
    'is_configuration' => true,
    'label'            => 'Account Lockouts',
    'type'             => 'crud',
    'tier'             => 'panel',
    'pack' => 'Security',
    'version'          => '1.1.0',
    'icon_class'       => 'bi bi-shield-lock',
    'route_url'        => '/security/lockouts',
    'api_endpoint'     => '/api/v1/engine/account_lockouts/list',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('panel')->sysTable('account_lockouts'),
    'table_alias'      => 'lck',
    'default_view'     => 'list',
    'has_list'         => true,
    'has_grid'         => true,
    'has_calendar'     => false,
    'has_kanban'       => false,
    'has_tree'         => false,
    'allowed_profiles' => ['panel'],
    'description'      => 'Adaptive account lockout incidents, manual locks, and security monitoring dashboard',
    'menu'             => [
        'parent' => 'security',
        'label'  => 'Account Lockouts',
        'route'  => '/security/lockouts',
        'icon'   => 'bi bi-shield-lock',
        'order'  => 20,
    ],
    'actions'          => [
        [
            'name'                  => 'unlock_lockout',
            'label'                 => 'Unlock Account',
            'category'              => 'record_detail',
            'target_type'           => 'single',
            'handler_key'           => 'engine-action-unlock-lockout',
            'icon_class'            => 'bi bi-unlock-fill',
            'button_class'          => 'dropdown-item text-success',
            'confirmation_required' => 1,
            'confirmation_message'  => 'Are you sure you want to unlock this account and clear the active lockout?',
            'sort_order'            => 10,
            'is_active'             => 1,
            'is_system'             => 1,
        ],
        [
            'name'                  => 'bulk_unlock_lockouts',
            'label'                 => 'Unlock Selected',
            'category'              => 'grid_bulk',
            'target_type'           => 'bulk',
            'handler_key'           => 'engine-bulk-unlock-lockouts',
            'icon_class'            => 'bi bi-unlock-fill',
            'button_class'          => 'btn-outline-success',
            'confirmation_required' => 1,
            'confirmation_message'  => 'Are you sure you want to unlock all selected account lockouts?',
            'sort_order'            => 15,
            'is_active'             => 1,
            'is_system'             => 1,
        ],
    ],
    'widgets'          => [
        ['widget' => 'lockout_security_kpi_summary', 'x' => 0, 'y' => 0, 'w' => 12, 'h' => 3],
        ['widget' => 'lockout_incidents_timeline_chart', 'x' => 0, 'y' => 3, 'w' => 6, 'h' => 5],
        ['widget' => 'lockout_status_breakdown_chart', 'x' => 6, 'y' => 3, 'w' => 6, 'h' => 5],
        ['widget' => 'lockout_active_threats_list', 'x' => 0, 'y' => 8, 'w' => 12, 'h' => 5],
    ],
];
