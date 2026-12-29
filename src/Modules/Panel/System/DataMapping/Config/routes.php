<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\DataMapping\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\DataMapping\Presentation\Htmx\DataMappingHtmxController;
use App\Modules\Panel\System\DataMapping\Presentation\Web\DataMappingWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    // Web route for Data Mapping management
    Route::get('/settings/data-mapping')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DataMappingWebController::class, 'index']),

    // HTMX partials & actions
    Route::get('/htmx/data-mapping/editor')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DataMappingHtmxController::class, 'editor']),

    Route::post('/htmx/data-mapping/save')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DataMappingHtmxController::class, 'save']),
];
