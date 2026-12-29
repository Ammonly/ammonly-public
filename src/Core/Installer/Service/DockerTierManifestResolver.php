<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Dto\DockerTierDescriptor;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;

/**
 * Discovers declarative tiers from `config/tiers.php`, `profiles/{tier}/install.php`,
 * and `extensions/{ext}/tiers/{tier}/install.php` alongside `AppTier` runtime registrations.
 */
final class DockerTierManifestResolver implements ResettableCacheInterface
{
    public const string TIER_IDENTIFIER_REGEX = '/\A[a-z][a-z0-9_-]{0,31}\z/';
    private const array INFRA_DOCKER_STAGES = ['base', 'vendor-builder', 'core-base', 'workload-tier', 'installer'];

    /** @var list<string> */
    private static array $extraRoots = [];

    private readonly string $rootDir;
    private readonly string $defaultRepoRoot;

    public function __construct(?string $rootDir = null)
    {
        $this->defaultRepoRoot = dirname(__DIR__, 4);
        $this->rootDir = $rootDir !== null && trim($rootDir) !== ''
            ? rtrim($rootDir, '/\\')
            : $this->defaultRepoRoot;
    }

    public static function resetMemoryState(): void
    {
        self::$extraRoots = [];
    }

    /**
     * Registers an additional workspace root for tier discovery (used by blueprint loaders & isolated tests).
     */
    public static function registerSearchRoot(string $rootDir): void
    {
        $clean = rtrim(trim($rootDir), '/\\');
        if ($clean !== '' && !in_array($clean, self::$extraRoots, true)) {
            self::$extraRoots[] = $clean;
        }
    }

    /**
     * Executes `$callback` with temporary workspace roots registered and restores previous roots afterwards.
     *
     * @template T
     * @param list<string>  $roots
     * @param callable(): T $callback
     * @return T
     */
    public static function withScopedRoots(array $roots, callable $callback): mixed
    {
        $previous = self::$extraRoots;
        try {
            foreach ($roots as $root) {
                self::registerSearchRoot($root);
            }

            return $callback();
        } finally {
            self::$extraRoots = $previous;
        }
    }

    public static function assertSafeTierIdentifier(string $tier): string
    {
        $normalized = strtolower(trim($tier));
        if (preg_match(self::TIER_IDENTIFIER_REGEX, $normalized) !== 1) {
            throw new InvalidArgumentException(sprintf("Invalid tier identifier '%s'.", $tier));
        }

        return $normalized;
    }

    public static function sqlPassEnvKeyFor(string $tier): string
    {
        $safe = self::assertSafeTierIdentifier($tier);

        return 'SQL_PASS_' . strtoupper(str_replace('-', '_', $safe));
    }

    public static function tierKeyEnvKeyFor(string $tier): string
    {
        $safe = self::assertSafeTierIdentifier($tier);

        return 'AMMONLY_TIER_KEY_' . strtoupper(str_replace('-', '_', $safe));
    }

