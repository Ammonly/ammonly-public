<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Emails\Presentation\Htmx\WebmailHtmxController;
use App\Modules\Workspace\Desk\Emails\Presentation\Web\WebmailWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    Route::get('/mail')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailWebController::class, 'actionIndex']),

    Route::get('/htmx/mail/folders')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'foldersTree']),

    Route::get('/htmx/mail/folders/account')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'accountFolders']),

    Route::get('/htmx/mail/messages')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'messagesList']),

    Route::get('/htmx/mail/preview')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'messagePreview']),

    Route::post('/htmx/mail/flags')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'toggleFlag']),

    Route::get('/htmx/mail/compose')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'composeModal']),

    Route::post('/htmx/mail/send')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'sendMessage']),

    Route::post('/htmx/mail/draft')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'saveDraft']),

    Route::post('/htmx/mail/messages/import')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'importMessages']),

    Route::post('/htmx/mail/login')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'loginSubmit']),

    Route::get('/htmx/mail/message/source')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'messageSource']),

    Route::get('/htmx/mail/message/attachment-preview')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'attachmentPreview']),

    Route::post('/htmx/mail/message/mdn')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'sendReadReceipt']),

    Route::post('/htmx/mail/message/vcard-import')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'importVcardContact']),

    Route::get('/htmx/mail/message/relations')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'messageRelations']),

    Route::post('/htmx/mail/message/relations/detect')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'messageRelationsDetect']),

    Route::post('/htmx/mail/message/relations/unlink')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([WebmailHtmxController::class, 'messageRelationsUnlink']),
];
