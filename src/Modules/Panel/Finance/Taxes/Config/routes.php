<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Middleware\ApiTokenMiddleware;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxCalculateApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxGroupsApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxRatesApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Api\TaxRulesApiController;
use App\Modules\Panel\Finance\Taxes\Presentation\Htmx\TaxHtmxController;
use App\Modules\Panel\Finance\Taxes\Presentation\Web\TaxSettingsWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

$apiTaxRateItemPath = '/api/v1/tax/rates/{id:\d+}';
$apiTaxGroupItemPath = '/api/v1/tax/groups/{id:\d+}';
$apiTaxRuleItemPath = '/api/v1/tax/rules/{id:\d+}';

return [
    Route::get('/settings/taxes')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxSettingsWebController::class, 'index']),

    Route::get('/htmx/tax/tab-rates')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'tabRates']),

    Route::get('/htmx/tax/tab-groups')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'tabGroups']),

    Route::get('/htmx/tax/tab-rules')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'tabRules']),

    Route::get('/htmx/tax/tab-settings')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'tabSettings']),

    Route::post('/htmx/tax/settings-save')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'settingsSave']),

    Route::get('/htmx/tax/tab-simulator')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'tabSimulator']),

    Route::get('/htmx/tax/rate-modal[/{id:\d+}]')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'rateModal']),

    Route::post('/htmx/tax/rate-save')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'rateSave']),

    Route::post('/htmx/tax/rate-toggle/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'rateToggle']),

    Route::delete('/htmx/tax/rate-delete/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'rateDelete']),

    Route::get('/htmx/tax/rule-modal[/{id:\d+}]')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'ruleModal']),

    Route::post('/htmx/tax/rule-save')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'ruleSave']),

    Route::delete('/htmx/tax/rule-delete/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'ruleDelete']),

    Route::post('/htmx/tax/simulate')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([TaxHtmxController::class, 'simulate']),

    Route::get('/api/v1/tax/rates')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRatesApiController::class, 'list']),

    Route::post('/api/v1/tax/rates')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRatesApiController::class, 'create']),

    Route::get($apiTaxRateItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRatesApiController::class, 'detail']),

    Route::put($apiTaxRateItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRatesApiController::class, 'update']),

    Route::delete($apiTaxRateItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRatesApiController::class, 'delete']),

    Route::get('/api/v1/tax/groups')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxGroupsApiController::class, 'list']),

    Route::post('/api/v1/tax/groups')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxGroupsApiController::class, 'create']),

    Route::get($apiTaxGroupItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxGroupsApiController::class, 'detail']),

    Route::put($apiTaxGroupItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxGroupsApiController::class, 'update']),

    Route::delete($apiTaxGroupItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxGroupsApiController::class, 'delete']),

    Route::get('/api/v1/tax/rules')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRulesApiController::class, 'list']),

    Route::post('/api/v1/tax/rules')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRulesApiController::class, 'create']),

    Route::get($apiTaxRuleItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRulesApiController::class, 'detail']),

    Route::put($apiTaxRuleItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRulesApiController::class, 'update']),

    Route::delete($apiTaxRuleItemPath)
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxRulesApiController::class, 'delete']),

    Route::post('/api/v1/tax/calculate')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxCalculateApiController::class, 'calculate']),

    Route::post('/api/v1/tax/simulate')
        ->middleware(ApiTokenMiddleware::class)
        ->action([TaxCalculateApiController::class, 'simulate']),
];
