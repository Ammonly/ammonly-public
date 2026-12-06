<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Template\Infrastructure\Repository\SqlViewTemplateRepository;
use PDO;

/**
 * Resolves the active ViewTemplate, physical package Twig hierarchy, and Style Preset for any
 * Menu Item Type, CMS Article, or Shop Storefront route.
 *
 * @phpstan-type ResolvedViewTpl array{
 *     template_id: int|null, code: string, twig_template: string, layout_mode: string,
 *     sidebar_position: string, widgets_enabled: bool, style_config: array<string, mixed>
 * }
 * @phpstan-type ResolvedStorefrontTheme array{
 *     template_id: int|null, code: string, name: string, package_code: string,
 *     theme_slug: string|null, version_hash: string, is_active: bool, twig_template: string,
 *     layout_mode: string, sidebar_position: string, widgets_enabled: bool,
 *     style_config: array<string, mixed>
 * }
 * @package App\Core\Template\Application\Service
 */
final class ViewTemplateResolverService implements ResettableCacheInterface
{
    public const string STOREFRONT_THEME_TYPE = 'storefront_theme';
    private const string DEFAULT_LAYOUT_TWIG = 'shop/layout.twig';
    private static int $globalGeneration = 0;
    private int $cacheGeneration = 0;
    private const string TWIG_TEMPLATE_PATTERN = '/^[a-z0-9_\/-]+\.twig$/i';
    private const string FONT_FAMILY_PATTERN = '/^[a-z0-9_,\s"\'-]{1,80}$/i';

    private const array DEFAULT_TWIG_MAP = [
        'storefront_theme' => self::DEFAULT_LAYOUT_TWIG, 'single_article' => 'shop/page.twig',
        'landing_page' => 'cms/landing_page.twig', 'category_blog' => 'shop/cms/category_blog.twig',
        'category_list' => 'shop/cms/category_list.twig', 'category_tree_hub' => 'shop/cms/category_tree_hub.twig',
        'category_faq' => 'cms/category_faq.twig', 'featured_articles' => 'shop/cms/featured_articles.twig',
        'tagged_items' => 'cms/tagged_items.twig', 'archived_articles' => 'cms/archived_articles.twig',
        'contact_card' => 'cms/contact_card.twig', 'directory_cards' => 'cms/directory_cards.twig',
        'smart_search' => 'shop/search.twig', 'shop_home' => 'shop/home.twig',
        'shop_catalog' => 'shop/catalog.twig', 'shop_category' => 'shop/category.twig',
        'shop_product' => 'shop/product.twig', 'shop_service' => 'shop/service.twig',
        'shop_services' => 'shop/services.twig',
        'shop_cart' => 'shop/cart.twig', 'shop_checkout' => 'shop/checkout.twig',
        'shop_order_confirmation' => 'shop/order_confirmation.twig', 'shop_orders' => 'shop/account/orders.twig',
        'shop_account' => 'shop/account/dashboard.twig',
    ];

    private const array DEFAULT_STYLE_CONFIG = [
        'theme_mode' => 'dark', 'container_size' => 'container-xl', 'header_variant' => 'standard',
        'show_breadcrumbs' => true, 'show_sidebar' => true, 'show_stepper' => true, 'columns' => 2,
    ];

    private readonly SqlViewTemplateRepository $repository;
    private readonly StorefrontPackageTemplateResolver $packageResolver;

    /** @var array<string, array<string, mixed>> */
    private array $resolvedCache = [];

    /** @var array<string, mixed>|null */
    private ?array $activeRequestTheme = null;

    public static function resetMemoryState(): void
    {
        ++self::$globalGeneration;
        SqlViewTemplateRepository::resetMemoryState();
    }

    public function __construct(
        PDO|SqlViewTemplateRepository|null $repositoryOrPdo = null,
        ?StorefrontPackageTemplateResolver $packageResolver = null
    ) {
        $this->repository = $repositoryOrPdo instanceof SqlViewTemplateRepository
            ? $repositoryOrPdo
            : new SqlViewTemplateRepository($repositoryOrPdo);
        $this->packageResolver = $packageResolver ?? new StorefrontPackageTemplateResolver();
        $this->cacheGeneration = self::$globalGeneration;
        RuntimeMemoryRegistry::register(self::class);
    }

    public function getPackageResolver(): StorefrontPackageTemplateResolver
    {
        return $this->packageResolver;
    }

