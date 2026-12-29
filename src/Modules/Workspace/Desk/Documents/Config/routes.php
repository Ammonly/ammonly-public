<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Documents\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Documents\Presentation\Web\DocumentDownloadWebController;
use App\Modules\Workspace\Start\Users\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use Yiisoft\Router\Route;

return [
    // Secure authorized file streaming for documents
    Route::get('/documents/{documentId:\d+}/files/{fileId:\d+}/download')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([DocumentDownloadWebController::class, 'actionDownload']),
];
