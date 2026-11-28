<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Domain\Exception;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

if (!class_exists(CustomerNotFoundException::class, false)) {
    require_once __DIR__ . '/CustomerNotFoundException.php';
}

if (!class_exists('App\Modules\Tenant\Moderators\Domain\Exception\ModeratorNotFoundException', false)) {
    class_alias(
        CustomerNotFoundException::class,
        'App\Modules\Tenant\Moderators\Domain\Exception\ModeratorNotFoundException'
    );
}