    /** @return ResolvedViewTpl */
    public function resolveViewTemplate(string $targetType, ?int $explicitTemplateId = null): array
    {
        $this->syncGeneration();
        $cacheKey = $targetType . ':' . (string) ($explicitTemplateId ?? 'default');
        if (isset($this->resolvedCache[$cacheKey])) {
            /** @var ResolvedViewTpl */
            return $this->resolvedCache[$cacheKey];
        }

        $fallbackTwig = self::DEFAULT_TWIG_MAP[$targetType] ?? 'shop/page.twig';
        $row = ($explicitTemplateId !== null && $explicitTemplateId > 0)
            ? $this->repository->findActiveById($explicitTemplateId)
            : null;
        if (is_array($row) && ($row['view_type'] ?? '') !== '' && $row['view_type'] !== $targetType) {
            $row = null;
        }
        $row ??= $this->repository->findDefaultActiveByType($targetType);

        [$baseStyle, $themePkg, $themePreset] = $this->resolveInheritedThemeMeta($targetType);
        if ($row === null) {
            $fullTypes = [
                'shop_order_confirmation', 'featured_articles', 'shop_home',
                'landing_page', 'tagged_items', 'directory_cards', self::STOREFRONT_THEME_TYPE,
            ];
            $fallbackLayout = in_array($targetType, $fullTypes, true) ? 'full_width' : 'two_columns_8_4';

            return $this->resolvedCache[$cacheKey] = [
                'template_id' => null, 'code' => 'default_' . $targetType,
                'twig_template' => $this->packageResolver->resolve($fallbackTwig, $themePkg, $themePreset),
                'layout_mode' => $fallbackLayout, 'sidebar_position' => $this->resolveSidebarPosition($fallbackLayout),
                'widgets_enabled' => true, 'style_config' => $baseStyle,
            ];
        }

        $rawTwig = $this->sanitizeTwigTemplatePath($row['twig_template'] ?? null, $fallbackTwig);
        $twigTemplate = $rawTwig === $fallbackTwig
            ? $this->packageResolver->resolve($rawTwig, $themePkg, $themePreset)
            : $rawTwig;
        $layoutMode = (string) ($row['layout_mode'] ?? 'two_columns_8_4');
        $styleConfig = $this->buildStyleConfig(
            $row, $layoutMode, $baseStyle, $targetType === self::STOREFRONT_THEME_TYPE
        );

        return $this->resolvedCache[$cacheKey] = [
            'template_id'      => (int) $row['id'],
            'code'             => (string) ($row['code'] ?? 'default'),
            'twig_template'    => $twigTemplate,
            'layout_mode'      => $layoutMode,
            'sidebar_position' => (string) (
                $styleConfig['sidebar_position'] ?? $this->resolveSidebarPosition($layoutMode)
            ),
            'widgets_enabled'  => (bool) ($row['widgets_enabled'] ?? true),
            'style_config'     => $styleConfig,
        ];
    }

