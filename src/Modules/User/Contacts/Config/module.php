<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'contacts',
    'label' => 'Contacts',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('contacts'),
    'table_alias' => 'cnt',
    'route_url' => '/contacts',
    'api_endpoint' => '/api/v1/engine/contacts/list',
    'icon_class' => 'bi bi-person-vcard',
    'description' => 'Contact and person data management module',
    'tier' => 'crm',
    'allowed_profiles' => array(0 => 'crm'),
    'has_cards' => 1,
    'cards_config' => [
        'avatar_field' => null,
        'title_fields' => ['first_name', 'last_name'],
        'subtitle_field' => 'job_title',
        'badge_field' => 'helpdesk_role',
        'body_fields' => ['organizations', 'email', 'phone', 'address_city', 'tags', 'owner'],
        'density' => 'standard',
    ],
    'prefix' => array (
      'code' => 'CON',
      'field_key' => 'formatted_name',
      'pattern' => 'CON/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'crm',
        'parent_label' => 'CRM',
        'parent_icon' => 'bi bi-people',
        'sort_order' => 20,
        'label' => 'Contacts',
        'icon' => 'bi bi-person-vcard',
    ],
    'dependencies' => array (
      0 => 'companies',
    ),
    'permissions' => array (
      'access' => 'Access contacts module',
      'create' => 'Create new contact',
      'edit' => 'Edit existing contact',
      'delete' => 'Delete contact',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
