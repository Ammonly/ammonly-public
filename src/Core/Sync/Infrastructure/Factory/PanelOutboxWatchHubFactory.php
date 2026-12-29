<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\MultiDbRouter;
use App\Core\Sync\Application\Service\OneWayPanelSyncHubService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Config\InstallerConfigLoader;

/**
 * Infrastructure factory resolving `OneWayPanelSyncHubService` for CLI outbox watch loops
 * without coupling Presentation CLI commands to `PDO` or database routers.
 *
 * @package App\Core\Sync\Infrastructure\Factory
 */
final readonly class PanelOutboxWatchHubFactory
{
    public static function resolve(
        ?OneWayPanelSyncHubService $injectedHub = null,
        ?string $basePath = null,
    ): ?OneWayPanelSyncHubService {
        if ($injectedHub !== null) {
            return $injectedHub;
        }

        $dbConfig = InstallerConfigLoader::resolveTierDbConfig(AppTier::panel());
        $hasCreds = trim((string) ($dbConfig['username'] ?? $dbConfig['user'] ?? '')) !== '';
        $pdo = $hasCreds
            ? (new MultiDbRouter(['default' => $dbConfig]))->getConnection('default')
            : FallbackPdoResolver::resolveDefaultConnection();

        return $pdo !== null ? OneWayPanelSyncHubService::fromPanelPdo($pdo, $basePath) : null;
    }
}
