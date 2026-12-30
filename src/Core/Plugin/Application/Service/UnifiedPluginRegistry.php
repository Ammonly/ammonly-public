<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Plugin\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\ExtensionClassOverlayAutoloader;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Plugin\Domain\Contract\PluginDescriptorCatalogInterface;
use App\Core\Plugin\Domain\Model\PluginManifest;
use Exception;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Central O(1) runtime registry of independent page plugins across `PositionManager`,
 * `CmsContentPluginProcessor`, and `#1081 Plugin Studio`.
 */
final class UnifiedPluginRegistry implements PluginDescriptorCatalogInterface, ResettableCacheInterface
{
    private const int MAX_REGISTRY_INSTANCES = 12;

    /** @var array<string, self> */
    private static array $instancesByScope = [];

    /** @var array<string, PluginManifest> */
    private array $byKey = [];

    /** @var array<string, PluginManifest> */
    private array $byClass = [];

    /** @var array<string, PluginManifest> */
    private array $byShortcode = [];

    /** @var array<string, BlockInterface> */
    private array $resolvedBlocks = [];

    /**
     * @param iterable<PluginManifest> $manifests
     */
    public function __construct(iterable $manifests = [])
    {
        foreach ($manifests as $manifest) {
            $this->register($manifest);
        }
    }

    public static function resetMemoryState(): void
    {
        self::$instancesByScope = [];
    }

    /**
     * Builds or reuses the cached tier-scoped plugin registry for `$projectRoot` and `$activeProfile`.
     */
    public static function forProject(string $projectRoot, ?string $activeProfile = null): self
    {
        $normRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $profPart = ($activeProfile !== null && $activeProfile !== '') ? strtolower(trim($activeProfile)) : '_all';
        $scopeKey = hash('sha256', $normRoot) . ':' . $profPart;
        $existing = BoundedLruMap::get(self::$instancesByScope, $scopeKey);
        if ($existing instanceof self) {
            return $existing;
        }

        ExtensionClassOverlayAutoloader::register($normRoot);
        $manifests = self::resolveManifestsWithApcu($normRoot, $activeProfile, $scopeKey);
        $registry = new self($manifests);
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(self::$instancesByScope, $scopeKey, $registry, self::MAX_REGISTRY_INSTANCES, self::class);

        return $registry;
    }

    /** @return list<PluginManifest> */
    private static function resolveManifestsWithApcu(
        string $normRoot,
        ?string $activeProfile,
        string $scopeKey,
    ): array {
        $enabled = PHP_SAPI !== 'cli'
            && function_exists('apcu_fetch')
            && function_exists('apcu_store')
            && (function_exists('apcu_enabled')
                ? apcu_enabled()
                : filter_var((string) ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN));
        $apcuKey = null;
        if ($enabled) {
            $pMtime = is_dir($normRoot . '/src/Plugins') ? (int) filemtime($normRoot . '/src/Plugins') : 0;
            $eMtime = is_dir($normRoot . '/extensions') ? (int) filemtime($normRoot . '/extensions') : 0;
            $apcuKey = 'ammonly:plugin_reg:v1:' . $scopeKey . ':' . $pMtime . ':' . $eMtime;
            $hit = false;
            $cached = apcu_fetch($apcuKey, $hit);
            if ($hit && is_array($cached)) {
                /** @var list<PluginManifest> $cached */
                return $cached;
            }
        }

        $discovered = array_values((new PluginManifestLoader())->discoverForProfile($normRoot, $activeProfile));
        if ($apcuKey !== null) {
            apcu_store($apcuKey, $discovered, 300);
        }

        return $discovered;
    }

    /**
     * Registers or replaces a plugin manifest in all O(1) lookup maps.
     */
    public function register(PluginManifest $manifest): void
    {
        $this->byKey[$manifest->key] = $manifest;
        foreach ($manifest->allClassIdentifiers() as $identifier) {
            $this->byClass[$identifier] = $manifest;
            $this->byClass[strtolower($identifier)] = $manifest;
        }
        foreach ($manifest->allShortcodeTags() as $tag) {
            $this->byShortcode[$tag] = $manifest;
        }
    }

    /**
     * @return array<string, PluginManifest>
     */
    public function all(): array
    {
        return $this->byKey;
    }

    public function findByKey(string $key): ?PluginManifest
    {
        $clean = strtolower(trim($key));

        return $clean !== '' ? ($this->byKey[$clean] ?? null) : null;
    }

    public function findByBlockClass(string $classOrShortName): ?PluginManifest
    {
        $clean = ltrim(trim($classOrShortName), '\\');
        if ($clean === '') {
            return null;
        }

        return $this->byClass[$clean] ?? $this->byClass[strtolower($clean)] ?? null;
    }

    public function findByShortcode(string $tag): ?PluginManifest
    {
        $clean = strtolower(trim($tag));

        return $clean !== '' ? ($this->byShortcode[$clean] ?? null) : null;
    }

    /**
     * Resolves the owning `PluginManifest` for a `*_core_layout_widgets` database row.
     *
     * @param array<string, mixed> $widgetRow
     */
    public function findForRecord(array $widgetRow): ?PluginManifest
    {
        $widgetType = strtolower(trim((string) ($widgetRow['widget_type'] ?? '')));
        if ($widgetType !== '' && isset($this->byKey[$widgetType])) {
            return $this->byKey[$widgetType];
        }
        $blockClass = trim((string) ($widgetRow['block_class'] ?? ''));

        return $blockClass !== '' ? $this->findByBlockClass($blockClass) : null;
    }

