<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Security\AccountLockouts\Presentation\Api\AccountLockoutsApiController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Htmx\AccountLockoutsHtmxController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Web\AccountLockoutsWebController;
use App\Modules\Panel\Security\AccountLockouts\Presentation\Web\AccountSelfUnlockController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    // Guest Self-Service Account Unlock (GET renders confirmation without consuming token; POST consumes token)
    Route::get('/unlock-account')
        ->action([AccountSelfUnlockController::class, 'confirmForm']),

    Route::post('/unlock-account')
        ->action([AccountSelfUnlockController::class, 'submitUnlock']),

    // Web Lockouts Management
    Route::get('/security/lockouts')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AccountLockoutsWebController::class, 'index']),

    Route::get('/admin/security/lockouts')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AccountLockoutsWebController::class, 'index']),

    Route::get('/user/security/lockouts')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AccountLockoutsWebController::class, 'index']),

    // HTMX Lockouts Actions
    Route::get('/htmx/security/lockouts/list')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AccountLockoutsHtmxController::class, 'listPartial']),

    Route::post('/htmx/security/lockouts/{id:\d+}/unlock')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AccountLockoutsHtmxController::class, 'unlockPartial']),

    // REST API Lockouts
    Route::get('/api/v1/security/lockouts')
        ->action([AccountLockoutsApiController::class, 'list']),

    Route::post('/api/v1/security/lockouts/{id:\d+}/unlock')
        ->action([AccountLockoutsApiController::class, 'unlock']),
];
