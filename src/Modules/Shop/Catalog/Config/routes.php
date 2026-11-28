<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Presentation\Web\ShopCartWebController;
use App\Modules\Shop\Catalog\Presentation\Web\ShopCatalogWebController;
use App\Modules\Shop\Checkout\Presentation\Web\ShopCheckoutWebController;
use Yiisoft\Router\Route;

return [
    Route::get('/products')
        ->action([ShopCatalogWebController::class, 'catalog']),

    Route::get('/category/{slug:[a-zA-Z0-9_-]+}')
        ->action([ShopCatalogWebController::class, 'category']),

    Route::get('/p/{slug:[a-zA-Z0-9_-]+}')
        ->action([ShopCatalogWebController::class, 'product']),

    Route::get('/cart')
        ->action([ShopCartWebController::class, 'index']),

    Route::post('/cart/add')
        ->action([ShopCartWebController::class, 'add']),

    Route::post('/cart/update')
        ->action([ShopCartWebController::class, 'update']),

    Route::post('/cart/remove')
        ->action([ShopCartWebController::class, 'remove']),

    Route::get('/checkout')
        ->action([ShopCheckoutWebController::class, 'index']),

    Route::post('/checkout/place')
        ->action([ShopCheckoutWebController::class, 'placeOrder']),

    Route::get('/order/confirmation/{orderNumber:[a-zA-Z0-9_-]+}')
        ->action([ShopCheckoutWebController::class, 'confirmation']),
];
