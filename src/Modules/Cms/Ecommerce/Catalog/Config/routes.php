<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Cms\Ecommerce\Cart\Presentation\Web\CmsCartWebController;
use App\Modules\Cms\Ecommerce\Catalog\Presentation\Web\CmsCatalogWebController;
use App\Modules\Cms\Ecommerce\Checkout\Presentation\Web\CmsCheckoutWebController;
use Yiisoft\Router\Route;

return [
    Route::get('/products')
        ->action([CmsCatalogWebController::class, 'catalog']),

    Route::get('/category/{slug:[a-zA-Z0-9_-]+}')
        ->action([CmsCatalogWebController::class, 'category']),

    Route::get('/p/{slug:[a-zA-Z0-9_-]+}')
        ->action([CmsCatalogWebController::class, 'product']),

    Route::get('/cart')
        ->action([CmsCartWebController::class, 'index']),

    Route::post('/cart/add')
        ->action([CmsCartWebController::class, 'add']),

    Route::post('/cart/update')
        ->action([CmsCartWebController::class, 'update']),

    Route::post('/cart/remove')
        ->action([CmsCartWebController::class, 'remove']),

    Route::get('/checkout')
        ->action([CmsCheckoutWebController::class, 'index']),

    Route::post('/checkout/place')
        ->action([CmsCheckoutWebController::class, 'placeOrder']),

    Route::get('/order/confirmation/{orderNumber:[a-zA-Z0-9_-]+}')
        ->action([CmsCheckoutWebController::class, 'confirmation']),
];
