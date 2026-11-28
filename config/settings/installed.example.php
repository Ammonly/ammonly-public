<?php

declare(strict_types=1);

/**
 * Installation lock and initialized tier metadata.
 *
 * Generated automatically by `php bin/install` into `config/settings/installed.php`.
 *
 * @license For full copyright and license information, please see the LICENSE.md file.
 */

defined('AMMONLY_APP') || (http_response_code(403) && exit('Direct script access is forbidden.'));

return [
    // Master installation lock: true unlocks HTTP routing and blocks accidental bin/install re-runs.
    'installed' => false,
    // Primary architectural tier served by this node ('panel', 'helpdesk', 'crm', or 'shop').
    'profile' => 'panel',
    // All architectural tiers initialized within this application directory.
    'installed_tiers' => [],
    // ISO-8601 timestamp when the installation completed.
    'installed_at' => '',
];