    /** @return ResolvedStorefrontTheme */
    public function resolveStorefrontTheme(
        ?int $explicitId = null,
        ?string $explicitCode = null,
        bool $allowDraftPreview = false
    ): array {
        $this->syncGeneration();
        $cacheKey = '__theme__:' . (string) ($explicitId ?? 0) . ':'
            . trim((string) $explicitCode) . ':' . ($allowDraftPreview ? '1' : '0');
        if (isset($this->resolvedCache[$cacheKey])) {
            /** @var ResolvedStorefrontTheme */
            return $this->resolvedCache[$cacheKey];
        }

        $row = $this->findStorefrontThemeRow($explicitId, $explicitCode, $allowDraftPreview);
        if ($row === null) {
            return $this->resolvedCache[$cacheKey] = [
                'template_id' => null, 'code' => 'default_storefront_theme', 'name' => 'Default Storefront Theme',
                'package_code' => 'custom', 'theme_slug' => null, 'version_hash' => 'default', 'is_active' => true,
                'twig_template' => self::DEFAULT_LAYOUT_TWIG, 'layout_mode' => 'full_width',
                'sidebar_position' => 'none', 'widgets_enabled' => true, 'style_config' => self::DEFAULT_STYLE_CONFIG,
            ];
        }

        $layoutMode = (string) ($row['layout_mode'] ?? 'full_width');
        $styleConfig = $this->buildStyleConfig($row, $layoutMode, self::DEFAULT_STYLE_CONFIG, true);
        $packageCode = trim((string) ($row['package_code'] ?? 'custom')) ?: 'custom';
        $preset = is_string($styleConfig['preset'] ?? null) ? $styleConfig['preset'] : null;
        $rawTwig = $this->sanitizeTwigTemplatePath($row['twig_template'] ?? null, self::DEFAULT_LAYOUT_TWIG);
        $verSeed = (string) ($row['updated_at'] ?? '') . ':' . (string) ($row['color_primary'] ?? '')
            . ':' . (string) ($row['color_accent'] ?? '') . ':' . (string) ($row['font_family'] ?? '')
            . ':' . (string) ($row['style_config_json'] ?? '');

        return $this->resolvedCache[$cacheKey] = [
            'template_id'      => (int) $row['id'],
            'code'             => (string) ($row['code'] ?? 'default_storefront_theme'),
            'name'             => (string) ($row['name'] ?? 'Storefront Theme'),
            'package_code'     => $packageCode,
            'theme_slug'       => StorefrontPackageTemplateResolver::normalizeThemeSlug($packageCode, $preset),
            'version_hash'     => substr(hash('sha256', $verSeed), 0, 10),
            'is_active'        => ((int) ($row['is_active'] ?? 1)) === 1 && ((int) ($row['special_access'] ?? 1)) === 1,
            'twig_template'    => $rawTwig === self::DEFAULT_LAYOUT_TWIG
                ? $this->packageResolver->resolve($rawTwig, $packageCode, $preset) : $rawTwig,
            'layout_mode'      => $layoutMode,
            'sidebar_position' => $this->resolveSidebarPosition($layoutMode),
            'widgets_enabled'  => (bool) ($row['widgets_enabled'] ?? true),
            'style_config'     => $styleConfig,
        ];
    }

    /**
     * @return list<array{
     *     id: int, code: string, name: string, label: string, package_code: string, is_default: bool
     * }>
     */
    public function listStorefrontThemes(): array
    {
        $items = [];
        foreach ($this->repository->findAllActiveByType(self::STOREFRONT_THEME_TYPE) as $row) {
            $fullName = trim((string) ($row['name'] ?? ($row['code'] ?? 'Theme')));
            $short = trim(explode('—', $fullName, 2)[0]);
            $items[] = [
                'id'           => (int) ($row['id'] ?? 0),
                'code'         => (string) ($row['code'] ?? ''),
                'name'         => $fullName,
                'label'        => $short !== '' ? $short : $fullName,
                'package_code' => trim((string) ($row['package_code'] ?? 'custom')) ?: 'custom',
                'is_default'   => ((int) ($row['is_default'] ?? 0)) === 1,
            ];
        }

        return $items;
    }

    /** @param array<string, mixed>|null $theme */
    public function setActiveStorefrontTheme(?array $theme): void
    {
        $this->activeRequestTheme = $theme;
        $this->resolvedCache = [];
    }

    public function clearCache(): void
    {
        $this->resolvedCache = [];
        $this->activeRequestTheme = null;
        $this->repository->clearCache();
        $this->cacheGeneration = self::$globalGeneration;
    }

    private function syncGeneration(): void
    {
        if ($this->cacheGeneration !== self::$globalGeneration) {
            $this->clearCache();
        }
    }

    /** @return array<string, mixed>|null */
    private function findStorefrontThemeRow(?int $explicitId, ?string $explicitCode, bool $allowDraft): ?array
    {
        if ($explicitId !== null && $explicitId > 0) {
            $byId = $allowDraft
                ? $this->repository->findByIdForPreview($explicitId)
                : $this->repository->findActiveById($explicitId);
            if (is_array($byId) && ($byId['view_type'] ?? '') === self::STOREFRONT_THEME_TYPE) {
                return $byId;
            }
        }
        if ($explicitCode !== null && trim($explicitCode) !== '') {
            $byCode = $allowDraft
                ? $this->repository->findByCodeForPreview($explicitCode)
                : $this->repository->findActiveByCode($explicitCode);
            if (is_array($byCode) && ($byCode['view_type'] ?? '') === self::STOREFRONT_THEME_TYPE) {
                return $byCode;
            }
        }

        return $this->repository->findDefaultActiveByType(self::STOREFRONT_THEME_TYPE);
    }

