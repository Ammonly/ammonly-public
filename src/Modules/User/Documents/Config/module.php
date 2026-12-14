<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

$icon = 'bi bi-file-earmark-text';

return [
    'id' => 79,
    'name' => 'documents',
    'label' => 'Documents',
    'type' => 'crud',
    'archetype' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('crm')->moduleTable('documents'),
    'table_alias' => 'doc',
    'route_url' => '/documents',
    'api_endpoint' => '/api/v1/engine/documents/list',
    'icon_class' => $icon,
    'description' => 'Documents, files, notes, and attachment versioning management module',
    'tier' => 'crm',
    'allowed_profiles' => array(0 => 'crm'),
    'prefix' => array (
      'code' => 'DOC',
      'field_key' => 'document_name',
      'pattern' => 'DOC-{NUMBER}',
      'leading_zeros' => 5,
    ),
    'menu' => [
        'parent' => 'virtual_desk',
        'parent_label' => 'Virtual Desk',
        'parent_icon' => 'bi bi-laptop',
        'sort_order' => 20,
        'label' => 'Documents',
        'icon' => $icon,
    ],
    'filters' => array (
      0 =>
      array (
        'name' => 'all',
        'label' => 'All Documents',
        'icon_class' => $icon,
        'visible_fields' =>
        array (
          0 => 'document_name',
          1 => 'document_type',
          2 => 'document_status',
          3 => 'current_version',
          4 => 'expiry_date',
          5 => 'extension',
          6 => 'owner',
          7 => 'special_access',
        ),
        'default_sort' => 'document_name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 1,
      ),
      1 =>
      array (
        'name' => 'my_documents',
        'label' => 'My Documents',
        'icon_class' => 'bi bi-person-badge',
        'visible_fields' =>
        array (
          0 => 'document_name',
          1 => 'document_type',
          2 => 'document_status',
          3 => 'current_version',
          4 => 'expiry_date',
          5 => 'extension',
          6 => 'special_access',
        ),
        'default_sort' => 'document_name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'owner',
            'operator' => 'equals',
            'value' => '@current_user',
          ),
        ),
      ),
      2 =>
      array (
        'name' => 'drafts',
        'label' => 'Drafts',
        'icon_class' => 'bi bi-pencil-square',
        'visible_fields' =>
        array (
          0 => 'document_name',
          1 => 'document_type',
          2 => 'current_version',
          3 => 'expiry_date',
          4 => 'extension',
          5 => 'owner',
          6 => 'special_access',
        ),
        'default_sort' => 'document_name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'document_status',
            'operator' => 'equals',
            'value' => 'draft',
          ),
        ),
      ),
      3 =>
      array (
        'name' => 'accepted',
        'label' => 'Accepted',
        'icon_class' => 'bi bi-check2-all',
        'visible_fields' =>
        array (
          0 => 'document_name',
          1 => 'document_type',
          2 => 'current_version',
          3 => 'expiry_date',
          4 => 'extension',
          5 => 'owner',
          6 => 'special_access',
        ),
        'default_sort' => 'document_name',
        'default_order' => 'ASC',
        'per_page' => 15,
        'is_default' => 0,
        'conditions' =>
        array (
          0 =>
          array (
            'field' => 'document_status',
            'operator' => 'equals',
            'value' => 'accepted',
          ),
        ),
      ),
    ),
    'dependencies' => array (
    ),
    'permissions' => array (
      'access' => 'Access documents module',
      'create' => 'Create new document',
      'edit' => 'Edit document',
      'delete' => 'Delete document',
    ),
    'settings' => array (
      'documents_allowed_extensions' => 'pdf,doc,docx,xls,xlsx,ppt,pptx,odt,ods,odp,rtf,' .
          'txt,csv,json,xml,zip,7z,tar,gz,png,jpg,jpeg,webp,svg,gif',
      'documents_allow_other_extensions' => '0',
      'documents_max_file_size_mb' => '50',
    ),
    'cron' => array (
    ),
];
