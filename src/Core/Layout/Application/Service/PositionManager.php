<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Layout\Domain\Contract\{
    BlockInterface, ConfigurableBlockInterface, LayoutBlockProviderInterface, LayoutRepositoryInterface
};
use App\Core\Api\ApiClientInterface;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Asset\PageAssetCollector;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Plugin\Application\Validator\PluginParameterValidator;
use App\Core\Plugin\Domain\Model\PluginManifest;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use Psr\Container\ContainerInterface;

/**
 * Enterprise Layout Position & Independent Page Plugin Manager Application Service.
 *
 * Resolves and renders dynamic UI block components and `src/Plugins` / `extensions/custom` plugins for
 * layout positions, enforces `vary_by` caching, `chrome` inheritance, and companion modal deduplication.
 */
class PositionManager
{
    /** @var array<string, array{html: string, count: int}> */
    private array $renderedPositionsCache = [];
    /** @var array<string, BlockInterface> */
    private array $registeredInstances = [];
    /** @var array<string, string> */
    private array $companionMarkup = [];
    /** @var array<string, string> */
    private array $bodyStartMarkup = [];

    private readonly PositionSourceAdapter $sourceAdapter;
    private readonly ModuleDisplayConditionEvaluator $evaluator;
    private readonly ModuleCacheManager $cacheManager;
    private readonly ModuleChromeRenderer $chromeRenderer;
    private ?UnifiedPluginRegistry $pluginRegistry;
    private ?PageAssetCollector $assetCollector = null;

    public function __construct(
        LayoutRepositoryInterface|LayoutBlockProviderInterface
            |TierApiClientInterface|ApiClientInterface|PDO|null $source = null,
        private readonly ?ContainerInterface $container = null,
        ?string $tablePrefix = null,
        ?ModuleDisplayConditionEvaluator $evaluator = null,
        ?ModuleCacheManager $cacheManager = null,
        ?ModuleChromeRenderer $chromeRenderer = null,
        ?LayoutBlockProviderInterface $pluginProvider = null,
    ) {
        $this->sourceAdapter = new PositionSourceAdapter($source, $tablePrefix, $pluginProvider);
        $this->evaluator = $evaluator ?? new ModuleDisplayConditionEvaluator();
        $this->cacheManager = $cacheManager ?? new ModuleCacheManager();
        $this->chromeRenderer = $chromeRenderer ?? new ModuleChromeRenderer();
        $this->pluginRegistry = null;
    }

    public function setAssetCollector(?PageAssetCollector $assetCollector): self
    {
        $this->assetCollector = $assetCollector;
        return $this;
    }

    public function setPluginRegistry(?UnifiedPluginRegistry $pluginRegistry): self
    {
        $this->pluginRegistry = $pluginRegistry;
        return $this;
    }

    public function getPluginRegistry(): ?UnifiedPluginRegistry { return $this->pluginRegistry; }

    /** @param array<string, mixed> $options */
    public function hasPosition(string $p, string $themeName = 'authenticated', array $options = []): bool
    {
        return $this->countPosition($p, $themeName, $options) > 0;
    }

    /** @param array<string, mixed> $options */
    public function countPosition(string $expr, string $themeName = 'authenticated', array $options = []): int
    {
        return PositionExpressionEvaluator::evaluate(
            $expr, fn(string $pos): int => $this->evaluateSinglePosition($pos, $themeName, $options)['count']
        );
    }

    /** @param array<string, mixed> $options */
    public function renderPosition(string $pos, string $themeName = 'authenticated', array $options = []): string
    {
        return $this->evaluateSinglePosition($pos, $themeName, $options)['html'];
    }

    public function registerCompanionMarkup(string $companionKey, string $html): void
    {
        if (($k = trim($companionKey)) !== '' && trim($html) !== '') { $this->companionMarkup[$k] ??= $html; }
    }

    public function registerBodyStartMarkup(string $slotKey, string $html): void
    {
        if (($k = trim($slotKey)) !== '' && trim($html) !== '') { $this->bodyStartMarkup[$k] ??= $html; }
    }

