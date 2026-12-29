<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 138,
    'name'             => 'cms_complaints',
    'label'            => 'RMA Complaints',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('complaints'),
    'table_alias'      => 'srma',
    'route_url'        => '/cms/account/complaints',
    'api_endpoint'     => '/api/v1/cms/complaints',
    'icon_class'       => 'bi bi-wrench-adjustable',
    'description'      => 'CMS RMA product defect and warranty complaints',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'has_list'         => 0,
    'has_grid'         => 0,
];
