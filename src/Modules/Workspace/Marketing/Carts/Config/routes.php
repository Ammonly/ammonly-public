<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Carts\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Marketing\Carts\Presentation\Web\CartsConversionWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    Route::post('/carts/{cartId:\d+}/convert/{target:(?:opportunity|opportunities|quote|quotes|order|orders)}')
        ->middleware(CsrfMiddleware::class)
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CartsConversionWebController::class, 'convert']),
];
