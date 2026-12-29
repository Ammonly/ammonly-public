<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfQueueHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Htmx\PdfSignatureHtmxController;
use App\Modules\Panel\System\Pdf\Presentation\Web\PdfWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    // Web PDF Generation & Builder
    Route::get('/pdf/export/{moduleName:[a-zA-Z0-9_-]+}/{recordId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfWebController::class, 'exportRecord']),

    Route::get('/pdf/download/{templateId:\d+}/{recordId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfWebController::class, 'download']),

    Route::post('/pdf/bulk-download')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfWebController::class, 'bulkDownload']),

    Route::get('/pdf/builder/{templateId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfWebController::class, 'builder']),

    Route::get('/pdf/templates/builder/{templateId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfWebController::class, 'builder']),

    Route::post('/pdf/save-blocks/{templateId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfWebController::class, 'saveBlocks']),

    Route::post('/pdf/templates/save-blocks/{templateId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfWebController::class, 'saveBlocks']),

    // HTMX Modal, Signature and Preview
    Route::get('/htmx/pdf/signature-modal')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfSignatureHtmxController::class, 'modalSignature']),

    Route::post('/htmx/pdf/signature-save')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfSignatureHtmxController::class, 'saveSignature']),

    Route::post('/htmx/pdf/queue/create')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfQueueHtmxController::class, 'createQueue']),

    Route::get('/htmx/pdf/queue/status/{queueId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfQueueHtmxController::class, 'status']),

    Route::get('/htmx/pdf/{moduleName:[a-zA-Z0-9_-]+}/print-modal/{recordId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfHtmxController::class, 'modalPrintRecord']),

    Route::get('/htmx/pdf/{moduleName:[a-zA-Z0-9_-]+}/bulk-modal')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfHtmxController::class, 'modalBulkPdf']),

    Route::get('/htmx/pdf/preview/{templateId:\d+}/{recordId:\d+}')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([PdfHtmxController::class, 'preview']),
];
