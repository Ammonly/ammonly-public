<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

if (!class_exists(Customer::class, false)) {
    require_once __DIR__ . '/Customer.php';
}

if (!class_exists('App\Modules\Tenant\Moderators\Domain\Model\Moderator', false)) {
    class_alias(Customer::class, 'App\Modules\Tenant\Moderators\Domain\Model\Moderator');
}
