<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Start\Comments\Presentation\Htmx\CommentsHtmxController;
use App\Modules\Workspace\Start\Comments\Presentation\Web\CommentAttachmentDownloadWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

$downloadAction = [CommentAttachmentDownloadWebController::class, 'actionDownload'];

return [
    Route::get('/htmx/comments/{module}/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CommentsHtmxController::class, 'actionStream']),

    Route::post('/htmx/comments/{module}/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CommentsHtmxController::class, 'actionCreate']),

    Route::post('/htmx/comments/{id:\d+}/toggle-pin')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CommentsHtmxController::class, 'actionTogglePin']),

    Route::post('/htmx/comments/{id:\d+}/toggle-verify')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CommentsHtmxController::class, 'actionToggleVerify']),

    Route::delete('/htmx/comments/{id:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([CommentsHtmxController::class, 'actionDelete']),

    Route::get('/comments/attachment/{token:[\w-]+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action($downloadAction),

    Route::get('/comments/attachments/{token:[\w-]+}/download')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action($downloadAction),
];
