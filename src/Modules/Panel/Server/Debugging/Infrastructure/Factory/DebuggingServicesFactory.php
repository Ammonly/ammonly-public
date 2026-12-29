<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Debugging\Infrastructure\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\BootstrapRouteDispatcher;
use App\Core\Settings\Infrastructure\Repository\SqlSettingsRepository;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Modules\Panel\Server\Debugging\Application\Service\TierDebugConfigurationService;
use App\Modules\Panel\Server\Debugging\Application\Service\TierLogDiagnosticService;
use App\Modules\Panel\Server\Debugging\Application\Service\TierLogReaderService;
use PDO;

/**
 * Infrastructure factory wiring Debugging application services with SQL settings persistence.
 *
 * @package App\Modules\Panel\Server\Debugging\Infrastructure\Factory
 */
final class DebuggingServicesFactory
{
    /**
     * @return array{
     *     pathResolver: TierStoragePathResolver,
     *     debugConfigService: TierDebugConfigurationService,
     *     logReaderService: TierLogReaderService,
     *     diagnosticService: TierLogDiagnosticService
     * }
     */
    public static function create(BootstrapRouteDispatcher $dispatcher): array
    {
        $pdo = $dispatcher->resolvePdo();
        $settingsRepo = $pdo instanceof PDO ? new SqlSettingsRepository($pdo) : null;
        $pathResolver = new TierStoragePathResolver(null, $settingsRepo);

        return [
            'pathResolver'       => $pathResolver,
            'debugConfigService' => new TierDebugConfigurationService($settingsRepo),
            'logReaderService'   => new TierLogReaderService(null, $pathResolver),
            'diagnosticService'  => new TierLogDiagnosticService(null, $pathResolver),
        ];
    }
}
