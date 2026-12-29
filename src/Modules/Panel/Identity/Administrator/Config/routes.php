<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Identity\Administrator\Presentation\Htmx\AdministratorSecurityHistoryHtmxController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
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
