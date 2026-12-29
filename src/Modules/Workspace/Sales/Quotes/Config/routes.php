<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Sales\Quotes\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Sales\Quotes\Presentation\Web\QuoteConversionWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    // Quote conversion to Sales Order
    Route::post('/quotes/{quoteId:\d+}/convert-to-order')
        ->middleware(CsrfMiddleware::class)
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([QuoteConversionWebController::class, 'convert']),
];
