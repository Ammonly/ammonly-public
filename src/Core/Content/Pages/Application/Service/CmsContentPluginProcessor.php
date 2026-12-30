<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Pages\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Asset\PageAssetCollector;
use App\Core\Content\Application\Service\CmsRichMediaParser;
use App\Core\Layout\Application\Service\PositionManager;
use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Plugin\Application\Validator\PluginParameterValidator;
use App\Core\Plugin\Domain\Model\PluginManifest;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Content\Settings\Application\Service\CmsTokenResolver;
use Psr\Container\ContainerInterface;

/**
 * CMS Content Plugin Shortcode Processor (`{{ plugin:... }}`, `{{ widget:... }}`, `{{ position:... }}`).
 */
final class CmsContentPluginProcessor
{
    private const string REGEX_WIDGET_TAG = '/\{\{\s*(?:widget|plugin):(\w+)((?:\s+[^}]*)?)\s*\}\}/i';
    private const string REGEX_POSITION_TAG =
        '/(?:\{\{\s*position:([a-z0-9_-]+)\s*\}\}|\{\s*loadposition\s+([a-z0-9_-]+)\s*\})/i';
    private const string REGEX_LOADMODULE_TAG = '/\{\s*loadmodule\s+([a-z0-9_-]+)\s*\}/i';
    private const array BUILTIN_FALLBACK_KEYS = [
        'latest_articles'   => true,
        'featured_products' => true,
        'categories_tree'   => true,
        'custom_html'       => true,
    ];

    /** @var array<string, BlockInterface> */
    private array $widgetRegistry = [];
    private ?UnifiedPluginRegistry $pluginRegistry = null;
    private ?PageAssetCollector $assetCollector = null;
    private ?ContainerInterface $pluginContainer = null;

    /**
     * @param array<string, BlockInterface> $customWidgets
     */
    public function __construct(
        private readonly ?CmsPageService $pageService = null,
        private readonly ?CmsCatalogService $catalogService = null,
        private readonly ?PositionManager $positionManager = null,
        array $customWidgets = [],
        private readonly ?\Closure $positionRenderer = null,
        private readonly ?CmsTokenResolver $tokenResolver = null,
        private readonly TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
        private readonly ?CmsRichMediaParser $richMediaParser = null,
    ) {
        foreach ($customWidgets as $alias => $block) {
            $this->registerWidget((string) $alias, $block);
        }
    }

    public function setPluginAssetTracking(
        ?UnifiedPluginRegistry $pluginRegistry,
        ?PageAssetCollector $assetCollector,
        ?ContainerInterface $pluginContainer = null,
    ): self {
        $this->pluginRegistry = $pluginRegistry;
        $this->assetCollector = $assetCollector;
        $this->pluginContainer = $pluginContainer;

        return $this;
    }

    public function richMediaParser(): CmsRichMediaParser
    {
        return $this->richMediaParser ?? new CmsRichMediaParser();
    }

    /**
     * Registers a custom widget block under a shortcode alias.
     */
    public function registerWidget(string $alias, BlockInterface $block): void
    {
        $cleanAlias = strtolower(trim($alias));
        if ($cleanAlias !== '') {
            $this->widgetRegistry[$cleanAlias] = $block;
        }
    }

    /**
     * Processes inline `{{ video:... }}`, `{{ widget:... }}`, and `{{ position:... }}` tags inside HTML content
     * while shielding `<pre>` and `<code>` blocks from shortcode/token expansion.
     *
     * @param array<string, mixed> $contextOptions
     */
    public function process(string $contentHtml, array $contextOptions = []): string
    {
        if (!str_contains($contentHtml, "\x7B")) {
            return $contentHtml;
        }

        $parser = $this->richMediaParser();
        $shielded = $parser->shieldCodeBlocks($contentHtml);
        $processedVideos = $parser->renderVideoShortcodes($shielded['html']);
        $processedWidgets = $this->replaceWidgetTags($processedVideos, $contextOptions);
        $processedPositions = $this->replacePositionTags($processedWidgets, $contextOptions);
        $processedModules = $this->replaceLoadModuleTags($processedPositions, $contextOptions);
        $tokenResolver = ($contextOptions['token_resolver'] ?? null) instanceof CmsTokenResolver
            ? $contextOptions['token_resolver']
            : ($this->tokenResolver ?? new CmsTokenResolver());

        return $parser->restoreCodeBlocks($tokenResolver->resolve($processedModules), $shielded['placeholders']);
    }

