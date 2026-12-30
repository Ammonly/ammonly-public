<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Infrastructure\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\ModuleAssetPublisher;
use App\Core\Plugin\Application\Service\PluginManifestLoader;

/**
 * Discovers independent plugins (`src/Plugins` and `extensions/<slug>/overlay/Plugins`) and publishes their
 * `Resources/assets` directories into `public/assets/plugins/<key>/` with full cascade support.
 */
final readonly class PluginAssetDiscovery
{
    public const string TARGET_SUBDIR = 'plugins';

    /**
     * Publishes static assets for all active plugins matching `$profile` (including `.extend.php` overlay assets).
     */
    public static function publishAll(
        ModuleAssetPublisher $publisher,
        string $rootDir,
        string $profile,
    ): int {
        $manifests = (new PluginManifestLoader())->discoverForProfile($rootDir, $profile);
        if ($manifests === []) {
            return 0;
        }

        $totalPublished = 0;
        foreach ($manifests as $key => $manifest) {
            $packageDirs = $manifest->allPackageDirs();
            foreach ($packageDirs as $idx => $pkgDir) {
                $pruneOrphaned = $idx === 0 && count($packageDirs) === 1;
                $totalPublished += $publisher->publish($pkgDir, $key, $pruneOrphaned, self::TARGET_SUBDIR);
            }
        }

        return $totalPublished;
    }
}
