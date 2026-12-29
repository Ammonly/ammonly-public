<?php

declare(strict_types=1);

/**
 * System REST API Bearer authentication, canonical URLs, and trusted hostnames.
 *
 * Copy or generate via `php bin/install` into `config/settings/api.php`.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

defined('AMMONLY_APP') || (http_response_code(403) && exit('Direct script access is forbidden.'));

return [
    // 256-bit (64 hex chars) Bearer token authenticating internal sub-requests and cross-tier
    // synchronization calls processed by ApiTokenMiddleware (env override: SYSTEM_API_TOKEN).
    'system_api_token' => '',

    'domains' => [
        // Canonical external base URL without trailing slash (e.g. 'https://app.example.com';
        // env override: APP_BASE_URL). Leave '' to resolve dynamically from trusted HTTP request.
        'base_url' => '',
        // Hostnames trusted for password-reset links and Host header validation (env: ALLOWED_DOMAINS).
        'allowed' => [],
        // Optional external base URLs per tier ('panel', 'workspace', 'cms') when tiers run
        // on separate hosts/domains (env overrides: AMMONLY_PANEL_URL, AMMONLY_WORKSPACE_URL, AMMONLY_CMS_URL).
        'tiers' => [],
    ],
];
