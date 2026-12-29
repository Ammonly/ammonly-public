<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 126,
    'name'             => 'cms_companies',
    'label'            => 'Companies (B2B)',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('companies'),
    'table_alias'      => 'scmp',
    'route_url'        => '/cms/companies',
    'api_endpoint'     => '/api/v1/engine/cms_companies/list',
    'icon_class'       => 'bi bi-building',
    'description'      => 'B2B purchasing companies synchronized with Workspace',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'default_view'     => 'list',
    'has_list'         => 1,
    'has_grid'         => 1,
    'assets'           => ['disable_engine_create' => true],
];
