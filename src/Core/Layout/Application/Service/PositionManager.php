<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Layout\Domain\Contract\{
    BlockInterface, ConfigurableBlockInterface, LayoutBlockProviderInterface, LayoutRepositoryInterface,
};
use App\Core\Layout\Infrastructure\Repository\SqlLayoutRepository;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;
use Psr\Container\ContainerInterface;

/**
 * Enterprise Layout Position & UI/CMS Plugin Manager Application Service.
 * Resolves and renders dynamic UI block components and CMS plugins for layout positions,
 * supports `countPosition()` boolean/arithmetic expressions, enforces `chrome` inheritance,
 * and collects deduplicated companion modals/drawers for rendering before `</body>`.
 */
class PositionManager
{
    /** @var array<string, array<int, string>> */
    private array $blocksCache = [];
    /** @var array<string, list<array<string, mixed>>> */
    private array $pluginsCache = [];
    /** @var array<string, array{html: string, count: int}> */
    private array $renderedPositionsCache = [];
    /** @var array<string, BlockInterface> */
    private array $registeredInstances = [];
    /** @var array<string, string> */
    private array $companionMarkup = [];
    /** @var array<string, string> */
    private array $bodyStartMarkup = [];
    private readonly LayoutRepositoryInterface|LayoutBlockProviderInterface
        |TierApiClientInterface|ApiClientInterface|null $source;
    private readonly ModuleDisplayConditionEvaluator $evaluator;
    private readonly ModuleCacheManager $cacheManager;
    private readonly ModuleChromeRenderer $chromeRenderer;

    public function __construct(
        LayoutRepositoryInterface|LayoutBlockProviderInterface
            |TierApiClientInterface|ApiClientInterface|PDO|null $source = null,
        private readonly ?ContainerInterface $container = null, ?string $tablePrefix = null,
        ?ModuleDisplayConditionEvaluator $evaluator = null, ?ModuleCacheManager $cacheManager = null,
        ?ModuleChromeRenderer $chromeRenderer = null,
        private readonly ?LayoutBlockProviderInterface $pluginProvider = null,
    ) {
        $this->source = $source instanceof PDO
            ? new SqlLayoutRepository($source, $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix()) : $source;
        $this->evaluator = $evaluator ?? new ModuleDisplayConditionEvaluator();
        $this->cacheManager = $cacheManager ?? new ModuleCacheManager();
        $this->chromeRenderer = $chromeRenderer ?? new ModuleChromeRenderer();
    }

    /** @param array<string, mixed> $options */
    public function hasPosition(string $positionCode, string $themeName = 'authenticated', array $options = []): bool
    {
        return $this->countPosition($positionCode, $themeName, $options) > 0;
    }

    /** @param array<string, mixed> $options */
    public function countPosition(string $expression, string $themeName = 'authenticated', array $options = []): int
    {
        return PositionExpressionEvaluator::evaluate(
            $expression,
            fn(string $singlePos): int => $this->evaluateSinglePosition($singlePos, $themeName, $options)['count']
        );
    }

    /** @param array<string, mixed> $options */
    public function renderPosition(
        string $positionCode, string $themeName = 'authenticated', array $options = [],
    ): string {
        return $this->evaluateSinglePosition($positionCode, $themeName, $options)['html'];
    }

    public function registerCompanionMarkup(string $companionKey, string $html): void
    {
        if (($k = trim($companionKey)) !== '' && trim($html) !== '') {
            $this->companionMarkup[$k] ??= $html;
        }
    }

    public function registerBodyStartMarkup(string $slotKey, string $html): void
    {
        if (($k = trim($slotKey)) !== '' && trim($html) !== '') {
            $this->bodyStartMarkup[$k] ??= $html;
        }
    }

    public function renderCompanions(): string { return implode("\n", array_values($this->companionMarkup)); }
    public function renderBodyStart(): string { return implode("\n", array_values($this->bodyStartMarkup)); }

    public function hasConfiguredPlugins(): bool
    {
        $provider = $this->pluginProvider ?? $this->source;
        if ($provider instanceof LayoutRepositoryInterface) {
            return $provider->hasConfiguredWidgets();
        }
        return $provider !== null && method_exists($provider, 'hasConfiguredPluginsInDb')
            && $provider->hasConfiguredPluginsInDb() === true;
    }

