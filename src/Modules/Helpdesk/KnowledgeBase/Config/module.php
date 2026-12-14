<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Module Metadata: Helpdesk Knowledge Base (#2101).
 */
return [
    'id'               => 2101,
    'name'             => 'knowledge_base',
    'label'            => 'Knowledge Base',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('knowledge_base'),
    'table_alias'      => 'kb',
    'primary_key'      => 'id',
    'route_url'        => '/knowledge-base',
    'api_endpoint'     => '/api/v1/engine/knowledge_base/list',
    'icon_class'       => 'bi bi-journal-bookmark',
    'description'      => 'Public and customer portal troubleshooting articles, FAQs, and guides',
    'tier_id'          => 2,
    'tier'             => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'access_mode'      => 'public_read',
    'has_list'         => 1,
    'has_grid'         => 1,
    'default_view'     => 'list',
];
