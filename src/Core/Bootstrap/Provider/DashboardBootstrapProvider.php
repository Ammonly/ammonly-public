<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Bootstrap\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Instance\Application\Service\InstanceContextManager;
use App\Modules\Dashboard\Application\Service\DashboardCalendarActionService;
use App\Modules\Dashboard\Application\Service\DashboardWidgetsService;
use App\Modules\Dashboard\Config\DashboardBootstrapProvider as ModuleDashboardBootstrapProvider;
use App\Modules\Dashboard\Presentation\Api\DashboardApiController;
use App\Modules\Dashboard\Presentation\Htmx\DashboardHtmxController;
use App\Modules\Dashboard\Presentation\Web\DashboardWebController;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;

/**
 * Core adapter forwarding to modular DashboardBootstrapProvider in Modules/Dashboard/Config.
 *
 * @package App\Core\Bootstrap\Provider
 */
final readonly class DashboardBootstrapProvider
{
    private ModuleDashboardBootstrapProvider $delegate;

    public function __construct()
    {
        $this->delegate = new ModuleDashboardBootstrapProvider();
    }

    /**
     * Initializes dashboard widgets, action service, and controllers.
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
        return $this->delegate->initialize($pdo, $userPrefix, $sec, $instanceContextManager, $psr17Factory);
    }
}
