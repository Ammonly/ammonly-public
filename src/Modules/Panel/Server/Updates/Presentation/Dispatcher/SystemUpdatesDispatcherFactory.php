<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Database\FallbackPdoResolver;
use App\Modules\Panel\Server\Updates\Application\Service\SystemUpdatesApplicationService;
use App\Modules\Panel\Server\Updates\Presentation\Htmx\SystemUpdatesHtmxController;
use App\Modules\Panel\Server\Updates\Presentation\Web\SystemUpdatesWebController;

/**
 * Factory assembling `SystemUpdatesRouteDispatcher` for the Panel Tier 1 Web and HTMX workspace.
 *
 * @package App\Modules\Panel\Server\Updates\Presentation\Dispatcher
 */
final class SystemUpdatesDispatcherFactory
{
    public static function create(BootstrapRouteDispatcher $d): SystemUpdatesRouteDispatcher
    {
        $pdo = $d->resolvePdo();
        $schemaAdminPdo = FallbackPdoResolver::resolveSchemaAdminConnection($pdo);
        $rootDir = dirname(__DIR__, 6);
        $updatesService = new SystemUpdatesApplicationService($rootDir, $pdo, $schemaAdminPdo);
        $guard = $d->resolvePermissionGuard();

        $webController = $d->twig !== null
            ? new SystemUpdatesWebController($d->twig, $d->psr17Factory, $updatesService, $d->currentUser, $guard)
            : null;
        $htmxController = $d->twig !== null
            ? new SystemUpdatesHtmxController($d->twig, $d->psr17Factory, $updatesService, $d->currentUser, $guard)
            : null;

        $vars = get_object_vars($d);

        return new SystemUpdatesRouteDispatcher(
            $webController,
            $htmxController,
            $d->authMiddleware,
            $d->psr17Factory,
            isset($vars['contextFactory']) ? $d->contextFactory : null,
            $guard,
            $d->currentUser
        );
    }
}
