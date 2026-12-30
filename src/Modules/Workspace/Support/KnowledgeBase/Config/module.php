<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Module Metadata: CRM Knowledge Base (#101).
 */
return [
    'id'               => 101,
    'name'             => 'knowledge_base',
    'label'            => 'Knowledge Base',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('knowledge_base'),
    'table_alias'      => 'kb',
    'primary_key'      => 'id',
    'route_url'        => '/knowledge-base',
    'api_endpoint'     => '/api/v1/engine/knowledge_base/list',
    'icon_class'       => 'bi bi-journal-bookmark',
    'description'      => 'Engineering knowledge base, troubleshooting articles, and ticket solutions',
    'tier_id'          => 3,
    'tier'             => 'workspace',
    'pack' => 'Support',
    'allowed_profiles' => ['workspace'],
    'assets' => [
        'shell_scripts' => [
            '/assets/js/cms-content-enhancer.js',
            '/assets/js/cms-toc-navigator.js',
        ],
    ],
    'access_mode'      => 'public_read',
    'has_list'         => 1,
    'has_grid'         => 1,
    'default_view'     => 'list',
];