    /** @return array{0: array<string, mixed>, 1: string|null, 2: string|null} */
    private function resolveInheritedThemeMeta(string $targetType): array
    {
        if ($targetType === self::STOREFRONT_THEME_TYPE || !isset(self::DEFAULT_TWIG_MAP[$targetType])) {
            return [self::DEFAULT_STYLE_CONFIG, null, null];
        }
        $theme = null;
        if ($this->activeRequestTheme !== null && ($this->activeRequestTheme['template_id'] ?? null) !== null) {
            $theme = $this->activeRequestTheme;
        } elseif ($this->repository->findDefaultActiveByType(self::STOREFRONT_THEME_TYPE) !== null) {
            $theme = $this->resolveStorefrontTheme();
        }
        if ($theme === null) {
            return [self::DEFAULT_STYLE_CONFIG, null, null];
        }
        $cfg = is_array($theme['style_config'] ?? null) ? $theme['style_config'] : self::DEFAULT_STYLE_CONFIG;
        $pkg = is_string($theme['package_code'] ?? null) ? $theme['package_code'] : null;
        $preset = is_string($cfg['preset'] ?? null) ? $cfg['preset'] : null;

        return [$cfg, $pkg, $preset];
    }

    private function sanitizeTwigTemplatePath(mixed $rawPath, string $fallbackTwig): string
    {
        if (!is_string($rawPath)) {
            return $fallbackTwig;
        }
        $candidate = ltrim(trim($rawPath), '/');

        return (
            $candidate === ''
            || str_contains($candidate, '..')
            || str_contains($candidate, '//')
            || preg_match(self::TWIG_TEMPLATE_PATTERN, $candidate) !== 1
        ) ? $fallbackTwig : $candidate;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $baseStyle
     * @return array<string, mixed>
     */
    private function buildStyleConfig(
        array $row,
        string $layoutMode,
        array $baseStyle = self::DEFAULT_STYLE_CONFIG,
        bool $isMasterTheme = false,
    ): array {
        $styleConfig = $baseStyle;
        if (isset($row['style_config_json']) && trim((string) $row['style_config_json']) !== '') {
            $decoded = json_decode((string) $row['style_config_json'], true);
            if (is_array($decoded)) {
                $styleConfig = array_merge($styleConfig, $this->sanitizeStyleMap($decoded));
            }
        }

        $this->applyColumnStyleOverrides($styleConfig, $row, $isMasterTheme);
        if ($layoutMode === 'distraction_free') {
            $styleConfig['header_variant'] = 'minimal_checkout';
            $styleConfig['show_topbar'] = false;
            $styleConfig['show_breadcrumbs'] = false;
            $styleConfig['show_footer'] = false;
        }

        return $styleConfig;
    }

    /**
     * @param array<string, mixed> $styleConfig
     * @param array<string, mixed> $row
     */
    private function applyColumnStyleOverrides(array &$styleConfig, array $row, bool $isMasterTheme): void
    {
        $header = trim((string) ($row['header_variant'] ?? ''));
        if ($header !== '' && ($isMasterTheme || !in_array($header, ['standard', 'default'], true))) {
            $styleConfig['header_variant'] = $header;
        }
        $container = trim((string) ($row['container_width'] ?? ''));
        $jsonContainer = is_string($styleConfig['container_size'] ?? null)
            ? strtolower(trim($styleConfig['container_size']))
            : '';
        $hasCanonicalJsonSize = in_array(
            $jsonContainer,
            StorefrontStyleTokenCompiler::CANONICAL_CONTAINER_SIZES,
            true
        );
        if ($container !== '' && !$hasCanonicalJsonSize && ($isMasterTheme || $container !== 'container-xl')) {
            $styleConfig['container_size'] = $container;
        }
        foreach (['color_primary', 'color_accent'] as $colorKey) {
            $normHex = StorefrontColorTokenResolver::normalizeHexColor($row[$colorKey] ?? null);
            if ($normHex !== null) {
                $styleConfig[$colorKey] = $normHex;
            }
        }
        $font = trim((string) ($row['font_family'] ?? ''));
        if ($font !== '' && preg_match(self::FONT_FAMILY_PATTERN, $font) === 1) {
            $styleConfig['font_family'] = $font;
        }
    }

    /** @param array<string, mixed> $decoded @return array<string, mixed> */
    private function sanitizeStyleMap(array $decoded): array
    {
        return StorefrontStyleTokenCompiler::sanitizeStyleConfig($decoded);
    }

    private function resolveSidebarPosition(string $layoutMode): string
    {
        return match ($layoutMode) {
            'sidebar_left'                                       => 'left',
            'three_columns'                                      => 'both',
            'full_width', 'centered_narrow', 'distraction_free'  => 'none',
            default                                              => 'right',
        };
    }
}
