<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Administrator\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Admin\Administrator\Presentation\Htmx\AdministratorSecurityHistoryHtmxController;
use App\Modules\User\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    Route::get('/htmx/administrators/{id:\d+}/auth-history')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AdministratorSecurityHistoryHtmxController::class, 'authHistoryPartial']),

    Route::get('/htmx/administrators/{id:\d+}/password-changes')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AdministratorSecurityHistoryHtmxController::class, 'passwordChangesPartial']),

    Route::get('/htmx/administrators/{id:\d+}/password-resets')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AdministratorSecurityHistoryHtmxController::class, 'passwordResetsPartial']),

    Route::get('/htmx/administrators/{id:\d+}/login-map')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AdministratorSecurityHistoryHtmxController::class, 'loginMapPartial']),
];
