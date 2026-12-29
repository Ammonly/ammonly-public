<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'name' => 'browser_extension',
    'label' => 'Browser Extension',
    'type' => 'dynamic',
    'tier' => 'workspace',
    'pack' => 'Directory',
    'schema_only' => true,
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')
        ->moduleSubTable('browser_extension_pairings'),
    'table_alias' => 'bext',
    'route_url' => '/browser-extension',
    'api_endpoint' => '/api/v1/browser-extension/status',
    'icon_class' => 'bi bi-puzzle',
    'description' => 'Paired browser extension lead/contact clipper and OCR enrichment subsystem',
    'allowed_profiles' => ['workspace'],
    'has_list' => 0,
    'has_grid' => 0,
];
