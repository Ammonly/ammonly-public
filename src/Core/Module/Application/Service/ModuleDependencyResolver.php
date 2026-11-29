<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;
use App\Core\Module\Domain\Contract\ExtensionManifestInterface;
use App\Core\Module\Domain\Exception\CyclicDependencyException;
use App\Core\Module\Domain\Exception\MissingDependencyException;

/**
 * Resolves module installation dependencies using Kahn's topological sorting algorithm on a DAG.
 */
final readonly class ModuleDependencyResolver
{
    /**
     * Resolves and sorts manifests in deterministic installation order.
     *
     * @param array<string, ExtensionManifestInterface> $manifests Keyed by extension name.
     * @param string|null $activeProfile Optional profile filter ('admin' or 'user').
     * @return list<ExtensionManifestInterface> Topologically sorted list of manifests.
     * @throws MissingDependencyException When a required dependency is missing from the pool.
     * @throws CyclicDependencyException When a circular dependency is detected.
     */
    public function resolve(array $manifests, ?string $activeProfile = null): array
    {
        $filtered = $this->filterByProfile($manifests, $activeProfile);
        if (empty($filtered)) {
            return [];
        }

        $menuModuleName = self::resolveMenuModuleName($filtered);
        [$inDegree, $adj] = $this->buildDependencyGraph($filtered, $menuModuleName, $activeProfile);

        return $this->topologicalSort($filtered, $inDegree, $adj);
    }

    /**
     * Resolves the canonical menu module identifier present in the manifest pool.
     *
     * @param array<string, ExtensionManifestInterface> $filtered Filtered manifests.
     * @return string|null Menu module name if available.
     */
    private static function resolveMenuModuleName(array $filtered): ?string
    {
        if (isset($filtered['system_menu'])) {
            return 'system_menu';
        }
        if (isset($filtered['menu'])) {
            return 'menu';
        }
        return null;
    }

    /**
     * Constructs graph adjacency list and in-degree counts for topological resolution.
     *
     * @param array<string, ExtensionManifestInterface> $filtered
     * @param string|null $menuModuleName
     * @param string|null $activeProfile
     * @return array{array<string, int>, array<string, list<string>>}
     */
    private function buildDependencyGraph(
        array $filtered,
        ?string $menuModuleName,
        ?string $activeProfile = null,
    ): array {
        $inDegree = array_fill_keys(array_keys($filtered), 0);
        $adj = array_fill_keys(array_keys($filtered), []);
        $configModules = $this->resolveSatisfiedConfigurationModules($activeProfile);

        foreach ($filtered as $name => $manifest) {
            foreach ($this->collectRequiredDependencies($name, $manifest, $menuModuleName) as $dep) {
                if (isset($filtered[$dep])) {
                    $adj[$dep][] = $name;
                    $inDegree[$name]++;
                    continue;
                }
                if (!in_array($dep, $configModules, true)) {
                    throw new MissingDependencyException($name, $dep);
                }
            }
        }

        return [$inDegree, $adj];
    }

    /** @return list<string> */
    private function resolveSatisfiedConfigurationModules(?string $activeProfile): array
    {
        if ($activeProfile === null || strtolower($activeProfile) === 'panel') {
            return [];
        }

        return BootstrapModuleCatalogConfig::getStringList('configuration_modules');
    }

    /** @return list<string> */
    private function collectRequiredDependencies(
        string $name,
        ExtensionManifestInterface $manifest,
        ?string $menuModuleName,
    ): array {
        $deps = $manifest->getDependencies();
        $hasMenu = method_exists($manifest, 'getMenu') && $manifest->getMenu() !== null;
        if (
            $menuModuleName !== null
            && $name !== $menuModuleName
            && $hasMenu
            && !in_array($menuModuleName, $deps, true)
        ) {
            $deps[] = $menuModuleName;
        }

        return $deps;
    }

    /**
     * Executes deterministic topological sort using Kahn's algorithm.
     *
     * @param array<string, ExtensionManifestInterface> $filtered
     * @param array<string, int> $inDegree
     * @param array<string, list<string>> $adj
     * @return list<ExtensionManifestInterface>
     */
    private function topologicalSort(array $filtered, array $inDegree, array $adj): array
    {
        $queue = [];
        foreach ($inDegree as $name => $deg) {
            if ($deg === 0) {
                $queue[] = $name;
            }
        }
        usort($queue, fn(string $a, string $b): int => $this->compareManifestPriority($filtered[$a], $filtered[$b]));

        $sorted = [];
        while (!empty($queue)) {
            $current = array_shift($queue);
            $sorted[] = $filtered[$current];

            $unlocked = [];
            foreach ($adj[$current] as $neighbor) {
                $inDegree[$neighbor]--;
                if ($inDegree[$neighbor] === 0) {
                    $unlocked[] = $neighbor;
                }
            }
            if (!empty($unlocked)) {
                usort($unlocked, fn(string $a, string $b): int => $this->compareManifestPriority(
                    $filtered[$a],
                    $filtered[$b]
                ));
                $queue = [...$queue, ...$unlocked];
            }
        }

        if (count($sorted) < count($filtered)) {
            $cyclePath = $this->extractCyclePath($filtered, $inDegree);
            throw new CyclicDependencyException($cyclePath);
        }

        return $sorted;
    }

    /**
     * @param array<string, ExtensionManifestInterface> $manifests
     * @return array<string, ExtensionManifestInterface>
     */
    private function filterByProfile(array $manifests, ?string $activeProfile): array
    {
        if ($activeProfile === null || $activeProfile === '') {
            return $manifests;
        }

        $result = [];
        $lowerProfile = strtolower($activeProfile);
        foreach ($manifests as $name => $manifest) {
            $allowed = array_map(
                static fn(mixed $p): string => strtolower((string) $p),
                $manifest->getAllowedProfiles()
            );
            if ($allowed === [] || in_array('all', $allowed, true) || in_array($lowerProfile, $allowed, true)) {
                $result[$name] = $manifest;
            }
        }

        return $result;
    }

    /**
     * Orders modules so navigation menu installs before dependent modules, then alphabetically.
     */
    private function compareManifestPriority(ExtensionManifestInterface $a, ExtensionManifestInterface $b): int
    {
        $weight = static fn(ExtensionManifestInterface $m): int => (
            $m->getName() === 'system_menu' || $m->getName() === 'menu'
        ) ? 10 : 20;

        $cmp = $weight($a) <=> $weight($b);
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp($a->getName(), $b->getName());
    }

    /**
     * Extracts an example cycle path from nodes with remaining in-degrees.
     *
     * @param array<string, ExtensionManifestInterface> $manifests
     * @param array<string, int> $inDegree
     * @return list<string>
     */
    private function extractCyclePath(array $manifests, array $inDegree): array
    {
        $cyclicNodes = array_keys(array_filter($inDegree, static fn(int $deg): bool => $deg > 0));
        if (empty($cyclicNodes)) {
            return [];
        }

        $visited = [];
        $current = $cyclicNodes[0];
        $path = [];

        while (!in_array($current, $visited, true)) {
            $visited[] = $current;
            $path[] = $current;
            $deps = $manifests[$current]->getDependencies();
            $next = array_find(
                $deps,
                static fn(string $dep): bool => in_array($dep, $cyclicNodes, true)
            );
            if ($next === null) {
                break;
            }
            $current = $next;
        }

        $cycleStart = array_search($current, $path, true);
        if ($cycleStart !== false) {
            $cycle = array_slice($path, (int) $cycleStart);
            $cycle[] = $current;
            return $cycle;
        }

        $path[] = $current;
        return $path;
    }
}
