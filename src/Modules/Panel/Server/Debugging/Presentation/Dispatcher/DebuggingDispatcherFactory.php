<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Error\CentralErrorHandler;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Server\Debugging\Infrastructure\Factory\DebuggingServicesFactory;
use App\Modules\Panel\Server\Debugging\Presentation\Api\DebuggingApiController;
use App\Modules\Panel\Server\Debugging\Presentation\Htmx\DebuggingHtmxController;
use App\Modules\Panel\Server\Debugging\Presentation\Web\DebuggingWebController;

/**
 * Factory assembling DebuggingRouteDispatcher with all tier services and dynamic error hook.
 *
 * @package App\Modules\Panel\Server\Debugging\Presentation\Dispatcher
 */
final class DebuggingDispatcherFactory
{
    /**
     * Builds and configures the complete Debugging domain dispatcher.
     *
     * @param BootstrapRouteDispatcher $d Bootstrap route dispatcher with framework dependencies.
     * @return DebuggingRouteDispatcher Configured domain dispatcher.
     */
    public static function create(BootstrapRouteDispatcher $d): DebuggingRouteDispatcher
    {
        $services = DebuggingServicesFactory::create($d);
        $pathResolver = $services['pathResolver'];
        $debugConfigService = $services['debugConfigService'];
        $logReaderService = $services['logReaderService'];
        $diagnosticService = $services['diagnosticService'];

        // Connect central error handler with dynamic per-tier debug evaluation and path resolution
        CentralErrorHandler::setPathResolver($pathResolver);
        CentralErrorHandler::setTierDebugResolver(static function () use ($debugConfigService): bool {
            $tier = (new TierPrefixResolver())->resolveTier();
            return $debugConfigService->isTierDebugActive($tier);
        });

        $guard = $d->resolvePermissionGuard();

        $webController = $d->twig !== null
            ? new DebuggingWebController(
                $d->twig,
                $d->psr17Factory,
                $debugConfigService,
                $logReaderService,
                $diagnosticService,
                $d->currentUser,
                $guard
            )
            : null;

        $apiController = new DebuggingApiController(
            $d->psr17Factory,
            $debugConfigService,
            $logReaderService,
            $diagnosticService,
            $d->currentUser,
            $guard,
            $d->psr17Factory
        );

        $htmxController = $d->twig !== null
            ? new DebuggingHtmxController(
                $d->twig,
                $d->psr17Factory,
                $debugConfigService,
                $logReaderService,
                $diagnosticService,
                $d->currentUser,
                $guard
            )
            : null;

        $vars = get_object_vars($d);

        return new DebuggingRouteDispatcher(
            $webController,
            $apiController,
            $htmxController,
            $d->authMiddleware,
            $d->csrfMiddleware,
            $d->psr17Factory,
            isset($vars['contextFactory']) ? $d->contextFactory : null,
            $guard,
            $d->currentUser
        );
    }
}