    /**
     * Resolves or autowires the runtime `BlockInterface` instance for a plugin key, shortcode, or class identifier.
     *
     * @param array<class-string, object> $fallbackTypedServices Optional typed services when not in `$container`.
     */
    public function resolveBlockInstance(
        string $keyOrClass,
        ?ContainerInterface $container = null,
        array $fallbackTypedServices = [],
    ): ?BlockInterface {
        $manifest = $this->findByKey($keyOrClass)
            ?? $this->findByBlockClass($keyOrClass)
            ?? $this->findByShortcode($keyOrClass);
        $targetClass = $manifest !== null ? $manifest->blockClass : ltrim(trim($keyOrClass), '\\');
        if ($targetClass === '') {
            return null;
        }

        $fbIds = $fallbackTypedServices === []
            ? ''
            : ':' . implode(',', array_map(spl_object_id(...), $fallbackTypedServices));
        $cacheScope = ($container !== null ? spl_object_id($container) : 0) . $fbIds . ':' . $targetClass;
        if (isset($this->resolvedBlocks[$cacheScope])) {
            return $this->resolvedBlocks[$cacheScope];
        }

        $instance = $this->buildBlockFromContainerOrReflection($targetClass, $container, $fallbackTypedServices);
        if ($instance !== null) {
            $this->resolvedBlocks[$cacheScope] = $instance;
        }

        return $instance;
    }

    /**
     * @param array<class-string, object> $fallbackTypedServices
     */
    private function buildBlockFromContainerOrReflection(
        string $blockClass,
        ?ContainerInterface $container,
        array $fallbackTypedServices,
    ): ?BlockInterface {
        if (!class_exists($blockClass) || !is_subclass_of($blockClass, BlockInterface::class)) {
            return null;
        }
        if ($container !== null && $container->has($blockClass)) {
            return $this->fetchBlockFromContainer($container, $blockClass);
        }

        return $this->autowireBlockClass($blockClass, $container, $fallbackTypedServices);
    }

    private function fetchBlockFromContainer(ContainerInterface $container, string $blockClass): ?BlockInterface
    {
        try {
            $resolved = $container->get($blockClass);

            return $resolved instanceof BlockInterface ? $resolved : null;
        } catch (Exception $e) {
            error_log(sprintf('[UnifiedPluginRegistry] DI get failed for %s: %s', $blockClass, $e->getMessage()));

            return null;
        }
    }

    /**
     * @param class-string<BlockInterface> $blockClass
     * @param array<class-string, object>  $fallbackTypedServices
     */
    private function autowireBlockClass(
        string $blockClass,
        ?ContainerInterface $container,
        array $fallbackTypedServices,
    ): ?BlockInterface {
        $instance = null;
        try {
            $ref = new ReflectionClass($blockClass);
            if ($ref->isInstantiable()) {
                $ctor = $ref->getConstructor();
                $args = $ctor !== null ? $this->buildConstructorArgs($ctor, $container, $fallbackTypedServices) : [];
                if ($args !== null) {
                    /** @var BlockInterface $created */
                    $created = $args === [] ? $ref->newInstance() : $ref->newInstanceArgs($args);
                    $instance = $created;
                }
            }
        } catch (Exception $e) {
            error_log(sprintf('[UnifiedPluginRegistry] Autowire failed for %s: %s', $blockClass, $e->getMessage()));
        }

        return $instance;
    }

    /**
     * @param array<class-string, object> $fallbackTypedServices
     * @return list<mixed>|null
     */
    private function buildConstructorArgs(
        ReflectionMethod $ctor,
        ?ContainerInterface $container,
        array $fallbackTypedServices,
    ): ?array {
        $args = [];
        foreach ($ctor->getParameters() as $param) {
            [$resolved, $value] = $this->resolveParameterValue($param, $container, $fallbackTypedServices);
            if (!$resolved) {
                return null;
            }
            $args[] = $value;
        }

        return $args;
    }

    /**
     * @param array<class-string, object> $fallbackTypedServices
     * @return array{0: bool, 1: mixed}
     */
    private function resolveParameterValue(
        ReflectionParameter $param,
        ?ContainerInterface $container,
        array $fallbackTypedServices,
    ): array {
        $typedMatch = $this->resolveTypedServiceArg($param, $container, $fallbackTypedServices);
        if ($typedMatch !== null) {
            return [true, $typedMatch];
        }
        if ($param->isDefaultValueAvailable()) {
            return [true, $param->getDefaultValue()];
        }

        return [$param->allowsNull(), null];
    }

    /**
     * @param array<class-string, object> $fallbackTypedServices
     */
    private function resolveTypedServiceArg(
        ReflectionParameter $param,
        ?ContainerInterface $container,
        array $fallbackTypedServices,
    ): ?object {
        $type = $param->getType();
        $typeName = ($type instanceof ReflectionNamedType && !$type->isBuiltin()) ? $type->getName() : '';
        if ($typeName === '') {
            return null;
        }
        if (isset($fallbackTypedServices[$typeName])) {
            return $fallbackTypedServices[$typeName];
        }
        $svc = ($container !== null && $container->has($typeName)) ? $container->get($typeName) : null;

        return is_object($svc) ? $svc : null;
    }
}