    /** @param array<string, mixed> $options */
    public function renderPlugin(string $pluginKey, array $options = [], ?string $fallbackBlockClass = null): string
    {
        $row = $this->fetchPluginByKey($pluginKey);
        if ($row !== null) {
            $inactive = (isset($row['is_active']) && (int) $row['is_active'] === 0)
                || (isset($row['special_access']) && (int) $row['special_access'] !== 1);
            return $inactive ? '' : $this->renderPluginRow($row, $options);
        }
        return $fallbackBlockClass !== null ? (string) ($this->renderBlock($fallbackBlockClass, $options) ?? '') : '';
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
        $html = '';
        $count = 0;
        foreach ($this->resolveBlocks($positionCode, $themeName) as $blockClass) {
            $rendered = $this->renderBlock($blockClass, $options);
            if ($rendered !== null && trim($rendered) !== '') {
                $html .= $rendered;
                ++$count;
            }
        }
        $activeLocale = (string) ($options['current_locale'] ?? $options['language_code'] ?? '*');
        $candidates = [];
        foreach ($this->resolvePlugins($positionCode, $themeName) as $pluginRow) {
            $context = is_array($options['context'] ?? null)
                ? array_merge($options, $options['context']) : $options;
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

    /** @return list<array<string, mixed>> */
    public function listPluginsForPosition(string $positionCode, string $themeName = '*'): array
    {
        return $this->resolvePlugins($positionCode, $themeName);
    }

    /** @param array<string, mixed> $pluginRow @param array<string, mixed> $runtimeOptions */
    private function renderPluginRow(array $pluginRow, array $runtimeOptions): string
    {
        /** @var array<string, mixed> $context */
        $context = is_array($runtimeOptions['context'] ?? null)
            ? array_merge($runtimeOptions, $runtimeOptions['context'])
            : $runtimeOptions;
        if (!$this->evaluator->shouldDisplay($this->evaluator->buildConditionsFromPluginRow($pluginRow), $context)) {
            return '';
        }

        $mergedOptions = $this->mergePluginOptions($pluginRow, $runtimeOptions);
        $blockClass = trim((string) ($pluginRow['block_class'] ?? ''));
        if ($blockClass !== '') {
            return (string) ($this->renderBlock($blockClass, $mergedOptions) ?? '');
        }

        $sanitized = HtmlSanitizerService::sanitizeRichText((string) ($pluginRow['content_html'] ?? ''));
        $chrome = (string) ($mergedOptions['chrome'] ?? 'raw');
        return trim($sanitized) !== '' ? $this->chromeRenderer->renderChrome($sanitized, $chrome, $mergedOptions) : '';
    }

    /** @param array<string, mixed> $pluginRow @param array<string, mixed> $runtimeOptions */
    private function mergePluginOptions(array $pluginRow, array $runtimeOptions): array
    {
        $rawJson = (string) ($pluginRow['params_json'] ?? $pluginRow['config_json'] ?? '');
        $decodedRaw = $rawJson !== '' ? json_decode($rawJson, true) : null;
        $dbChrome = trim((string) ($pluginRow['chrome'] ?? 'inherited'));
        $contentHtml = trim((string) ($pluginRow['content_html'] ?? ''));
        $showTitle = !isset($pluginRow['show_title']) || (int) $pluginRow['show_title'] === 1;
        $baseOpts = [
            'widget_id' => isset($pluginRow['id']) ? (int) $pluginRow['id'] : null,
            'widget_key' => (string) ($pluginRow['widget_key'] ?? ''),
            'title' => $showTitle ? (string) ($pluginRow['title'] ?? '') : '',
            'show_title' => $showTitle,
            'module_tag' => (string) ($pluginRow['module_tag'] ?? 'div'),
            'heading_tag' => (string) ($pluginRow['heading_tag'] ?? 'h3'),
            'header_class' => (string) ($pluginRow['header_class'] ?? ''),
            'css_classes' => (string) ($pluginRow['css_classes'] ?? ''),
            'display_variant' => (string) ($pluginRow['display_variant'] ?? 'default'),
            'position_code' => (string) ($pluginRow['position_code'] ?? ''),
        ];
        $merged = array_merge($baseOpts, is_array($decodedRaw) ? $decodedRaw : [], $runtimeOptions);
        if ($contentHtml !== '') {
            $merged['content_html'] = $merged['html'] = $contentHtml;
        }
        $merged['chrome'] = ($dbChrome !== '' && $dbChrome !== 'inherited')
            ? $dbChrome : (string) ($runtimeOptions['chrome'] ?? 'raw');

        return $merged;
    }

    /** @return array<int, string> */
    private function resolveBlocks(string $positionCode, string $themeName): array
    {
        $cacheKey = "{$positionCode}:{$themeName}";
        if (isset($this->blocksCache[$cacheKey])) {
            return $this->blocksCache[$cacheKey];
        }
        if ($this->source === null) {
            return [];
        }

        try {
            if ($this->source instanceof LayoutRepositoryInterface) {
                $blockClasses = $this->source->findBlocksForPosition($positionCode, $themeName);
            } elseif ($this->source instanceof LayoutBlockProviderInterface) {
                $blockClasses = $this->source->fetchPositionBlocksFromDb($positionCode, $themeName);
            } elseif ($this->source instanceof TierApiClientInterface) {
                $tier = (new TierPrefixResolver())->resolveTier();
                $res = $this->source->get(
                    $tier, '/layout/positions/' . $positionCode, ['theme' => $themeName], ApiPlane::User
                );
                /** @var array<int, string> $blockClasses */
                $blockClasses = (array) ($res->data['blocks'] ?? $res->data);
            } else {
                $res = $this->source->get('/api/v1/layout/positions/' . $positionCode, ['theme' => $themeName]);
                /** @var array<int, string> $blockClasses */
                $blockClasses = (array) ($res['blocks'] ?? []);
            }
        } catch (Exception $e) {
            error_log('Layout position block resolution failed: ' . $e->getMessage());
            $blockClasses = [];
        }

        return $this->blocksCache[$cacheKey] = $blockClasses;
    }

    /** @return list<array<string, mixed>> */
    private function resolvePlugins(string $positionCode, string $themeName = '*'): array
    {
        $cacheKey = "{$positionCode}:{$themeName}";
        if (isset($this->pluginsCache[$cacheKey])) {
            return $this->pluginsCache[$cacheKey];
        }
        $provider = $this->pluginProvider ?? $this->source;
        if ($provider instanceof LayoutRepositoryInterface) {
            return $this->pluginsCache[$cacheKey] = $provider->findPluginsForPosition($positionCode, $themeName);
        }
        /** @var list<array<string, mixed>> $plugins */
        $plugins = ($provider !== null && method_exists($provider, 'fetchPositionPluginsFromDb'))
            ? $provider->fetchPositionPluginsFromDb($positionCode, $themeName) : [];

        return $this->pluginsCache[$cacheKey] = $plugins;
    }

    /** @return array<string, mixed>|null */
    private function fetchPluginByKey(string $pluginKey): ?array
    {
        $provider = $this->pluginProvider ?? $this->source;
        if ($provider instanceof LayoutRepositoryInterface) {
            return $provider->findPluginByKey($pluginKey);
        }

        return ($provider !== null && method_exists($provider, 'fetchPluginByKeyFromDb'))
            ? $provider->fetchPluginByKeyFromDb($pluginKey) : null;
    }

    /** @param array<string, mixed> $options */
    private function renderBlock(string $blockClass, array $options): ?string
    {
        $shortKey = str_contains($blockClass, '\\')
            ? substr($blockClass, strrpos($blockClass, '\\') + 1)
            : $blockClass;
        $registered = $this->registeredInstances[$blockClass] ?? $this->registeredInstances[$shortKey] ?? null;
        if ($registered === null && !$this->canResolveBlockFromContainer($blockClass)) {
            return null;
        }

        $result = null;
        try {
            /** @var mixed $block */
            $block = $registered ?? $this->container?->get($blockClass);
            if ($block instanceof ConfigurableBlockInterface) {
                $result = $this->renderConfigurableBlock($block, $blockClass, $options);
            } elseif ($block instanceof BlockInterface) {
                $rendered = $block->render($options + $this->runtimeHooks());
                $chrome = (string) ($options['chrome'] ?? 'raw');
                $result = $this->chromeRenderer->renderChrome($rendered, $chrome, $options);
            }
        } catch (Exception $e) {
            error_log('Layout block rendering failed: ' . $e->getMessage());
        }

        return $result;
    }

    private function canResolveBlockFromContainer(string $blockClass): bool
    {
        return class_exists($blockClass) && is_subclass_of($blockClass, BlockInterface::class)
            && $this->container !== null && $this->container->has($blockClass);
    }

    /** @param array<string, mixed> $options */
    private function renderConfigurableBlock(
        ConfigurableBlockInterface $block, string $blockClass, array $options,
    ): ?string {
        $mergedOptions = array_merge($block->getDefaultOptions(), $options);
        /** @var array<string, mixed> $context */
        $context = is_array($options['context'] ?? null) ? array_merge($options, $options['context']) : $options;
        if (!$this->evaluator->shouldDisplay($block->getDisplayConditions(), $context)) {
            return null;
        }
        $policy = $block->getCachePolicy();
        $cacheKey = $this->cacheManager->buildKey(
            $blockClass, (string) ($mergedOptions['variant'] ?? 'default'), $mergedOptions, $policy, $context
        );
        $cached = $cacheKey !== null ? $this->cacheManager->get($cacheKey) : null;
        if ($cached !== null) {
            return $cached;
        }
        $rendered = $block->render($mergedOptions + $this->runtimeHooks());
        $output = '';
        if ($rendered !== '') {
            $output = $this->chromeRenderer->renderChrome(
                $rendered, (string) ($mergedOptions['chrome'] ?? 'raw'), $mergedOptions
            );
            if ($cacheKey !== null) {
                $this->cacheManager->set($cacheKey, $output, $policy['ttl'], $policy['tags']);
            }
        }
        return $output;
    }
    /** @return array<string, mixed> */
    private function runtimeHooks(): array
    {
        return ['register_companion' => $this->registerCompanionMarkup(...),
            'register_body_start' => $this->registerBodyStartMarkup(...)];
    }
    /** @param array<string, mixed> $options */
    private function hashRuntimeOptions(array $options): string
    {
        return $options === [] ? 'empty'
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