    public function renderCompanions(): string { return implode("\n", array_values($this->companionMarkup)); }
    public function renderBodyStart(): string { return implode("\n", array_values($this->bodyStartMarkup)); }
    public function hasConfiguredPlugins(): bool { return $this->sourceAdapter->hasConfiguredPlugins(); }

    /** @param array<string, mixed> $options */
    public function renderPlugin(string $pluginKey, array $options = [], ?string $fallbackBlockClass = null): string
    {
        $row = $this->sourceAdapter->fetchPluginByKey($pluginKey);
        if ($row !== null) {
            $inactive = (isset($row['is_active']) && (int) $row['is_active'] === 0)
                || (isset($row['special_access']) && (int) $row['special_access'] !== 1);

            return $inactive ? '' : $this->renderPluginRow($row, $options);
        }
        $target = $fallbackBlockClass ?? ($this->pluginRegistry?->findByKey($pluginKey)?->blockClass);

        return $target !== null ? (string) ($this->renderBlock($target, $options) ?? '') : '';
    }

    public function registerBlockInstance(string $blockKey, BlockInterface $instance): void
    {
        $clean = trim($blockKey);
        if ($clean !== '') {
            $this->registeredInstances[$clean] = $instance;
            if (str_contains($clean, '\\')) {
                $this->registeredInstances[substr($clean, strrpos($clean, '\\') + 1)] = $instance;
            }
        }
    }

    /** @return list<array<string, mixed>> */
    public function listPluginsForPosition(string $positionCode, string $themeName = '*'): array
    {
        return $this->sourceAdapter->resolvePlugins($positionCode, $themeName);
    }

    /** @param array<string, mixed> $options @return array{html: string, count: int} */
    private function evaluateSinglePosition(string $positionCode, string $themeName, array $options): array
    {
        $renderKey = $positionCode . ':' . $themeName . ':' . $this->hashRuntimeOptions($options);
        if (array_key_exists($renderKey, $this->renderedPositionsCache)) {
            return $this->renderedPositionsCache[$renderKey];
        }
        $result = $this->renderPositionContents($positionCode, $themeName, $options);
        if ($result['count'] === 0) {
            foreach (PositionFallbackResolver::extractFallbackPositions($options, $positionCode) as $fallbackPos) {
                $fallbackResult = $this->renderPositionContents($fallbackPos, $themeName, $options);
                if ($fallbackResult['count'] > 0) {
                    $result = $fallbackResult;
                    break;
                }
            }
        }

        return $this->renderedPositionsCache[$renderKey] = $result;
    }

    /** @param array<string, mixed> $options @return array{html: string, count: int} */
    private function renderPositionContents(string $positionCode, string $themeName, array $options): array
    {
        [$html, $count] = ['', 0];
        foreach ($this->sourceAdapter->resolveBlocks($positionCode, $themeName) as $blockClass) {
            $rendered = $this->renderBlock($blockClass, $options);
            if ($rendered !== null && trim($rendered) !== '') {
                $html .= $rendered;
                ++$count;
            }
        }
        $activeLocale = (string) ($options['current_locale'] ?? $options['language_code'] ?? '*');
        $candidates = [];
        foreach ($this->sourceAdapter->resolvePlugins($positionCode, $themeName) as $pluginRow) {
            $context = is_array($options['context'] ?? null) ? array_merge($options, $options['context']) : $options;
            if ($this->evaluator->shouldDisplay($this->evaluator->buildConditionsFromPluginRow($pluginRow), $context)) {
                $candidates[] = $pluginRow;
            }
        }
        foreach (ModuleDisplayConditionEvaluator::deduplicateByAssociationKey($candidates, $activeLocale) as $row) {
            $renderedPlugin = $this->renderPluginRow($row, $options);
            if (trim($renderedPlugin) !== '') {
                $html .= $renderedPlugin;
                ++$count;
            }
        }

        return ['html' => $html, 'count' => $count];
    }

