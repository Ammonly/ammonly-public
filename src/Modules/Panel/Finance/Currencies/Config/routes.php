<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Currencies\Presentation\Web\CurrenciesWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    Route::get('/settings/currencies')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CurrenciesWebController::class, 'index']),

    Route::get('/tools/currencies')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CurrenciesWebController::class, 'index']),

    Route::post('/settings/currencies/add')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CurrenciesWebController::class, 'add']),

    Route::post('/settings/currencies/set-base')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CurrenciesWebController::class, 'setBase']),

    Route::post('/settings/currencies/toggle-status')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CurrenciesWebController::class, 'toggleStatus']),

    Route::post('/settings/currencies/delete')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CurrenciesWebController::class, 'delete']),
];
