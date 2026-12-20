<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Config\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionConfigFileLocator;
use App\Core\Bootstrap\Configurator\ModuleDiRegistry;
use App\Core\Router\AppRouterFactory;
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
$extensionRootDir = TierRegistry::getRootDir();
$envProfile = getenv('AMMONLY_APP_PROFILE') ?: ($_ENV['AMMONLY_APP_PROFILE'] ?? 'panel');
$activeProfile = AppRouterFactory::currentLoadingTier()
    ?? (defined('AMMONLY_APP_PROFILE') ? (string) AMMONLY_APP_PROFILE : (string) $envProfile);

$coreRouteFiles = array_unique([
    ...(glob($rootDir . '/src/Modules/*/*/Config/routes.php') ?: []),
    ...(glob($rootDir . '/src/Modules/*/Config/routes.php') ?: []),
]);
natsort($coreRouteFiles);

$allowedCoreRouteFiles = array_values(array_filter(
    $coreRouteFiles,
    static fn(string $f): bool => ModuleDiRegistry::isModuleAllowedForProfile(dirname($f), (string) $activeProfile)
));
$extensionRouteFiles = ExtensionConfigFileLocator::collectExtensionFiles(
    $extensionRootDir,
    (string) $activeProfile,
    'routes.php'
);

$moduleRoutes = [];
foreach ([...$allowedCoreRouteFiles, ...$extensionRouteFiles] as $rFile) {
    /** @var list<\Yiisoft\Router\Route|\Yiisoft\Router\Group|array<string, mixed>> $loadedRoutes */
    $loadedRoutes = (static fn(string $file): mixed => require $file)($rFile);
    if (is_array($loadedRoutes)) {
        $moduleRoutes = [...$moduleRoutes, ...$loadedRoutes];
    }
}

$tierManifestPattern = implode('|', array_map(
    static fn(string $name): string => preg_quote($name, '/'),
    TierRegistry::names()
));

return [
    Route::methods(['GET', 'HEAD'], '/' . TierWebManifestResponder::FILE_NAME)
        ->action([TierWebManifestResponder::class, 'respond'])
        ->name('web_pwa_manifest'),

    Route::methods(
        ['GET', 'HEAD'],
        sprintf('/{tierName:%s}/%s', $tierManifestPattern, TierWebManifestResponder::FILE_NAME)
    )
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
