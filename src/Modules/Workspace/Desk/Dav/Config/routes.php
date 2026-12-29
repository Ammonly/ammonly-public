<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Dav\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Workspace\Desk\Dav\Presentation\Web\DavSetupWebController;
use Yiisoft\Router\Route;

return [
    // Mobile device DAV synchronization onboarding
    Route::get('/dav/setup/{token:[a-zA-Z0-9_-]+}')
        ->action([DavSetupWebController::class, 'setupPage']),

    // Apple iOS/macOS .mobileconfig auto-setup profile download
    Route::get('/dav/profile/{token:[a-zA-Z0-9_-]+}.mobileconfig')
        ->action([DavSetupWebController::class, 'downloadAppleProfile']),
];
