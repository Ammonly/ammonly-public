<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Modules\Dashboard\Presentation\Api\DashboardApiController;
use App\Modules\Dashboard\Presentation\Htmx\DashboardHtmxController;
use App\Modules\Dashboard\Presentation\Web\DashboardWebController;
use App\Modules\User\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    Route::get('/dashboard')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DashboardWebController::class, 'actionIndex']),

    Route::get('/htmx/dashboard/widget/current-events')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DashboardHtmxController::class, 'widgetCurrentEvents']),

    Route::get('/htmx/dashboard/widget/overdue-events')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DashboardHtmxController::class, 'widgetOverdueEvents']),

    Route::get('/htmx/dashboard/widget-picker')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DashboardHtmxController::class, 'widgetPickerButton']),

    Route::post('/htmx/dashboard/widget/toggle')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DashboardHtmxController::class, 'toggleWidget']),

    Route::get('/htmx/dashboard/event-modal/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DashboardHtmxController::class, 'eventModal']),

    Route::get('/api/v1/dashboard/widgets')
        ->middleware(ApiTokenMiddleware::class)
        ->action([DashboardApiController::class, 'actionWidgets']),

    Route::post('/api/v1/dashboard/widgets/toggle')
        ->middleware(ApiTokenMiddleware::class)
        ->action([DashboardApiController::class, 'actionToggle']),

    Route::get('/api/v1/dashboard/widgets/current-events')
        ->middleware(ApiTokenMiddleware::class)
        ->action([DashboardApiController::class, 'actionCurrentEvents']),

    Route::get('/api/v1/dashboard/widgets/overdue-events')
        ->middleware(ApiTokenMiddleware::class)
        ->action([DashboardApiController::class, 'actionOverdueEvents']),

    Route::get('/api/v1/dashboard/events/{id:\d+}')
        ->middleware(ApiTokenMiddleware::class)
        ->action([DashboardApiController::class, 'actionEventDetails']),

    Route::post('/api/v1/dashboard/events/{id:\d+}/action')
        ->middleware(ApiTokenMiddleware::class)
        ->action([DashboardApiController::class, 'actionEventAction']),
];
