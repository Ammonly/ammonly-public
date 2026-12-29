<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 127,
    'name'             => 'cms_contacts',
    'label'            => 'Contacts (B2C)',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('contacts'),
    'table_alias'      => 'scnt',
    'route_url'        => '/cms/contacts',
    'api_endpoint'     => '/api/v1/engine/cms_contacts/list',
    'icon_class'       => 'bi bi-person-vcard',
    'description'      => 'B2C private customers synchronized with Workspace',
    'tier'             => 'cms',
    'pack'             => 'Ecommerce',
    'allowed_profiles' => ['cms'],
    'default_view'     => 'list',
    'has_list'         => 1,
    'has_grid'         => 1,
    'assets'           => ['disable_engine_create' => true],
];