    /**
     * Parses simple `KEY=VALUE` lines from a `.env` / `.env.docker` file.
     *
     * @return array<string, string>
     */
    public static function parseEnvFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $parsed = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && !str_starts_with($trimmed, '#') && str_contains($trimmed, '=')) {
                [$k, $v] = explode('=', $trimmed, 2);
                $parsed[trim($k)] = trim($v);
            }
        }

        return $parsed;
    }

    /**
     * Discovers all known tiers sorted by numeric tier ID ascending.
     *
     * @return array<string, DockerTierDescriptor>
     */
    public function discoverAll(): array
    {
        $dockerStages = $this->discoverDedicatedDockerStages();
        $descriptors = [];

        foreach ($this->collectTiersConfigEntries() as $entry) {
            $desc = $this->buildDescriptorFromArray($entry, $dockerStages);
            if ($desc !== null) {
                $descriptors[$desc->name] = $desc;
            }
        }

        foreach ($this->collectCoreManifestPaths() as $manifestPath) {
            $desc = $this->loadManifestDescriptor($manifestPath, $dockerStages);
            if ($desc !== null) {
                $descriptors[$desc->name] = $desc;
            }
        }

        foreach ($this->collectExtensionManifestPaths() as $manifestPath) {
            $desc = $this->loadManifestDescriptor($manifestPath, $dockerStages);
            if ($desc !== null) {
                $descriptors[$desc->name] = $desc;
            }
        }

        foreach (AppTier::cases() as $appTier) {
            $name = strtolower(trim($appTier->profileName()));
            if ($name !== '' && !isset($descriptors[$name])) {
                $descriptors[$name] = $this->fromAppTier($appTier, $dockerStages);
            }
        }

        uasort(
            $descriptors,
            static fn(DockerTierDescriptor $a, DockerTierDescriptor $b): int => $a->id <=> $b->id
                ?: ($a->name <=> $b->name)
        );

        return $descriptors;
    }

    public function resolve(string $tier): ?DockerTierDescriptor
    {
        $normalized = strtolower(trim($tier));
        if ($normalized === '') {
            return null;
        }

        $all = $this->discoverAll();
        $appTier = isset($all[$normalized]) ? null : AppTier::tryFromProfile($normalized);
        $canonical = $appTier !== null ? strtolower(trim($appTier->profileName())) : $normalized;

        return $all[$canonical] ?? (
            $appTier !== null ? $this->fromAppTier($appTier, $this->discoverDedicatedDockerStages()) : null
        );
    }

    public function resolveOrFallback(string $tier): DockerTierDescriptor
    {
        $safe = self::assertSafeTierIdentifier($tier);
        $resolved = $this->resolve($safe);
        if ($resolved !== null) {
            return $resolved;
        }

        $all = $this->discoverAll();
        $maxId = 0;
        foreach ($all as $known) {
            $maxId = max($maxId, $known->id);
        }
        $nextId = $maxId + 1;
        $stages = $this->discoverDedicatedDockerStages();

        return new DockerTierDescriptor(
            id: $nextId,
            name: $safe,
            prefix: 't' . $nextId . '_',
            routeSegment: $safe,
            isPanel: false,
            usesWorkloadDockerTarget: !isset($stages[$safe]),
            mountsExtensions: true,
        );
    }

    /** @return list<array<string, mixed>> */
    private function collectTiersConfigEntries(): array
    {
        $roots = array_values(array_unique([$this->defaultRepoRoot, $this->rootDir, ...self::$extraRoots]));
        $entries = [];
        foreach ($roots as $root) {
            $file = $root . '/config/tiers.php';
            if (!is_file($file)) {
                continue;
            }
            $loaded = (static fn(string $p): mixed => include $p)($file);
            foreach (is_array($loaded) ? $loaded : [] as $key => $item) {
                if (is_array($item)) {
                    $item['name'] ??= is_string($key) ? $key : '';
                    $entries[] = $item;
                }
            }
        }

        return $entries;
    }

    /** @return list<string> */
    private function collectCoreManifestPaths(): array
    {
        $roots = array_values(array_unique([$this->defaultRepoRoot, $this->rootDir, ...self::$extraRoots]));
        $paths = [];
        foreach ($roots as $root) {
            if (is_file($root . '/config/tiers.php')) {
                continue;
            }
            foreach (glob($root . '/profiles/*/install.php') ?: [] as $file) {
                if (is_file($file)) {
                    $paths[] = $file;
                }
            }
        }

        return $paths;
    }

    /** @return list<string> */
    private function collectExtensionManifestPaths(): array
    {
        $roots = array_values(array_unique([$this->rootDir, ...self::$extraRoots]));
        $paths = [];
        foreach ($roots as $root) {
            foreach (glob($root . '/extensions/*/tiers/*/install.php') ?: [] as $file) {
                if (is_file($file)) {
                    $paths[] = $file;
                }
            }
        }

        return $paths;
    }

    /** @return array<string, true> */
    private function discoverDedicatedDockerStages(): array
    {
        $dockerfilePath = is_file($this->rootDir . '/Dockerfile')
            ? $this->rootDir . '/Dockerfile'
            : $this->defaultRepoRoot . '/Dockerfile';
        if (!is_file($dockerfilePath) || !is_readable($dockerfilePath)) {
            return ['panel' => true];
        }

        $content = (string) file_get_contents($dockerfilePath);
        $matches = [];
        preg_match_all('/^\s*FROM\s+\S+\s+AS\s+([a-z0-9_-]+)\s*$/mi', $content, $matches);
        $stages = [];
        foreach ($matches[1] as $rawStage) {
            $stage = strtolower($rawStage);
            if (!in_array($stage, self::INFRA_DOCKER_STAGES, true)) {
                $stages[$stage] = true;
            }
        }

        return $stages !== [] ? $stages : ['panel' => true];
    }

    /** @param array<string, true> $dockerStages */
    private function loadManifestDescriptor(string $manifestFile, array $dockerStages): ?DockerTierDescriptor
    {
        $loaded = (static fn(string $path): mixed => include $path)($manifestFile);
        if (!is_array($loaded)) {
            return null;
        }
        $loaded['name'] ??= basename(dirname($manifestFile));

        return $this->buildDescriptorFromArray($loaded, $dockerStages);
    }

    /**
     * @param array<string, mixed> $loaded
     * @param array<string, true>  $dockerStages
     */
    private function buildDescriptorFromArray(array $loaded, array $dockerStages): ?DockerTierDescriptor
    {
        $rawName = strtolower(trim((string) ($loaded['name'] ?? '')));
        if (preg_match(self::TIER_IDENTIFIER_REGEX, $rawName) !== 1) {
            return null;
        }

        $rawId = is_numeric($loaded['id'] ?? null) ? (int) $loaded['id'] : 1;
        $id = $rawId >= 1 ? $rawId : 1;
        $caps = $this->normalizeCapabilities($loaded['capabilities'] ?? []);
        $preset = strtolower(trim((string) ($loaded['preset'] ?? '')));
        $isControlPlane = $preset === 'control_plane' || in_array('control_plane', $caps, true) || $id === 1;
        $defaultPrefix = 't' . $id . '_';
        $rawPrefix = trim((string) ($loaded['prefix'] ?? $defaultPrefix));
        $prefix = (rtrim($rawPrefix !== '' ? $rawPrefix : $defaultPrefix, '_') ?: ('t' . $id)) . '_';
        $rawRoute = trim((string) ($loaded['route'] ?? ('/' . $rawName)), "/ \t\n\r\0\x0B");
        $routeSegment = preg_match(self::TIER_IDENTIFIER_REGEX, strtolower($rawRoute)) === 1
            ? strtolower($rawRoute)
            : $rawName;
        $isCms = $preset === 'cms' || in_array('cms', $caps, true);
        $mountsExtensions = array_key_exists('mount_extensions', $loaded)
            ? (bool) $loaded['mount_extensions']
            : !$isCms;

        return new DockerTierDescriptor(
            id: $id,
            name: $rawName,
            prefix: $prefix,
            routeSegment: $routeSegment,
            isPanel: $isControlPlane,
            usesWorkloadDockerTarget: !$isControlPlane && !isset($dockerStages[$rawName]),
            mountsExtensions: $mountsExtensions,
        );
    }

    /** @return list<string> */
    private function normalizeCapabilities(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $key => $val) {
            if (is_string($val) && trim($val) !== '') {
                $out[] = strtolower(trim($val));
            } elseif (is_string($key) && (bool) $val) {
                $out[] = strtolower(trim($key));
            }
        }

        return array_values(array_unique($out));
    }

    /** @param array<string, true> $dockerStages */
    private function fromAppTier(AppTier $appTier, array $dockerStages): DockerTierDescriptor
    {
        $name = self::assertSafeTierIdentifier($appTier->profileName());
        $folder = strtolower(trim($appTier->folderName(), '/'));
        $routeSegment = preg_match(self::TIER_IDENTIFIER_REGEX, $folder) === 1 ? $folder : $name;
        $isControlPlane = $appTier->isControlPlane();

        return new DockerTierDescriptor(
            id: $appTier->tierId(),
            name: $name,
            prefix: $appTier->prefix(),
            routeSegment: $routeSegment,
            isPanel: $isControlPlane,
            usesWorkloadDockerTarget: !$isControlPlane && !isset($dockerStages[$name]),
            mountsExtensions: !$appTier->hasCapability('cms'),
        );
    }
}
