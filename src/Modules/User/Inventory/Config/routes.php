<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Inventory\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Inventory\Presentation\Htmx\InventoryItemsHtmxController;
use App\Modules\Inventory\Presentation\Htmx\InventorySettingsHtmxController;
use App\Modules\Inventory\Presentation\Web\InventorySettingsWebController;
use App\Modules\User\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    // Inventory dynamic fields settings
    Route::get('/settings/modules/{moduleId:\d+}/inventory-fields')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InventorySettingsWebController::class, 'index']),

    // HTMX: Inventory dynamic fields configuration
    Route::get('/htmx/inventory-fields/{moduleId:\d+}/table')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InventorySettingsHtmxController::class, 'table']),

    Route::get('/htmx/inventory-fields/{moduleId:\d+}/modal')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InventorySettingsHtmxController::class, 'modal']),

    Route::post('/htmx/inventory-fields/{moduleId:\d+}/save')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([InventorySettingsHtmxController::class, 'save']),

    Route::post('/htmx/inventory-fields/{moduleId:\d+}/toggle/{fieldId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([InventorySettingsHtmxController::class, 'toggle']),

    Route::methods(['POST', 'DELETE'], '/htmx/inventory-fields/{moduleId:\d+}/delete/{fieldId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([InventorySettingsHtmxController::class, 'delete']),

    // HTMX: Inventory line items table
    Route::get('/htmx/inventory/{moduleName:[a-zA-Z0-9_-]+}/{recordId:\d+}/items')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InventoryItemsHtmxController::class, 'items']),

    Route::post('/htmx/inventory/{moduleName:[a-zA-Z0-9_-]+}/{recordId:\d+}/calculate')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([InventoryItemsHtmxController::class, 'calculate']),

    Route::post('/htmx/inventory/{moduleName:[a-zA-Z0-9_-]+}/{recordId:\d+}/save-items')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->middleware(CsrfMiddleware::class)
        ->action([InventoryItemsHtmxController::class, 'save']),
];