    /** @param array<string, mixed> $pluginRow @param array<string, mixed> $runtimeOptions */
    private function renderPluginRow(array $pluginRow, array $runtimeOptions): string
    {
        $context = is_array($runtimeOptions['context'] ?? null)
            ? array_merge($runtimeOptions, $runtimeOptions['context'])
            : $runtimeOptions;
        if (!$this->evaluator->shouldDisplay($this->evaluator->buildConditionsFromPluginRow($pluginRow), $context)) {
            return '';
        }

        $manifest = $this->pluginRegistry?->findForRecord($pluginRow);
        $mergedOptions = $this->mergePluginOptions($pluginRow, $runtimeOptions, $manifest);
        $blockClass = trim((string) ($pluginRow['block_class'] ?? ''));
        $manifestClass = $manifest !== null ? $manifest->blockClass : '';
        $targetClass = $blockClass !== '' ? $blockClass : $manifestClass;
        if ($targetClass !== '') {
            return (string) ($this->renderBlock($targetClass, $mergedOptions, $manifest) ?? '');
        }

        $sanitized = HtmlSanitizerService::sanitizeRichText((string) ($pluginRow['content_html'] ?? ''));
        $chrome = (string) ($mergedOptions['chrome'] ?? 'raw');

        return trim($sanitized) !== '' ? $this->chromeRenderer->renderChrome($sanitized, $chrome, $mergedOptions) : '';
    }

    /**
     * @param array<string, mixed> $pluginRow
     * @param array<string, mixed> $runtimeOptions
     * @return array<string, mixed>
     */
    private function mergePluginOptions(
        array $pluginRow,
        array $runtimeOptions,
        ?PluginManifest $manifest = null,
    ): array {
        $rawJson = (string) ($pluginRow['params_json'] ?? $pluginRow['config_json'] ?? '');
        $decodedRaw = $rawJson !== '' ? json_decode($rawJson, true) : null;
        $dbChrome = trim((string) ($pluginRow['chrome'] ?? 'inherited'));
        $contentHtml = trim((string) ($pluginRow['content_html'] ?? ''));
        $showTitle = !isset($pluginRow['show_title']) || (int) $pluginRow['show_title'] === 1;
        $baseOpts = [
            'widget_id'       => isset($pluginRow['id']) ? (int) $pluginRow['id'] : null,
            'widget_key'      => (string) ($pluginRow['widget_key'] ?? ''),
            'title'           => $showTitle ? (string) ($pluginRow['title'] ?? '') : '',
            'show_title'      => $showTitle,
            'module_tag'      => (string) ($pluginRow['module_tag'] ?? 'div'),
            'heading_tag'     => (string) ($pluginRow['heading_tag'] ?? 'h3'),
            'header_class'    => (string) ($pluginRow['header_class'] ?? ''),
            'css_classes'     => (string) ($pluginRow['css_classes'] ?? ''),
            'display_variant' => (string) ($pluginRow['display_variant'] ?? 'default'),
            'position_code'   => (string) ($pluginRow['position_code'] ?? ''),
        ];
        $merged = array_merge($baseOpts, is_array($decodedRaw) ? $decodedRaw : [], $runtimeOptions);
        if ($contentHtml !== '') {
            $merged['content_html'] = $merged['html'] = $contentHtml;
        }
        $fallbackChrome = ($manifest !== null && $manifest->defaultChrome !== 'inherited')
            ? $manifest->defaultChrome
            : (string) ($runtimeOptions['chrome'] ?? 'raw');
        $merged['chrome'] = ($dbChrome !== '' && $dbChrome !== 'inherited') ? $dbChrome : $fallbackChrome;

        return $merged;
    }

    /** @param array<string, mixed> $options */
    private function renderBlock(
        string $blockClass,
        array $options,
        ?PluginManifest $manifest = null,
    ): ?string {
        $resolvedManifest = $manifest
            ?? $this->pluginRegistry?->findByBlockClass($blockClass)
            ?? $this->pluginRegistry?->findByKey($blockClass);
        $effectiveClass = $resolvedManifest !== null ? $resolvedManifest->blockClass : $blockClass;
        $block = $this->resolveBlockObject($effectiveClass);
        if ($block === null) {
            return null;
        }

        $result = null;
        try {
            $result = $this->executeBlockWithCache($block, $effectiveClass, $options, $resolvedManifest);
        } catch (Exception $e) {
            error_log('Layout block rendering failed: ' . $e->getMessage());
        }

        return $result;
    }

