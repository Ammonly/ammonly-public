<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

return [
    'id'               => 146,
    'name'             => 'cms_forms',
    'label'            => 'CMS Forms',
    'type'             => 'crud',
    'version'          => '1.0.0',
    'table_name'       => \App\Core\Tier\Domain\Model\AppTier::from('cms')->moduleTable('form_submissions'),
    'table_alias'      => 'sfrm',
    'route_url'        => '/cms/newsletter/unsubscribe',
    'api_endpoint'     => '/api/v1/engine/cms_forms/list',
    'icon_class'       => 'bi bi-ui-checks-grid',
    'description'      => 'CMS form submissions, GDPR consent snapshots, DOI tokens, and conversion counters',
    'tier'             => 'cms',
    'pack'             => 'Start',
    'system_key'       => 'cms.cms_forms',
    'allowed_profiles' => ['panel', 'cms'],
    'has_list'         => 0,
    'has_grid'         => 0,
    'dependencies'     => [],
    'permissions'      => [
        'access' => 'Access CMS form submissions',
        'create' => 'Create CMS form submission',
        'edit'   => 'Edit CMS form submission',
        'delete' => 'Delete CMS form submission',
    ],
    'settings'         => [],
    'cron'             => [],
];
