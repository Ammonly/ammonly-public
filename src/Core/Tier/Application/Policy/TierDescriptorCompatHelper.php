<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Application\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierRegistry;

/**
 * Provides in-memory upgrade-safe accessors for {@see TierDescriptor} and {@see TierRegistry}
 * during single-process `v0.0.1..v0.0.3 -> v0.0.4` updates where older class definitions remain
 * loaded in PHP memory while post-swap synchronization classes autoload from disk.
 *
 * @package App\Core\Tier\Application\Policy
 */
final readonly class TierDescriptorCompatHelper
{
    /**
     * Resolves normalized operational module slugs declared on `$desc`, falling back to the on-disk
     * `install.php` manifest when upgrading from an older in-memory `TierDescriptor` instance.
     *
     * @return list<string>
     */
    public static function modules(?TierDescriptor $desc, ?string $projectRoot = null): array
    {
        if ($desc === null) {
            return [];
        }
        $vars = get_object_vars($desc);
        $inMemory = $vars['modules'] ?? null;
        if (is_array($inMemory) && $inMemory !== []) {
            return self::normalizeLowerStrings($inMemory);
        }

        return self::loadManifestModulesFromDisk($desc->name, $projectRoot);
    }

    /**
     * Checks whether `$moduleName` is declared in `$desc`'s operational module allowlist.
     */
    public static function allowsModule(
        ?TierDescriptor $desc,
        string $moduleName,
        ?string $projectRoot = null,
    ): bool {
        $clean = strtolower(trim($moduleName));

        return $clean !== '' && in_array($clean, self::modules($desc, $projectRoot), true);
    }

    /**
     * Checks whether `$moduleName` is physically owned under `$tierName`'s dedicated `Modules/` directory
     * without requiring `TierRegistry::ownsTierModule()` on older in-memory `TierRegistry` instances.
     */
    public static function ownsTierModule(string $tierName, string $moduleName, ?string $rootDir = null): bool
    {
        $cleanMod = strtolower(trim($moduleName));
        if ($cleanMod === '') {
            return false;
        }
        foreach (TierRegistry::extensionTierModuleDirs($rootDir, $tierName) as $modsDir) {
            foreach ([$modsDir . '/*/*/Config/module.php', $modsDir . '/*/Config/module.php'] as $pattern) {
                foreach (glob($pattern) ?: [] as $manifestFile) {
                    $loaded = self::includeArrayFile($manifestFile);
                    if (is_array($loaded) && strtolower(trim((string) ($loaded['name'] ?? ''))) === $cleanMod) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function loadManifestModulesFromDisk(string $tierName, ?string $projectRoot): array
    {
        $root = TierRegistry::getRootDir($projectRoot);
        $candidates = [$root . '/profiles/' . $tierName . '/install.php'];
        foreach (glob($root . '/extensions/*/tiers/' . $tierName . '/install.php') ?: [] as $extFile) {
            $candidates[] = $extFile;
        }
        foreach ($candidates as $file) {
            if (!is_file($file) || is_link($file)) {
                continue;
            }
            $loaded = self::includeArrayFile($file);
            if (is_array($loaded) && is_array($loaded['modules'] ?? null)) {
                return self::normalizeLowerStrings($loaded['modules']);
            }
        }

        return [];
    }

    /** @return array<string, mixed>|null */
    private static function includeArrayFile(string $filePath): ?array
    {
        $loaded = (static fn(string $f): mixed => include $f)($filePath);

        return is_array($loaded) ? $loaded : null;
    }

    /**
     * @param array<mixed> $items
     * @return list<string>
     */
    private static function normalizeLowerStrings(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (is_string($item) && ($val = strtolower(trim($item))) !== '') {
                $out[] = $val;
            }
        }

        return array_values(array_unique($out));
    }
}
