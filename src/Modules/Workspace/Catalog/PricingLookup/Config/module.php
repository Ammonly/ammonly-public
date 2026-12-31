<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Catalog\PricingLookup\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id' => 1052,
    'name' => 'pricing_lookup',
    'label' => 'Pricing Lookup',
    'type' => 'dynamic',
    'version' => '1.0.0',
    'table_name' => \App\Core\Tier\Domain\Model\AppTier::from('workspace')->moduleTable('tax_rates'),
    'table_alias' => 'taxr',
    'route_url' => '/settings/taxes',
    'api_endpoint' => '/api/v1/user/pricing/taxes',
    'icon_class' => 'bi bi-calculator',
    'description' => 'Read-only pricing lookup for active taxes and discounts in user tier',
    'tier' => 'workspace',
    'pack' => 'Catalog',
    'allowed_profiles' => ['workspace'],
    'default_view' => 'list',
    'has_list' => 0,
    'has_grid' => 0,
    'dependencies' => [],
    'permissions' => [
        'access' => 'Access pricing lookup API',
    ],
    'settings' => [],
    'cron' => [],
];
