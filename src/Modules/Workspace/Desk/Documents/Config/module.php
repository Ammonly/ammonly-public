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
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('documents'),
    'table_alias' => 'doc',
    'route_url' => '/documents',
    'api_endpoint' => '/api/v1/engine/documents/list',
    'icon_class' => $icon,
    'description' => 'Documents, files, notes, and attachment versioning management module',
    'tier' => 'workspace',
    'pack' => 'Desk',
    'allowed_profiles' => ['workspace'],
    'assets' => [
        'include_on_control_plane' => true,
        'shell_scripts'            => [
            '/assets/engine/documents/document-utils.js',
            '/assets/engine/documents/document-bulk-dropzone.js',
            '/assets/engine/documents/document-versions.js',
            '/assets/engine/documents/document-dropzone.js',
        ],
    ],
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
