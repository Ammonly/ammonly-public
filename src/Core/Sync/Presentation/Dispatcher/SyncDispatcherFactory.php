<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Presentation\Dispatcher;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Security\Cryptography\NonceCacheInterface;
use App\Core\Sync\Infrastructure\Provider\SyncDispatcherServiceProvider;
use App\Core\Sync\Presentation\Api\SyncApiController;
use App\Core\Tier\Application\Service\ClusterPeerKeyStore;
use App\Modules\Admin\SyncMonitor\Application\Service\SyncMonitorDashboardService;
use App\Modules\Admin\SyncMonitor\Presentation\Web\SyncMonitorWebController;
use App\Modules\Admin\SyncProfiles\Presentation\Htmx\SyncProfilesHtmxController;

/**
 * Presentation facade assembling `SyncRouteDispatcher` from Infrastructure-provided services.
 *
 * @package App\Core\Sync\Presentation\Dispatcher
 */
final readonly class SyncDispatcherFactory
{
    public static function create(
        BootstrapRouteDispatcher $d,
        ?ClusterPeerKeyStore $peerKeyStore = null,
        ?NonceCacheInterface $nonceCache = null,
    ): SyncRouteDispatcher {
        $services = SyncDispatcherServiceProvider::buildServices($d, $peerKeyStore);
        $permissionGuard = $d->resolvePermissionGuard();

        $apiCtrl = new SyncApiController(
            $services['orchestrator'],
            $services['auditRepo'],
            $d->psr17Factory,
            null,
            $services['shopOrderSyncService'],
            $permissionGuard,
            $d->contextFactory,
            $services['newsletterSyncService'],
            $services['profileRepo'],
            $services['handlerRegistry'],
            $services['peerKeyStore'],
            $nonceCache
        );
        $webCtrl = $d->twig !== null
            ? new SyncMonitorWebController(
                $d->twig,
                $d->psr17Factory,
                new SyncMonitorDashboardService($services['auditRepo']),
                $permissionGuard,
                $d->contextFactory
            )
            : null;
        $profilesHtmx = $d->twig !== null
            ? new SyncProfilesHtmxController(
                $d->twig,
                $d->psr17Factory,
                $services['profileStudioService']
            )
            : null;

        return new SyncRouteDispatcher(
            webController: $webCtrl,
            apiController: $apiCtrl,
            profilesHtmxController: $profilesHtmx,
            authMiddleware: $d->authMiddleware,
            psr17Factory: $d->psr17Factory,
            apiTokenMiddleware: $d->apiDispatcher->getTokenMiddleware(),
            csrfMiddleware: $d->csrfMiddleware,
            permissionGuard: $permissionGuard,
            contextFactory: $d->contextFactory
        );
    }
}
