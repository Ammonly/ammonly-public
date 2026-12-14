<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-file-earmark-check';

return [
    'id' => 51,
    'name' => 'contracts',
    'label' => 'Contracts',
    'type' => 'crud',
    'archetype' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('contracts'),
    'table_alias' => 'ctr',
    'route_url' => '/contracts',
    'api_endpoint' => '/api/v1/engine/contracts/list',
    'icon_class' => $icon,
    'description' => 'Service contract, flat-rate package, and SLA management module',
    'tier' => 'crm',
    'allowed_profiles' => array(0 => 'crm'),
    'prefix' => array (
      'code' => 'SLA',
      'field_key' => 'contract_no',
      'pattern' => 'SLA/{YYYY}/{NR}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'sales',
        'parent_label' => 'Sales',
        'parent_icon' => 'bi bi-graph-up',
        'sort_order' => 30,
        'label' => 'Contracts',
        'icon' => $icon,
    ],
    'sections' => array (
      0 =>
      array (
        'key' => 'basic',
        'label' => 'Basic',
        'icon' => 'bi bi-info-circle',
      ),
      1 =>
      array (
        'key' => 'dates',
        'label' => 'Validity & Dates',
        'icon' => 'bi bi-calendar-range',
      ),
      2 =>
      array (
        'key' => 'sla_terms',
        'label' => 'SLA Terms',
        'icon' => 'bi bi-shield-check',
      ),
      3 =>
      array (
        'key' => 'budget_finance',
        'label' => 'Finance & Billing',
        'icon' => 'bi bi-cash-coin',
      ),
      4 =>
      array (
        'key' => 'scope',
        'label' => 'Scope & Exclusions',
        'icon' => 'bi bi-card-checklist',
      ),
      5 =>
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
        'label' => 'All Contracts',
        'icon_class' => 'bi bi-file-earmark-text',
        'visible_fields' =>
        array (
          0 => 'contract_name',
          1 => 'contract_no',
          2 => 'company_id',
          3 => 'contract_type',
          4 => 'contract_status',
          5 => 'sla_level',
          6 => 'start_date',
          7 => 'end_date',
          8 => 'owner',
          9 => 'special_access',
        ),
        'default_sort' => 'contract_name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 1,
      ),
      1 =>
      array (
        'name' => 'active',
        'label' => 'Active Contracts',
        'icon_class' => $icon,
        'visible_fields' =>
        array (
          0 => 'contract_name',
          1 => 'contract_no',
          2 => 'company_id',
          3 => 'contract_type',
          4 => 'sla_level',
          5 => 'start_date',
          6 => 'end_date',
          7 => 'owner',
          8 => 'special_access',
        ),
        'default_sort' => 'contract_name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'contract_status',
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
          1 => 'contract_name',
          2 => 'contract_no',
          3 => 'company_id',
          4 => 'contract_status',
          5 => 'start_date',
          6 => 'end_date',
          7 => 'special_access',
        ),
        'default_sort' => 'contract_name',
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
          1 => 'contract_name',
          2 => 'contract_no',
          3 => 'company_id',
          4 => 'contract_status',
          5 => 'start_date',
          6 => 'end_date',
          7 => 'special_access',
        ),
        'default_sort' => 'contract_name',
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
      0 => 'companies',
    ),
    'permissions' => array (
      'access' => 'Access contracts module',
      'create' => 'Create new contract',
      'edit' => 'Edit existing contract',
      'delete' => 'Delete contract',
    ),
    'settings' => array (
    ),
    'cron' => array (
    ),
];
