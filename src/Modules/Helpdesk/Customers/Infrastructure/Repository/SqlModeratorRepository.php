<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Helpdesk\Customers\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

if (!class_exists(SqlCustomerRepository::class, false)) {
    require_once __DIR__ . '/SqlCustomerRepository.php';
}

if (!class_exists('App\Modules\Tenant\Moderators\Infrastructure\Repository\SqlModeratorRepository', false)) {
    class_alias(
        SqlCustomerRepository::class,
        'App\Modules\Tenant\Moderators\Infrastructure\Repository\SqlModeratorRepository'
    );
}
