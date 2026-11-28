<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

if (!class_exists(HelpdeskAuthService::class, false)) {
    require_once __DIR__ . '/HelpdeskAuthService.php';
}

if (!class_exists('App\Modules\Tenant\Moderators\Application\Service\TenantAuthService', false)) {
    class_alias(
        HelpdeskAuthService::class,
        'App\Modules\Tenant\Moderators\Application\Service\TenantAuthService'
    );
}
