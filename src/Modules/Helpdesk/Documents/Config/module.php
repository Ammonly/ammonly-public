<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 2079,
    'name' => 'documents',
    'label' => 'Documents',
    'type' => 'crud',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('helpdesk')->moduleTable('documents'),
    'table_alias' => 'doc',
    'route_url' => '/documents',
    'api_endpoint' => '/api/v1/engine/documents/list',
    'icon_class' => 'bi bi-file-earmark-text',
    'description' => 'Customer service documentation, SLA terms, protocols, and attachments for Helpdesk',
    'tier_id' => 2,
    'tier' => 'helpdesk',
    'allowed_profiles' => ['helpdesk'],
    'has_list' => 1,
    'has_grid' => 1,
    'default_view' => 'list',
];
