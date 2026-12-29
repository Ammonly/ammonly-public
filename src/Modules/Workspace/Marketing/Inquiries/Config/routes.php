<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Marketing\Inquiries\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Middleware\CsrfMiddleware;
use App\Modules\Workspace\Marketing\Inquiries\Presentation\Htmx\InquiriesHtmxController;
use App\Modules\Workspace\Marketing\Inquiries\Presentation\Web\InquiriesConversionWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    Route::get('/htmx/inquiries/{inquiryId:\d+}/thread')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InquiriesHtmxController::class, 'thread']),
    Route::post('/htmx/inquiries/{inquiryId:\d+}/reply')
        ->middleware(CsrfMiddleware::class)
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InquiriesHtmxController::class, 'reply']),
    Route::post('/htmx/inquiries/{inquiryId:\d+}/faq-toggle')
        ->middleware(CsrfMiddleware::class)
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InquiriesHtmxController::class, 'toggleFaq']),
    Route::post('/inquiries/{inquiryId:\d+}/convert-to-opportunity')
        ->middleware(CsrfMiddleware::class)
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([InquiriesConversionWebController::class, 'convertToOpportunity']),
];
