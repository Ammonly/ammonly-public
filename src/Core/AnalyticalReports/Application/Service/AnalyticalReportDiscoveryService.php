<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\AnalyticalReports\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\AnalyticalReports\Domain\Contract\AnalyticalReportProviderInterface;
use App\Core\AnalyticalReports\Domain\Model\AnalyticalReportDefinition;
use App\Core\Installer\Service\WorkspaceExtensionBridge;
use Exception;

/**
 * Discovers declarative analytical report definitions from workload tier profiles,
 * core module configurations, and workspace extension overlays/tiers.
 *
 * @package App\Core\AnalyticalReports\Application\Service
 */
final readonly class AnalyticalReportDiscoveryService
{
    private const string EXT_TIERS_GLOB = '/extensions/*/tiers/';

    /**
     * Populates an `AnalyticalReportRegistry` from filesystem manifests and extension hooks.
     */
    public static function discover(
        string $projectRoot,
        string $tierName = '',
        string $tablePrefix = '',
        ?AnalyticalReportRegistry $registry = null,
    ): AnalyticalReportRegistry {
        $targetRegistry = $registry ?? new AnalyticalReportRegistry();
        $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $cleanTier = strtolower(trim($tierName));

        foreach (self::buildCandidateGlobPatterns($root, $cleanTier) as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                self::loadReportFile($file, $cleanTier, $targetRegistry);
            }
        }

        foreach (self::collectExtensionReports($projectRoot, $cleanTier, $tablePrefix) as $extItem) {
            self::ingestDiscoveredItem($extItem, $cleanTier, $targetRegistry);
        }

        return $targetRegistry;
    }

    /**
     * @return list<mixed>
     */
    private static function collectExtensionReports(
        string $projectRoot,
        string $cleanTier,
        string $tablePrefix,
    ): array {
        $items = [];
        foreach (WorkspaceExtensionBridge::discoverExtensions($projectRoot) as $desc) {
            $runner = $desc['runner_class'];
            $callable = [$runner, 'getAnalyticalReports'];
            if ($runner !== '' && is_callable($callable)) {
                $res = $callable($projectRoot, $cleanTier, $tablePrefix);
                if (is_array($res)) {
                    $items = [...$items, ...array_values($res)];
                }
            }
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private static function buildCandidateGlobPatterns(string $root, string $cleanTier): array
    {
        $patterns = [
            $root . '/src/Modules/*/Config/reports.php',
            $root . '/src/Modules/*/*/Config/reports.php',
            $root . '/src/Modules/*/*/*/Config/reports.php',
            $root . '/extensions/*/overlay/reports/*.php',
            $root . '/extensions/*/overlay/Modules/*/Config/reports.php',
            $root . '/extensions/*/overlay/Modules/*/*/Config/reports.php',
            $root . '/extensions/*/overlay/Modules/*/*/*/Config/reports.php',
        ];
        if ($cleanTier !== '' && preg_match('/^[a-z0-9_-]+$/', $cleanTier) === 1) {
            $patterns[] = $root . '/profiles/' . $cleanTier . '/reports/*.php';
            $patterns[] = $root . self::EXT_TIERS_GLOB . $cleanTier . '/reports/*.php';
            $patterns[] = $root . self::EXT_TIERS_GLOB . $cleanTier . '/Modules/*/Config/reports.php';
            $patterns[] = $root . self::EXT_TIERS_GLOB . $cleanTier . '/Modules/*/*/Config/reports.php';
            $patterns[] = $root . self::EXT_TIERS_GLOB . $cleanTier . '/Modules/*/*/*/Config/reports.php';
        } else {
            $patterns[] = $root . '/profiles/*/reports/*.php';
            $patterns[] = $root . self::EXT_TIERS_GLOB . '*/reports/*.php';
        }

        return $patterns;
    }

    private static function loadReportFile(
        string $filePath,
        string $cleanTier,
        AnalyticalReportRegistry $registry,
    ): void {
        if (!is_file($filePath)) {
            return;
        }
        try {
            $loaded = include $filePath;
            self::ingestDiscoveredItem($loaded, $cleanTier, $registry);
        } catch (Exception $e) {
            error_log(sprintf('[AnalyticalReportDiscoveryService] Failed loading %s: %s', $filePath, $e->getMessage()));
        }
    }

    private static function ingestDiscoveredItem(
        mixed $item,
        string $cleanTier,
        AnalyticalReportRegistry $registry,
    ): void {
        if ($item instanceof AnalyticalReportProviderInterface) {
            self::ingestIterable($item->getReports(), $cleanTier, $registry);
        } elseif ($item instanceof AnalyticalReportDefinition) {
            self::registerForTier($item, $cleanTier, $registry);
        } elseif (is_array($item) && $item !== []) {
            self::ingestArrayItem($item, $cleanTier, $registry);
        }
    }

    /**
     * @param iterable<mixed> $items
     */
    private static function ingestIterable(
        iterable $items,
        string $cleanTier,
        AnalyticalReportRegistry $registry,
    ): void {
        foreach ($items as $provided) {
            self::ingestDiscoveredItem($provided, $cleanTier, $registry);
        }
    }

    /**
     * @param array<mixed> $item
     */
    private static function ingestArrayItem(array $item, string $cleanTier, AnalyticalReportRegistry $registry): void
    {
        if (isset($item['key']) && is_string($item['key'])) {
            self::registerForTier(AnalyticalReportDefinition::fromArray($item), $cleanTier, $registry);
            return;
        }
        self::ingestIterable($item, $cleanTier, $registry);
    }

    private static function registerForTier(
        AnalyticalReportDefinition $def,
        string $cleanTier,
        AnalyticalReportRegistry $registry,
    ): void {
        if ($cleanTier === '' || $def->isAvailableForTier($cleanTier)) {
            $registry->register($def);
        }
    }
}
