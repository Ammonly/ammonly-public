<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-people';

return [
    'id' => 40,
    'name' => 'partners',
    'label' => 'Partners',
    'type' => 'crud',
    'archetype' => 'crud',
    'reference' => 'companies',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('partners'),
    'table_alias' => 'ptn',
    'route_url' => '/partners',
    'api_endpoint' => '/api/v1/engine/partners/list',
    'icon_class' => $icon,
    'description' => 'Business partners and cooperation management module',
    'tier' => 'crm',
    'allowed_profiles' => array(0 => 'crm'),
    'prefix' => array (
      'code' => 'PTN',
      'field_key' => 'name',
      'pattern' => 'PTN/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'crm',
        'parent_label' => 'CRM',
        'parent_icon' => $icon,
        'sort_order' => 30,
        'label' => 'Partners',
        'icon' => $icon,
    ],
    'sections' => array (
      0 =>
      array (
        'key' => 'basic',
        'label' => 'Basic',
        'icon' => $icon,
      ),
      1 =>
      array (
        'key' => 'contact_info',
        'label' => 'Contact Details',
        'icon' => 'bi bi-telephone',
      ),
      2 =>
      array (
        'key' => 'address_info',
        'label' => 'Address Details',
        'icon' => 'bi bi-geo-alt',
      ),
      3 =>
      array (
        'key' => 'description',
        'label' => 'Description',
        'icon' => 'bi bi-card-text',
      ),
      4 =>
      array (
        'key' => 'system',
        'label' => 'System',
        'icon' => 'bi bi-gear',
      ),
    ),
    'filters' => array (
      0 =>
      array (
        'name' => 'all',
        'label' => 'All',
        'icon_class' => 'bi bi-briefcase',
        'visible_fields' =>
        array (
          0 => 'name',
          1 => 'tax_identifier',
          2 => 'status',
          3 => 'email',
          4 => 'phone',
          5 => 'address_full',
          6 => 'special_access',
        ),
        'default_sort' => 'name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 1,
      ),
      1 =>
      array (
        'name' => 'active',
        'label' => 'Active',
        'icon_class' => 'bi bi-briefcase-fill',
        'visible_fields' =>
        array (
          0 => 'name',
          1 => 'tax_identifier',
          2 => 'status',
          3 => 'email',
          4 => 'phone',
          5 => 'address_full',
          6 => 'special_access',
        ),
        'default_sort' => 'name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'status',
            'operator' => 'equals',
            'value' => 'active',
          ),
        ),
      ),
      2 =>
      array (
        'name' => 'favorites',
        'label' => 'My Favorites',
        'icon_class' => 'bi bi-star-fill text-warning',
        'visible_fields' =>
        array (
          0 => 'is_favorite',
          1 => 'name',
          2 => 'tax_identifier',
          3 => 'status',
          4 => 'email',
          5 => 'phone',
          6 => 'address_full',
          7 => 'special_access',
        ),
        'default_sort' => 'name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'is_favorite',
            'operator' => 'equals',
            'value' => '1',
          ),
        ),
      ),
      3 =>
      array (
        'name' => 'pinned',
        'label' => 'Pinned',
        'icon_class' => 'bi bi-pin-angle-fill text-primary',
        'visible_fields' =>
        array (
          0 => 'is_pinned',
          1 => 'name',
          2 => 'tax_identifier',
          3 => 'status',
          4 => 'email',
          5 => 'phone',
          6 => 'address_full',
          7 => 'special_access',
        ),
        'default_sort' => 'name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'is_pinned',
            'operator' => 'equals',
            'value' => '1',
          ),
        ),
      ),
    ),
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access partners module',
      'create' => 'Create new partner',
      'edit' => 'Edit existing partner',
      'delete' => 'Delete partner',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
