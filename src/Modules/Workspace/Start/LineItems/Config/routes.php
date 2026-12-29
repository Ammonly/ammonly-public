<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\LineItems\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Htmx\LineItemsSettingsHtmxController;
use App\Modules\Workspace\Start\LineItems\Presentation\Web\LineItemsSettingsWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    // Inventory dynamic fields settings
    Route::get('/settings/modules/{moduleId:\d+}/line-item-fields')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([LineItemsSettingsWebController::class, 'index']),

    // HTMX: Inventory dynamic fields configuration
    Route::get('/htmx/line-item-fields/{moduleId:\d+}/table')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([LineItemsSettingsHtmxController::class, 'table']),

    Route::get('/htmx/line-item-fields/{moduleId:\d+}/modal')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([LineItemsSettingsHtmxController::class, 'modal']),

    Route::post('/htmx/line-item-fields/{moduleId:\d+}/save')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([LineItemsSettingsHtmxController::class, 'save']),

    Route::post('/htmx/line-item-fields/{moduleId:\d+}/toggle/{fieldId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([LineItemsSettingsHtmxController::class, 'toggle']),

    Route::methods(['POST', 'DELETE'], '/htmx/line-item-fields/{moduleId:\d+}/delete/{fieldId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([LineItemsSettingsHtmxController::class, 'delete']),

    // HTMX: Inventory line items table
    Route::get('/htmx/line-items/{moduleName:[a-zA-Z0-9_-]+}/{recordId:\d+}/items')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([LineItemsHtmxController::class, 'items']),

    Route::post('/htmx/line-items/{moduleName:[a-zA-Z0-9_-]+}/{recordId:\d+}/calculate')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([LineItemsHtmxController::class, 'calculate']),

    Route::post('/htmx/line-items/{moduleName:[a-zA-Z0-9_-]+}/{recordId:\d+}/save-items')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([LineItemsHtmxController::class, 'save']),
];
