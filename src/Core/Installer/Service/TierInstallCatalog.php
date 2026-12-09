<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\TierInstallDefinition;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;

/**
 * Service discovering and managing declarative tier installation configurations.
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
        $files = [
            ...(glob($cleanRoot . '/profiles/*/install.php') ?: []),
            ...(glob($cleanRoot . '/extensions/*/tiers/*/install.php') ?: []),
        ];
        sort($files);

        $discovered = [];
        foreach ($files as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }

            if (!isset(self::$loadedConfigs[$file])) {
                /** @var mixed $loaded */
                $loaded = (static fn(string $f): mixed => include $f)($file);
                if (is_array($loaded)) {
                    BoundedLruMap::put(self::$loadedConfigs, $file, $loaded, 32, self::class);
                }
            }
            $config = self::$loadedConfigs[$file] ?? null;
            if (is_array($config)) {
                $definition = TierInstallDefinition::fromArray($config, $file, $cleanRoot);
                $discovered[$definition->name] = $definition;
            }
        }

        uasort(
            $discovered,
            static fn (TierInstallDefinition $a, TierInstallDefinition $b): int => $a->id <=> $b->id
        );

        return $discovered;
    }

    /**
     * Retrieves specific tier definition by machine name.
     *
     * @param string $rootDir  Application root directory path.
     * @param string $tierName Machine name of target tier.
     * @return TierInstallDefinition|null Resolved definition or null.
     */
    public function get(string $rootDir, string $tierName): ?TierInstallDefinition
    {
        $normalized = strtolower(trim($tierName));
        $all = $this->discover($rootDir);

        return $all[$normalized] ?? null;
    }

    /**
     * Returns list of all available tier machine names.
     *
     * @param string $rootDir Application root directory path.
     * @return list<string> Machine names.
     */
    public function getAvailableNames(string $rootDir): array
    {
        return array_keys($this->discover($rootDir));
    }

    /**
     * Formats successful installation summary banner dynamically based on installed tier definitions.
     *
     * @param list<TierInstallDefinition> $installedTiers List of completed tiers.
     * @param float                       $elapsedSeconds Total execution time in seconds.
     * @return string Formatted CLI banner.
     */
    public function formatSummaryBanner(array $installedTiers, float $elapsedSeconds): string
    {
        $labels = array_map(
            static fn (TierInstallDefinition $t): string => $t->label,
            $installedTiers
        );

        return sprintf(
            "\n🎉 ALL TIERS INSTALLED SUCCESSFULLY (%s) in %.2fs!\n\n",
            implode(', ', $labels),
            $elapsedSeconds
        );
    }

    /**
     * Formats the `php bin/install --help` CLI banner.
     *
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
            . "  --join-token --tier=<crm|helpdesk|shop> --url=https://<host>: issue Panel pairing token\n"
            . "  --tiers=panel,crm: selective multi-tier installation on single database\n"
            . "  --default: install all 4 tiers in production mode (--email and --pass-stdin / AMMONLY_ADMIN_PASS)\n"
            . "  --agent: install all tiers with isolated per-tier demo data and agent accounts\n"
            . "  --tier, -p: single tier ({$names}) | --table-prefix: {$prefixes}\n"
            . "  --languages=<codes> | --templates=<codes>: selective extension record packages\n"
            . "  --check, --dry-run | --verbose, -v | --force, -f | --cleanup-installer | --no-cleanup\n";
    }

    /**
     * Resolves comma-separated selective tier subset against discovered tier definitions.
     *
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
                $avail = implode(', ', $availableTierNames);
                fwrite(STDERR, sprintf("Error: Unknown tier '%s'. Available: %s\n", $name, $avail));
                return null;
            }
            $selected[$name] = $allTierDefs[$name];
        }

        return $selected !== [] ? array_values($selected) : null;
    }
}
