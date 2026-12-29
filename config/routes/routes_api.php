<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Core\Api\Presentation\Web\OpenApiDocController;
use App\Core\Security\Middleware\RateLimiterMiddleware;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Presentation\Api\ServerInstancesApiController;
use App\Modules\Panel\Logs\LogsApi\Presentation\Api\JsErrorLogApiController;
use Yiisoft\Router\Route;

$tierPattern = implode('|', [
    ...array_map(static fn(string $name): string => preg_quote($name, '/'), TierRegistry::names()),
    'all',
]);

return [
    Route::get('/docs')
        ->action([OpenApiDocController::class, 'ui'])
        ->name('docs_ui'),

    Route::get('/docs/')
        ->action([OpenApiDocController::class, 'ui'])
        ->name('docs_ui_slash'),

    Route::get('/docs/openapi.json')
        ->action([OpenApiDocController::class, 'jsonSpec'])
        ->name('docs_openapi_spec'),

    Route::get('/docs/{tierName:[a-z0-9_-]+}')
        ->action([OpenApiDocController::class, 'ui'])
        ->name('docs_tier_ui'),

    Route::get('/docs/{tierName:[a-z0-9_-]+}/')
        ->action([OpenApiDocController::class, 'ui'])
        ->name('docs_tier_ui_slash'),

    Route::get('/api')
        ->action([OpenApiDocController::class, 'ui'])
        ->name('api_doc_ui'),

    Route::get('/api/')
        ->action([OpenApiDocController::class, 'ui'])
        ->name('api_doc_ui_slash'),

    Route::get(sprintf('/api/{tierName:%s}', $tierPattern))
        ->action([OpenApiDocController::class, 'ui'])
        ->name('api_doc_tier_ui'),

    Route::get(sprintf('/api/{tierName:%s}/', $tierPattern))
        ->action([OpenApiDocController::class, 'ui'])
        ->name('api_doc_tier_ui_slash'),

    Route::get(sprintf('/api/v1/{tierName:%s}', $tierPattern))
        ->action([OpenApiDocController::class, 'jsonSpec'])
        ->name('openapi_tier_root_spec'),

    Route::get(sprintf('/api/v1/{tierName:%s}/', $tierPattern))
        ->action([OpenApiDocController::class, 'jsonSpec'])
        ->name('openapi_tier_root_spec_slash'),

    Route::get('/api/v1/openapi.json')
        ->action([OpenApiDocController::class, 'jsonSpec'])
        ->name('openapi_spec'),

    Route::get(sprintf('/api/v1/{tierName:%s}/openapi.json', $tierPattern))
        ->action([OpenApiDocController::class, 'jsonSpec'])
        ->name('openapi_tier_spec'),

    Route::post('/api/v1/logs/js-error')
        ->middleware(RateLimiterMiddleware::class)
        ->action([JsErrorLogApiController::class, 'log'])
        ->name('js_error_log'),

    Route::post('/api/v1/logs/csp-violation')
        ->middleware(RateLimiterMiddleware::class)
        ->action([JsErrorLogApiController::class, 'logCsp'])
        ->name('csp_violation_log'),

    Route::get('/api/v1/admin/server/instances')
        ->middleware(ApiTokenMiddleware::class)
        ->action([ServerInstancesApiController::class, 'list'])
        ->name('api_admin_server_instances'),
];
