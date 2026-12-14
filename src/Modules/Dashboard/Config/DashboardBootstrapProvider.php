<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Config;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Bootstrap\Support\LazyServiceProxyFactory;
use App\Core\Engine\Infrastructure\Repository\SqlMetadataRepository;
use App\Core\Grid\Widget\Application\Service\GridInitialWidgetsQueryService;
use App\Core\Grid\Widget\Application\Service\GridTabsQueryService;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Core\Preference\Infrastructure\Repository\SqlUserPreferenceRepository;
use App\Core\Tier\Application\Service\AdminTierContextService;
use App\Modules\Dashboard\Application\Service\DashboardCalendarActionService;
use App\Modules\Dashboard\Application\Service\DashboardWidgetsService;
use App\Modules\Dashboard\Presentation\Api\DashboardApiController;
use App\Modules\Dashboard\Presentation\Htmx\DashboardHtmxController;
use App\Modules\Dashboard\Presentation\Web\DashboardWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Modular provider responsible for bootstrapping the dashboard subsystem via PHP 8.4 lazy proxies.
 *
 * @package App\Modules\Dashboard\Config
 */
final readonly class DashboardBootstrapProvider
{
    /**
     * Initializes lazy dashboard widgets, action service, and controllers.
     *
     * @return array{
     *     widgets_service: DashboardWidgetsService,
     *     action_service: DashboardCalendarActionService,
     *     api: DashboardApiController,
     *     htmx: DashboardHtmxController,
     *     web: DashboardWebController
     * }
     */
    public function initialize(
        PDO $pdo,
        string $userPrefix,
        SecurityAndTemplateConfigurator $sec,
        InstanceContextManager $instanceContextManager,
        Psr17Factory $psr17Factory
    ): array {
        /** @var array<string, object>|null $resolved */
        $resolved = null;
        $resolve = static function () use (
            &$resolved,
            $pdo,
            $userPrefix,
            $sec,
            $instanceContextManager,
            $psr17Factory
        ): array {
            if ($resolved !== null) {
                return $resolved;
            }
            $userPreferenceRepo = new SqlUserPreferenceRepository($pdo, $userPrefix);
            $widgetsService = new DashboardWidgetsService(
                $pdo,
                $userPreferenceRepo,
                $instanceContextManager,
                $pdo,
                $userPrefix,
                $sec->activeProfile->name
            );
            $actionService = new DashboardCalendarActionService(
                $pdo,
                $instanceContextManager,
                $pdo,
                $userPrefix,
                null,
                $sec->permissionGuard
            );
            $apiController = new DashboardApiController(
                $widgetsService,
                $actionService,
                $psr17Factory,
                $sec->permissionGuard
            );
            $htmxController = new DashboardHtmxController(
                $widgetsService,
                $actionService,
                $sec->twig,
                $psr17Factory,
                $sec->permissionGuard
            );
            $metadataRepository = new SqlMetadataRepository($pdo, null, null, null, $userPrefix);
            $gridTabsService = new GridTabsQueryService(
                $metadataRepository,
                $pdo,
                $userPrefix,
                $sec->permissionGuard
            );
            $initialWidgetsService = new GridInitialWidgetsQueryService(
                $metadataRepository,
                $pdo,
                $userPreferenceRepo,
                $userPrefix,
                $sec->permissionGuard
            );
            $session = isset($sec->session) ? $sec->session : null;
            $tierContextService = new AdminTierContextService($session);
            $webController = new DashboardWebController(
                $widgetsService,
                $sec->twig,
                $psr17Factory,
                $instanceContextManager,
                $gridTabsService,
                $userPrefix,
                $tierContextService,
                null,
                $sec->permissionGuard,
                null,
                $initialWidgetsService
            );

            return $resolved = [
                'widgets_service' => $widgetsService,
                'action_service'  => $actionService,
                'api'             => $apiController,
                'htmx'            => $htmxController,
                'web'             => $webController,
            ];
        };

        return [
            'widgets_service' => LazyServiceProxyFactory::proxy(
                DashboardWidgetsService::class,
                static fn(): DashboardWidgetsService => $resolve()['widgets_service']
            ),
            'action_service' => LazyServiceProxyFactory::proxy(
                DashboardCalendarActionService::class,
                static fn(): DashboardCalendarActionService => $resolve()['action_service']
            ),
            'api' => LazyServiceProxyFactory::proxy(
                DashboardApiController::class,
                static fn(): DashboardApiController => $resolve()['api']
            ),
            'htmx' => LazyServiceProxyFactory::proxy(
                DashboardHtmxController::class,
                static fn(): DashboardHtmxController => $resolve()['htmx']
            ),
            'web' => LazyServiceProxyFactory::proxy(
                DashboardWebController::class,
                static fn(): DashboardWebController => $resolve()['web']
            ),
        ];
    }
}
