<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Discounts\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Discounts\Presentation\Htmx\DiscountHtmxController;
use App\Modules\Panel\Finance\Discounts\Presentation\Web\DiscountSettingsWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    Route::get('/settings/discounts')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DiscountSettingsWebController::class, 'index']),

    Route::get('/settings/discount')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DiscountSettingsWebController::class, 'index']),

    Route::get('/htmx/discount/tab-discounts')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DiscountHtmxController::class, 'tabDiscounts']),

    Route::get('/htmx/discount/rate-modal[/{id:\d+}]')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DiscountHtmxController::class, 'rateModal']),

    Route::post('/htmx/discount/rate-save[/{id:\d+}]')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DiscountHtmxController::class, 'rateSave']),

    Route::post('/htmx/discount/rate-toggle/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DiscountHtmxController::class, 'rateToggle']),

    Route::delete('/htmx/discount/rate-delete/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DiscountHtmxController::class, 'rateDelete']),
];
