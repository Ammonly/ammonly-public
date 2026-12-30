<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Catalog;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Tier\Domain\Service\TierRegistry;
use Exception;

/**
 * Discovers and registers custom/extension `/api/v1/*` method definitions declared in `Config/api.php`
 * across `extensions/<slug>/` (`release` -> `<slug>` -> `custom`), enforcing non-empty tier scoping,
 * API key `scopes`, and `1:1` OpenAPI 3.1 parity without editing Core registrars.
 */
final readonly class ExtensionApiMethodRegistrar
{
    private const array SUBPATHS = [
        '/Config/api.php',
        '/overlay/Config/api.php',
        '/overlay/Modules/*/*/*/Config/api.php',
        '/overlay/Modules/*/*/Config/api.php',
        '/overlay/Modules/*/Config/api.php',
        '/Modules/*/*/*/Config/api.php',
        '/Modules/*/*/Config/api.php',
        '/Modules/*/Config/api.php',
        '/overlay/Plugins/*/*/Config/api.php',
        '/Plugins/*/*/Config/api.php',
    ];

    /**
     * Discovers all `Config/api.php` files in active extensions and registers valid `ApiMethodDefinition` entries.
     */
    public static function registerAll(ApiMethodCatalog $catalog, ?string $basePath = null): void
    {
        $root = $basePath ?? TierRegistry::getRootDir();
        if ($root === '' || !is_dir($root) || ExtensionClassOverlayAutoloader::isSafeModeEnabled()) {
            return;
        }

        foreach (self::collectExtensionApiFiles($root) as $apiFile) {
            self::loadAndRegisterFile($catalog, $apiFile);
        }
    }

    /**
     * @return list<string>
     */
    public static function collectExtensionApiFiles(string $basePath): array
    {
        $collected = [];
        foreach (ExtensionClassOverlayAutoloader::mergeOrderedExtensionDirs($basePath) as $extDir) {
            foreach (self::SUBPATHS as $sub) {
                array_push($collected, ...self::globValidApiFiles($extDir . $sub));
            }
        }

        return array_values(array_unique($collected));
    }

    /** @return list<string> */
    private static function globValidApiFiles(string $pattern): array
    {
        $matches = [$pattern];
        if (str_contains($pattern, '*')) {
            $globbed = glob($pattern);
            $matches = is_array($globbed) ? $globbed : [];
            natsort($matches);
        }
        $valid = [];
        foreach ($matches as $candidate) {
            if (!is_link(dirname($candidate)) && !is_link($candidate) && is_file($candidate)) {
                $valid[] = $candidate;
            }
        }

        return $valid;
    }

    private static function loadAndRegisterFile(ApiMethodCatalog $catalog, string $apiFile): void
    {
        $entries = null;
        try {
            $loaded = (static fn(string $f): mixed => include $f)($apiFile);
            $entries = is_array($loaded) ? $loaded : null;
        } catch (Exception $e) {
            error_log("[ExtensionApiMethodRegistrar] Failed loading {$apiFile}: " . $e->getMessage());
        }
        if ($entries === null) {
            return;
        }

        $isCustom = str_contains(str_replace('\\', '/', $apiFile), '/extensions/custom/');
        $defaultCategory = $isCustom ? 'Custom' : 'Extension';

        foreach ($entries as $entry) {
            $definition = self::hydrateDefinition($entry, $defaultCategory);
            if ($definition !== null) {
                $catalog->register($definition);
            }
        }
    }

    private static function hydrateDefinition(mixed $entry, string $defaultCategory): ?ApiMethodDefinition
    {
        if ($entry instanceof ApiMethodDefinition) {
            return str_starts_with($entry->routePattern, '/api/v1/') ? $entry : null;
        }
        $routePattern = is_array($entry) ? trim((string) ($entry['route_pattern'] ?? $entry['path'] ?? '')) : '';
        $allowedTiers = is_array($entry) ? ($entry['allowed_tiers'] ?? ($entry['profiles'] ?? null)) : null;
        if (!is_array($entry) || !str_starts_with($routePattern, '/api/v1/')
            || !is_array($allowedTiers) || $allowedTiers === []
        ) {
            return null;
        }

        $httpMethod = strtoupper(trim((string) ($entry['http_method'] ?? $entry['method'] ?? 'GET')));
        $methodCode = trim((string) ($entry['method_code'] ?? ''))
            ?: ApiMethodCatalog::canonicalCode($httpMethod, $routePattern);

        $normalized = $entry;
        $normalized['method_code'] = $methodCode;
        $normalized['http_method'] = $httpMethod;
        $normalized['route_pattern'] = $routePattern;
        $normalized['allowed_tiers'] = $allowedTiers;
        $normalized['category'] = trim((string) ($entry['category'] ?? '')) ?: $defaultCategory;

        return ApiMethodDefinition::fromCompiledArray($normalized);
    }
}
