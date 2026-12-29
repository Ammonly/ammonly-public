<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 139,
    'name'             => 'cms_quotes',
    'label'            => 'B2B RFQ Quotes',
    'type'             => 'dynamic',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('quotes'),
    'table_alias'      => 'srfq',
    'route_url'        => '/cms/account/quotes',
    'api_endpoint'     => '/api/v1/cms/b2b/rfq',
    'icon_class'       => 'bi bi-file-earmark-spreadsheet',
    'description'      => 'CMS B2B Request-for-Quote commercial offers',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'has_list'         => 0,
    'has_grid'         => 0,
];
