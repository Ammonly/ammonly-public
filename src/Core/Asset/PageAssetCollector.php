<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\RequestMemoryResettableInterface;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Plugin\Domain\Model\PluginManifest;

/**
 * Per-request on-demand stylesheet and script collector for independent plugins and domain modules.
 *
 * Enforces strict `/assets/` sandboxing, dependency-first topological ordering, 1:1 deduplication,
 * and `custom -> release -> core` public asset override resolution.
 */
final class PageAssetCollector implements RequestMemoryResettableInterface
{
    private const string SAFE_PUBLIC_ASSET_PATTERN = '/\A\/assets\/[a-z0-9_.\-\/]+\.(?:css|js)\z/i';
    private const string SLUG_PATTERN = '/\A[a-z0-9_-]+\z/i';

    /** @var array<string, true> */
    private array $styles = [];

    /** @var array<string, true> */
    private array $scripts = [];

    /** @var array<string, true> */
    private array $emittedStyles = [];

    /** @var array<string, true> */
    private array $emittedScripts = [];

    /** @var array<string, true> */
    private array $enqueuedPlugins = [];

    public function __construct(
        private readonly ?AssetManagerInterface $assetManager = null,
        private ?UnifiedPluginRegistry $pluginRegistry = null,
    ) {
    }

    public function setPluginRegistry(?UnifiedPluginRegistry $pluginRegistry): void
    {
        $this->pluginRegistry = $pluginRegistry;
    }

    public function resetRequestMemory(): void
    {
        $this->styles = [];
        $this->scripts = [];
        $this->emittedStyles = [];
        $this->emittedScripts = [];
        $this->enqueuedPlugins = [];
    }

    public function useStyle(string $publicPath): void
    {
        $clean = $this->sanitizePublicAssetPath($publicPath, '.css');
        if ($clean !== null) {
            $this->styles[$clean] = true;
        }
    }

    public function useScript(string $publicPath): void
    {
        $clean = $this->sanitizePublicAssetPath($publicPath, '.js');
        if ($clean !== null) {
            $this->scripts[$clean] = true;
        }
    }

    /**
     * Enqueues all styles and scripts declared by a `PluginManifest`, resolving plugin dependencies first.
     */
    public function enqueuePluginManifest(PluginManifest $manifest): void
    {
        if (isset($this->enqueuedPlugins[$manifest->key])) {
            return;
        }
        $this->enqueuedPlugins[$manifest->key] = true;

        foreach ($manifest->assets['dependencies'] as $depKey) {
            $depManifest = $this->pluginRegistry?->findByKey($depKey);
            if ($depManifest !== null && !isset($this->enqueuedPlugins[$depManifest->key])) {
                $this->enqueuePluginManifest($depManifest);
            }
        }

        foreach ($manifest->assets['styles'] as $styleRel) {
            $resolved = $this->resolveCascadedAssetPath('plugins', $manifest->key, $styleRel);
            if ($resolved !== null) {
                $this->useStyle($resolved);
            }
        }
        foreach ($manifest->assets['scripts'] as $scriptRel) {
            $resolved = $this->resolveCascadedAssetPath('plugins', $manifest->key, $scriptRel);
            if ($resolved !== null) {
                $this->useScript($resolved);
            }
        }
    }

    /**
     * Enqueues styles and scripts declared under `'assets'` in a module's `Config/module.php`.
     *
     * @param array<int|string, mixed> $assetsConfig
     */
    public function enqueueModuleAssets(string $moduleName, array $assetsConfig): void
    {
        $slug = strtolower(trim($moduleName));
        if ($assetsConfig === [] || preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            return;
        }
        [$styles, $scripts] = $this->extractStylesAndScripts($assetsConfig);
        foreach ($styles as $styleRel) {
            $resolved = $this->resolveCascadedAssetPath('modules', $slug, $styleRel);
            if ($resolved !== null) {
                $this->useStyle($resolved);
            }
        }
        foreach ($scripts as $scriptRel) {
            $resolved = $this->resolveCascadedAssetPath('modules', $slug, $scriptRel);
            if ($resolved !== null) {
                $this->useScript($resolved);
            }
        }
    }

    /** @return list<string> */
    public function getStyles(): array
    {
        return array_keys($this->styles);
    }

    /** @return list<string> */
    public function getScripts(): array
    {
        return array_keys($this->scripts);
    }

    /**
     * Returns styles not yet emitted during the current request and marks them emitted.
     *
     * @return list<string>
     */
    public function drainUnemittedStyles(): array
    {
        $pending = [];
        foreach (array_keys($this->styles) as $path) {
            if (!isset($this->emittedStyles[$path])) {
                $this->emittedStyles[$path] = true;
                $pending[] = $path;
            }
        }

        return $pending;
    }

    /**
     * Returns scripts not yet emitted during the current request and marks them emitted.
     *
     * @return list<string>
     */
    public function drainUnemittedScripts(): array
    {
        $pending = [];
        foreach (array_keys($this->scripts) as $path) {
            if (!isset($this->emittedScripts[$path])) {
                $this->emittedScripts[$path] = true;
                $pending[] = $path;
            }
        }

        return $pending;
    }

    private function resolveCascadedAssetPath(string $bucket, string $slug, string $rawPath): ?string
    {
        $trimmed = trim(str_replace('\\', '/', $rawPath));
        if ($trimmed === '' || str_contains($trimmed, '..') || str_contains($trimmed, "\0")) {
            return null;
        }
        if (str_starts_with($trimmed, '/assets/')) {
            return $trimmed;
        }

        $rel = ltrim($trimmed, '/');
        $resolved = "/assets/{$bucket}/{$slug}/{$rel}";
        if ($this->assetManager !== null) {
            foreach (["/assets/custom/{$bucket}/{$slug}/{$rel}", "/assets/release/{$bucket}/{$slug}/{$rel}"] as $cand) {
                if ($this->assetManager->getAssetIntegrity($cand) !== null) {
                    $resolved = $cand;
                    break;
                }
            }
        }

        return $resolved;
    }

    /**
     * @param array<int|string, mixed> $assetsConfig
     * @return array{0: list<string>, 1: list<string>}
     */
    private function extractStylesAndScripts(array $assetsConfig): array
    {
        $styles = array_merge(
            self::stringList($assetsConfig['styles'] ?? null),
            self::stringList($assetsConfig['css'] ?? null)
        );
        $scripts = array_merge(
            self::stringList($assetsConfig['scripts'] ?? null),
            self::stringList($assetsConfig['js'] ?? null)
        );
        foreach ($assetsConfig as $k => $v) {
            if (is_int($k) && is_string($v)) {
                $lower = strtolower(trim($v));
                if (str_ends_with($lower, '.css')) {
                    $styles[] = trim($v);
                } elseif (str_ends_with($lower, '.js')) {
                    $scripts[] = trim($v);
                }
            }
        }

        return [$styles, $scripts];
    }

    private function sanitizePublicAssetPath(string $rawPath, string $expectedExt): ?string
    {
        $norm = trim(str_replace('\\', '/', $rawPath));
        $isValid = $norm !== ''
            && !str_contains($norm, '..')
            && !str_contains($norm, '//')
            && str_ends_with(strtolower($norm), $expectedExt)
            && preg_match(self::SAFE_PUBLIC_ASSET_PATTERN, $norm) === 1;

        return $isValid ? $norm : null;
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            return [trim($raw)];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }
}