    private function resolveBlockObject(string $blockClass): ?BlockInterface
    {
        $shortKey = str_contains($blockClass, '\\')
            ? substr($blockClass, strrpos($blockClass, '\\') + 1)
            : $blockClass;
        $candidate = $this->registeredInstances[$blockClass]
            ?? $this->registeredInstances[$shortKey]
            ?? $this->pluginRegistry?->resolveBlockInstance($blockClass, $this->container);
        if ($candidate !== null) {
            return $candidate;
        }
        $resolved = $this->canResolveBlockFromContainer($blockClass) ? $this->container?->get($blockClass) : null;

        return $resolved instanceof BlockInterface ? $resolved : null;
    }

    private function canResolveBlockFromContainer(string $blockClass): bool
    {
        return class_exists($blockClass)
            && is_subclass_of($blockClass, BlockInterface::class)
            && $this->container !== null
            && $this->container->has($blockClass);
    }

    /** @param array<string, mixed> $options */
    private function executeBlockWithCache(
        BlockInterface $block,
        string $blockClass,
        array $options,
        ?PluginManifest $manifest,
    ): ?string {
        $mergedOptions = PluginParameterValidator::sanitizeIfDeclared(
            $manifest,
            $block instanceof ConfigurableBlockInterface
                ? array_merge($block->getDefaultOptions(), $options)
                : $options
        );
        $context = is_array($options['context'] ?? null) ? array_merge($options, $options['context']) : $options;
        if ($block instanceof ConfigurableBlockInterface
            && !$this->evaluator->shouldDisplay($block->getDisplayConditions(), $context)
        ) {
            return null;
        }

        $policy = $this->resolveEffectiveCachePolicy($block, $manifest);
        $variant = (string) ($mergedOptions['variant'] ?? $mergedOptions['display_variant'] ?? 'default');
        $cacheKey = $this->cacheManager->buildKey($blockClass, $variant, $mergedOptions, $policy, $context);
        $cached = $cacheKey !== null ? $this->cacheManager->get($cacheKey) : null;
        if ($cached !== null) {
            if ($manifest !== null) { $this->assetCollector?->enqueuePluginManifest($manifest); }
            return $cached;
        }
        $rendered = $block->render($mergedOptions + $this->runtimeHooks());
        $chromeMode = (string) ($mergedOptions['chrome'] ?? 'raw');
        $output = $rendered !== '' ? $this->chromeRenderer->renderChrome($rendered, $chromeMode, $mergedOptions) : '';
        if ($output !== '') {
            if ($manifest !== null) { $this->assetCollector?->enqueuePluginManifest($manifest); }
            if ($cacheKey !== null) { $this->cacheManager->set($cacheKey, $output, $policy['ttl'], $policy['tags']); }
        }

        return $output;
    }

    /** @return array{mode: string, ttl: int, tags: list<string>, vary_by?: list<string>} */
    private function resolveEffectiveCachePolicy(BlockInterface $block, ?PluginManifest $manifest): array
    {
        if (!$block instanceof ConfigurableBlockInterface) {
            return $manifest !== null
                ? $manifest->cachePolicy
                : ['mode' => 'none', 'ttl' => 0, 'vary_by' => [], 'tags' => []];
        }
        $policy = $block->getCachePolicy();
        if ($manifest !== null && $policy['mode'] === 'none' && $manifest->cachePolicy['mode'] !== 'none') {
            return $manifest->cachePolicy;
        }
        if ($manifest !== null && $manifest->cachePolicy['vary_by'] !== []) {
            $policy['vary_by'] = $manifest->cachePolicy['vary_by'];
        }

        return $policy;
    }

    /** @return array<string, mixed> */
    private function runtimeHooks(): array
    {
        return [
            'register_companion'  => $this->registerCompanionMarkup(...),
            'register_body_start' => $this->registerBodyStartMarkup(...),
        ];
    }

    /** @param array<string, mixed> $options */
    private function hashRuntimeOptions(array $options): string
    {
        return $options === []
            ? 'empty'
            : hash('sha256', (string) json_encode($this->normalizeForHash($options), JSON_UNESCAPED_SLASHES));
    }

    private function normalizeForHash(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value);
            return array_map($this->normalizeForHash(...), $value);
        }

        return is_object($value) ? 'obj:' . $value::class . ':' . spl_object_id($value) : $value;
    }
}
