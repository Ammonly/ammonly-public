<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Config\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ModuleDiRegistry;
use App\Core\Seo\Presentation\Web\TierWebManifestResponder;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Presentation\Web\ServerInstancesWebController;
use App\Modules\About\Presentation\Web\AboutLicensesWebController;
use App\Modules\About\Presentation\Web\AboutRequirementsWebController;
use App\Modules\Calendar\Presentation\Web\CalendarRsvpWebController;
use App\Modules\Pdf\Presentation\Web\DocumentVerificationWebController;
use App\Modules\User\Presentation\Middleware\AuthenticatedOnlyMiddleware;
use App\Modules\User\Tickets\Presentation\Web\Controller\TicketCsatController;
use Yiisoft\Router\Route;

$rootDir = dirname(__DIR__, 2);
$envProfile = getenv('AMMONLY_APP_PROFILE') ?: ($_ENV['AMMONLY_APP_PROFILE'] ?? 'panel');
$activeProfile = defined('AMMONLY_APP_PROFILE')
    ? (string) AMMONLY_APP_PROFILE
    : (string) $envProfile;

$extRouteCandidates = [];
foreach (TierRegistry::extensionTierModuleDirs($rootDir, (string) $activeProfile) as $extModDir) {
    array_push(
        $extRouteCandidates,
        ...(glob($extModDir . '/*/*/Config/routes.php') ?: []),
        ...(glob($extModDir . '/*/Config/routes.php') ?: []),
    );
}
foreach (glob($rootDir . '/extensions/*/overlay/Modules', GLOB_ONLYDIR) ?: [] as $overlayModDir) {
    array_push(
        $extRouteCandidates,
        ...(glob($overlayModDir . '/*/*/Config/routes.php') ?: []),
        ...(glob($overlayModDir . '/*/Config/routes.php') ?: []),
    );
}

$moduleRouteFiles = array_unique([
    ...(glob($rootDir . '/src/Modules/*/*/Config/routes.php') ?: []),
    ...(glob($rootDir . '/src/Modules/*/Config/routes.php') ?: []),
    ...$extRouteCandidates,
]);
natsort($moduleRouteFiles);

$moduleRoutes = [];
foreach ($moduleRouteFiles as $rFile) {
    if (!ModuleDiRegistry::isModuleAllowedForProfile(dirname($rFile), (string) $activeProfile)) {
        continue;
    }
    /** @var list<\Yiisoft\Router\Route> $loadedRoutes */
    $loadedRoutes = require $rFile;
    if (is_array($loadedRoutes)) {
        $moduleRoutes = [...$moduleRoutes, ...$loadedRoutes];
    }
}

$tierManifestPattern = implode('|', array_map(
    static fn(string $name): string => preg_quote($name, '/'),
    TierRegistry::names()
));

return [
    Route::methods(['GET', 'HEAD'], '/manifest.webmanifest')
        ->action([TierWebManifestResponder::class, 'respond'])
        ->name('web_pwa_manifest'),

    Route::methods(['GET', 'HEAD'], sprintf('/{tierName:%s}/manifest.webmanifest', $tierManifestPattern))
        ->action([TierWebManifestResponder::class, 'respond'])
        ->name('web_tier_pwa_manifest'),

    Route::get('/verify/{code:[a-zA-Z0-9]+}')
        ->action([DocumentVerificationWebController::class, 'verify'])
        ->name('web_document_verify'),

    Route::methods(['GET', 'POST'], '/calendar/rsvp')
        ->action([CalendarRsvpWebController::class, 'handle'])
        ->name('web_calendar_rsvp'),

    Route::get('/calendar/rsvp/download')
        ->action([CalendarRsvpWebController::class, 'downloadIcs'])
        ->name('web_calendar_rsvp_download'),

    Route::methods(['GET', 'POST'], '/helpdesk/csat/{token:[a-zA-Z0-9]+}')
        ->action([TicketCsatController::class, 'handle'])
        ->name('web_ticket_csat_survey'),

    Route::get('/about/requirements')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutRequirementsWebController::class, 'index'])
        ->name('web_about_requirements'),

    Route::get('/admin/about/requirements')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutRequirementsWebController::class, 'index'])
        ->name('web_admin_about_requirements'),

    Route::get('/about/licenses')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutLicensesWebController::class, 'index'])
        ->name('web_about_licenses'),

    Route::get('/admin/about/licenses')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutLicensesWebController::class, 'index'])
        ->name('web_admin_about_licenses'),

    Route::get('/about/libraries')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutLicensesWebController::class, 'index'])
        ->name('web_about_libraries'),

    Route::get('/admin/about/libraries')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutLicensesWebController::class, 'index'])
        ->name('web_admin_about_libraries'),

    Route::get('/about/security')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutRequirementsWebController::class, 'securityAudit'])
        ->name('web_about_security'),

    Route::get('/admin/about/security')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([AboutRequirementsWebController::class, 'securityAudit'])
        ->name('web_admin_about_security'),

    Route::get('/server/instances')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([ServerInstancesWebController::class, 'index'])
        ->name('web_server_instances'),

    Route::get('/admin/server/instances')
        ->middleware(AuthenticatedOnlyMiddleware::class)
        ->action([ServerInstancesWebController::class, 'index'])
        ->name('web_admin_server_instances'),

    ...$moduleRoutes,
];
