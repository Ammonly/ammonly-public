<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\TierInstallDefinition;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;

/**
 * Service discovering and managing declarative tier installation configurations (`config/tiers.php` + extensions).
 */
final class TierInstallCatalog implements ResettableCacheInterface
{
    /** @var array<string, array<string, mixed>> */
    private static array $loadedConfigs = [];

    public static function resetMemoryState(): void
    {
        self::$loadedConfigs = [];
    }

    /**
     * Discovers all available tier installation configurations.
     *
     * @return array<string, TierInstallDefinition> Keyed by tier machine name, sorted by tier id.
     */
    public function discover(string $rootDir): array
    {
        $cleanRoot = rtrim(str_replace('\\', '/', $rootDir), '/');
        $discovered = $this->loadFromTiersConfig($cleanRoot);
        $profileFiles = [];
        if ($discovered === []) {
            $profileFiles = glob($cleanRoot . '/profiles/*/install.php') ?: [];
        }
        $extFiles = glob($cleanRoot . '/extensions/*/tiers/*/install.php') ?: [];
        $files = [...$profileFiles, ...$extFiles];
        sort($files);

        foreach ($files as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }
            $config = $this->loadCachedArray($file);
            if ($config !== null) {
                $definition = TierInstallDefinition::fromArray($config, $file, $cleanRoot);
                $discovered[$definition->name] = $definition;
            }
        }

        uasort(
            $discovered,
            static fn(TierInstallDefinition $a, TierInstallDefinition $b): int => $a->id <=> $b->id
        );

        return $discovered;
    }

    /** @return array<string, TierInstallDefinition> */
    private function loadFromTiersConfig(string $cleanRoot): array
    {
        $tiersFile = $cleanRoot . '/config/tiers.php';
        if (!is_file($tiersFile) || is_link($tiersFile)) {
            return [];
        }
        $raw = $this->loadCachedArray($tiersFile);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $slug => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $entry['name'] ??= is_string($slug) ? $slug : '';
            $def = TierInstallDefinition::fromArray($entry, $tiersFile, $cleanRoot);
            $out[$def->name] = $def;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function loadCachedArray(string $file): ?array
    {
        if (!isset(self::$loadedConfigs[$file])) {
            /** @var mixed $loaded */
            $loaded = (static fn(string $f): mixed => include $f)($file);
            if (is_array($loaded)) {
                BoundedLruMap::put(self::$loadedConfigs, $file, $loaded, 32, self::class);
            }
        }

        return self::$loadedConfigs[$file] ?? null;
    }

    public function get(string $rootDir, string $tierName): ?TierInstallDefinition
    {
        return $this->discover($rootDir)[strtolower(trim($tierName))] ?? null;
    }

    /** @return list<string> */
    public function getAvailableNames(string $rootDir): array
    {
        return array_keys($this->discover($rootDir));
    }

    /** @param list<TierInstallDefinition> $installedTiers */
    public function formatSummaryBanner(array $installedTiers, float $elapsedSeconds): string
    {
        $labels = array_map(static fn(TierInstallDefinition $t): string => $t->label, $installedTiers);

        return sprintf(
            "\n🎉 ALL TIERS INSTALLED SUCCESSFULLY (%s) in %.2fs!\n\n",
            implode(', ', $labels),
            $elapsedSeconds
        );
    }

    /**
     * @param list<string>                         $availableTierNames
     * @param array<string, TierInstallDefinition> $allTierDefs
     */
    public function formatHelpBanner(array $availableTierNames, array $allTierDefs): string
    {
        $names = implode(', ', array_map(static fn(string $n): string => "'{$n}'", $availableTierNames));
        $prefixes = implode(', ', array_map(static fn($d): string => "'{$d->prefix}'", array_values($allTierDefs)));

        return "Usage: php bin/install [options]\n"
            . "  --package=<ammonly-vX.Y.Z.zip>: auto-detect fresh install vs signed in-place upgrade\n"
            . "  --wizard: launch interactive console wizard (single-server, distributed-ssh, standalone-node)\n"
            . "  --config=<file.json> [--secrets=<file.env>] [--non-interactive]: automated blueprint install\n"
            . "  --join-token --tier=<slug> --url=https://<host>: issue Control Plane pairing token\n"
            . "  --tiers=panel,workspace: selective multi-tier installation on single database\n"
            . "  --default: install all registered tiers in production mode (--email and --pass-stdin)\n"
            . "  --agent: install all tiers with isolated per-tier demo data and agent accounts\n"
            . "  --tier, -p: single tier ({$names}) | --table-prefix: {$prefixes}\n"
            . "  --languages=<codes> | --templates=<codes>: selective extension record packages\n"
            . "  --status [--json]: display installed tier and cluster diagnostics status\n"
            . "  --check, --dry-run | --verbose, -v | --force, -f | --cleanup-installer | --no-cleanup\n";
    }

    /**
     * @param array<string, TierInstallDefinition> $allTierDefs
     * @param list<string>                         $availableTierNames
     * @return list<TierInstallDefinition>|null
     */
    public function resolveSubset(string $csv, array $allTierDefs, array $availableTierNames): ?array
    {
        $selected = [];
        foreach (explode(',', strtolower($csv)) as $part) {
            $name = trim($part);
            if ($name === '') {
                continue;
            }
            if (!isset($allTierDefs[$name])) {
                fwrite(STDERR, sprintf(
                    "Error: Unknown tier '%s'. Available: %s\n",
                    $name,
                    implode(', ', $availableTierNames)
                ));

                return null;
            }
            $selected[$name] = $allTierDefs[$name];
        }

        return $selected !== [] ? array_values($selected) : null;
    }
}
