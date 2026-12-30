<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 137,
    'name'             => 'cms_returns',
    'label'            => 'Consumer Returns',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'is_active'        => 0,
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('returns'),
    'table_alias'      => 'sret',
    'route_url'        => '/cms/account/returns',
    'api_endpoint'     => '/api/v1/cms/returns',
    'icon_class'       => 'bi bi-arrow-return-left',
    'description'      => 'CMS consumer returns mirror synchronized with Workspace (disabled for CMS self-service)',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'has_list'         => 0,
    'has_grid'         => 0,
];
