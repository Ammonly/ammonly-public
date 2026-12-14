<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$recordViewIcon = 'bi bi-columns-gap';

return [
    'id'               => 1083,
    'name'             => 'system_record_views',
    'is_configuration' => true,
    'label'            => 'Record Views',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'tier'             => 'panel',
    'allowed_profiles' => ['panel'],
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('record_view_records'),
    'table_alias'      => 'rvw',
    'route_url'        => '/system/record-views',
    'api_endpoint'     => '/api/v1/engine/system_record_views/list',
    'icon_class'       => $recordViewIcon,
    'description'      => 'Declarative and custom workspace views for single-record detail pages',
    'fields'           => [
        'id' => [
            'label'       => 'ID',
            'uitype'      => 2001,
            'is_system'   => true,
            'is_readonly' => true,
            'sort_order'  => 10,
        ],
        'view_code' => [
            'label'        => 'View Code',
            'uitype'       => 1001,
            'is_mandatory' => true,
            'is_unique'    => true,
            'sort_order'   => 20,
        ],
        'target_module' => [
            'label'        => 'Target Module',
            'uitype'       => 7003,
            'is_mandatory' => true,
            'relation'     => [
                'module' => 'system_modules',
                'table'  => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('module_records'),
                'key'    => 'name',
                'label'  => 'label',
            ],
            'sort_order'   => 30,
        ],
        'slug' => [
            'label'        => 'Slug',
            'uitype'       => 1001,
            'is_mandatory' => true,
            'sort_order'   => 40,
        ],
        'label' => [
            'label'        => 'Label',
            'uitype'       => 1001,
            'is_mandatory' => true,
            'sort_order'   => 50,
        ],
        'icon_class' => [
            'label'         => 'Icon',
            'uitype'        => 6002,
            'default_value' => $recordViewIcon,
            'sort_order'    => 60,
        ],
        'view_kind' => [
            'label'         => 'View Kind',
            'uitype'        => 6001,
            'is_mandatory'  => true,
            'picklist_id'   => 169,
            'default_value' => 'preset',
            'sort_order'    => 70,
        ],
        'provider_key' => [
            'label'       => 'Workspace Provider Key',
            'uitype'      => 1001,
            'placeholder' => 'workflow_configuration',
            'sort_order'  => 80,
        ],
        'template_path' => [
            'label'       => 'Custom Template Path',
            'uitype'      => 1001,
            'placeholder' => 'record_views/custom_workspace.html.twig',
            'sort_order'  => 85,
        ],
        'required_action' => [
            'label'      => 'Required Action (CBAC)',
            'uitype'     => 1001,
            'sort_order' => 90,
        ],
        'is_default' => [
            'label'         => 'Default View',
            'uitype'        => 5001,
            'default_value' => 0,
            'sort_order'    => 100,
        ],
        'sort_order' => [
            'label'         => 'Sort Order',
            'uitype'        => 2001,
            'default_value' => 10,
            'sort_order'    => 120,
        ],
        'config_json' => [
            'label'      => 'Preset Configuration (JSON)',
            'uitype'     => 8002,
            'sort_order' => 130,
        ],
        'visibility_conditions' => [
            'label'      => 'Visibility Conditions (JSON)',
            'uitype'     => 8002,
            'sort_order' => 140,
        ],
        'description' => [
            'label'      => 'Description',
            'uitype'     => 1002,
            'sort_order' => 150,
        ],
        'special_access' => [
            'label'         => 'Lifecycle Status',
            'uitype'        => 6010,
            'picklist_id'   => 80,
            'default_value' => 1,
            'is_system'     => true,
            'sort_order'    => 960,
        ],
    ],
    'actions' => [
        'access' => 'Access system_record_views module',
        'create' => 'Create system_record_views record',
        'edit'   => 'Edit system_record_views record',
        'delete' => 'Delete system_record_views record',
    ],
];
