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
    'pack' => 'System',
    'allowed_profiles' => ['panel'],
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('panel')->coreTable('record_view_records'),
    'table_alias'      => 'rvw',
    'route_url'        => '/system/record-views',
    'api_endpoint'     => '/api/v1/engine/system_record_views/list',
    'icon_class'       => $recordViewIcon,
    'description'      => 'Declarative and custom workspace views for single-record detail pages',
    'permissions' => [
        'access' => 'Access system_record_views module',
        'create' => 'Create system_record_views record',
        'edit'   => 'Edit system_record_views record',
        'delete' => 'Delete system_record_views record',
    ],
];