    /** @param array<string, mixed> $contextOptions */
    private function replaceWidgetTags(string $contentHtml, array $contextOptions): string
    {
        return (string) preg_replace_callback(
            self::REGEX_WIDGET_TAG,
            fn(array $m): string => $this->dispatchShortcodeTag(
                strtolower($m[1]),
                array_merge($contextOptions, $this->parseAttributes($m[2])),
            ),
            $contentHtml,
        );
    }

    /** @param array<string, mixed> $merged */
    private function dispatchShortcodeTag(string $alias, array $merged): string
    {
        $manifest = $this->pluginRegistry?->findByShortcode($alias) ?? $this->pluginRegistry?->findByKey($alias);
        $safeOpts = PluginParameterValidator::sanitizeIfDeclared($manifest, $merged);
        $block = $this->widgetRegistry[$alias] ?? $this->resolveManifestShortcodeBlock($manifest);
        $rendered = $block !== null ? $block->render($safeOpts) : $this->renderBuiltInWidget($alias, $safeOpts);
        if ($rendered !== '' && $manifest !== null) {
            $this->assetCollector?->enqueuePluginManifest($manifest);
        }

        return $rendered;
    }

    private function resolveManifestShortcodeBlock(?PluginManifest $manifest): ?BlockInterface
    {
        if ($manifest === null || !$manifest->shortcodeEnabled || $this->pluginRegistry === null) {
            return null;
        }

        return $this->pluginRegistry->resolveBlockInstance(
            $manifest->key,
            $this->pluginContainer,
            $this->buildFallbackTypedServices(),
        );
    }

    /** @param array<string, mixed> $contextOptions */
    private function replacePositionTags(string $contentHtml, array $contextOptions): string
    {
        return (string) preg_replace_callback(
            self::REGEX_POSITION_TAG,
            function (array $matches) use ($contextOptions): string {
                $positionCode = trim($matches[1] !== '' ? $matches[1] : ($matches[2] ?? ''));
                if ($this->positionRenderer !== null) {
                    return (string) ($this->positionRenderer)($positionCode, $contextOptions);
                }
                if ($this->positionManager === null) {
                    return '';
                }

                return $this->positionManager->renderPosition($positionCode, 'cms', $contextOptions);
            },
            $contentHtml,
        );
    }

    /** @param array<string, mixed> $contextOptions */
    private function replaceLoadModuleTags(string $contentHtml, array $contextOptions): string
    {
        return (string) preg_replace_callback(
            self::REGEX_LOADMODULE_TAG,
            function (array $matches) use ($contextOptions): string {
                $alias = strtolower(trim($matches[1]));
                if (isset($this->widgetRegistry[$alias])) {
                    return $this->widgetRegistry[$alias]->render($contextOptions);
                }

                return $this->renderBuiltInWidget($alias, $contextOptions);
            },
            $contentHtml,
        );
    }

    /** @param array<string, mixed> $options */
    private function renderBuiltInWidget(string $alias, array $options): string
    {
        if (!isset(self::BUILTIN_FALLBACK_KEYS[$alias])) {
            return '';
        }
        $registry = $this->pluginRegistry ?? UnifiedPluginRegistry::forProject(TierRegistry::getRootDir(), 'cms');
        $block = $registry->resolveBlockInstance($alias, $this->pluginContainer, $this->buildFallbackTypedServices());
        if ($block === null) {
            return '';
        }
        $effectiveOptions = $alias === 'latest_articles'
            ? ($options + ['include_static_pages' => $options['include_static_pages'] ?? true])
            : $options;

        return $block->render($effectiveOptions);
    }

    /** @return array<class-string, object> */
    private function buildFallbackTypedServices(): array
    {
        $services = [TierVisibilityAccessPolicy::class => $this->viewAccessPolicy];
        if ($this->pageService !== null) {
            $services[CmsPageService::class] = $this->pageService;
        }
        if ($this->catalogService !== null) {
            $services[CmsCatalogService::class] = $this->catalogService;
        }

        return $services;
    }

    /** @return array<string, mixed> */
    private function parseAttributes(string $rawParams): array
    {
        $attributes = [];
        $decoded = html_entity_decode($rawParams, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($decoded) === '') {
            return $attributes;
        }

        $pattern = '/([a-z0-9_]+)=(?:"([^"]*)"|\'([^\']*)\'|(\S+))/i';
        if (preg_match_all($pattern, $decoded, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $key = strtolower($match[1]);
                $val = $this->extractMatchedAttrValue($match);
                $attributes[$key] = is_numeric($val) ? (int) $val : $val;
            }
        }

        return $attributes;
    }

    /** @param array<int, string> $match */
    private function extractMatchedAttrValue(array $match): string
    {
        if ($match[2] !== '') {
            return $match[2];
        }

        return $match[3] !== '' ? $match[3] : ($match[4] ?? '');
    }
}
