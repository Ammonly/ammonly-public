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
 * Resolves the active ViewTemplate, physical package Twig hierarchy, and Style Preset for Engine, CMS, and Shop routes.
 * @phpstan-type ResolvedViewTpl array{template_id: int|null, code: string, twig_template: string, layout_mode: string,
 *     sidebar_position: string, widgets_enabled: bool, style_config: array<string, mixed>}
 * @phpstan-type ResolvedStorefrontTheme array{template_id: int|null, code: string, name: string, package_code: string,
 *     theme_slug: string|null, version_hash: string, is_active: bool, twig_template: string, layout_mode: string,
 *     sidebar_position: string, widgets_enabled: bool, style_config: array<string, mixed>}
 */
final class ViewTemplateResolverService implements ResettableCacheInterface
{
    public const string STOREFRONT_THEME_TYPE = 'storefront_theme';
    private const array MASTER_THEME_TYPES = ['storefront_theme', 'tier_shell'];
    private const string DEFAULT_LAYOUT_TWIG = 'shop/layout.twig';
    private static int $globalGeneration = 0;
    private int $cacheGeneration = 0;
    private const string TWIG_TEMPLATE_PATTERN = '/^(@[a-z0-9_-]+\/)?[a-z0-9_\/-]+\.twig$/i';
    private const string FONT_FAMILY_PATTERN = '/^[a-z0-9_,\s"\'-]{1,80}$/i';

    private const array DEFAULT_TWIG_MAP = [
        'list' => 'engine/grid.twig', 'detail' => 'engine/detail.twig', 'form' => 'engine/edit.twig',
        'tree' => 'engine/workspace_board.twig', 'dashboard' => 'dashboard/index.twig',
        'storefront_theme' => self::DEFAULT_LAYOUT_TWIG, 'single_article' => 'shop/page.twig',
        'landing_page' => 'cms/landing_page.twig', 'category_blog' => 'shop/cms/category_blog.twig',
        'category_list' => 'shop/cms/category_list.twig', 'category_tree_hub' => 'shop/cms/category_tree_hub.twig',
        'category_faq' => 'cms/category_faq.twig', 'featured_articles' => 'shop/cms/featured_articles.twig',
        'tagged_items' => 'cms/tagged_items.twig', 'archived_articles' => 'cms/archived_articles.twig',
        'contact_card' => 'cms/contact_card.twig', 'cms_form' => 'cms/cms_form.twig',
        'directory_cards' => 'cms/directory_cards.twig',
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
            ? $repositoryOrPdo : new SqlViewTemplateRepository($repositoryOrPdo);
        $this->packageResolver = $packageResolver ?? new StorefrontPackageTemplateResolver();
        $this->cacheGeneration = self::$globalGeneration;
        RuntimeMemoryRegistry::register(self::class);
    }

    public function getPackageResolver(): StorefrontPackageTemplateResolver { return $this->packageResolver; }

    public function getRepository(): SqlViewTemplateRepository { return $this->repository; }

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

        $isAuthEngineType = in_array($targetType, ['list', 'detail', 'form', 'tree', 'dashboard'], true);
        [$baseStyle, $themePkg, $themePreset] = $isAuthEngineType
            ? [self::DEFAULT_STYLE_CONFIG, null, null] : $this->resolveInheritedThemeMeta($targetType);
        $parentPkg = is_string($baseStyle['parent_package_code'] ?? null) ? $baseStyle['parent_package_code'] : null;
        if ($row === null) {
            $fullTypes = [
                'list', 'form', 'tree', 'dashboard',
                'shop_order_confirmation', 'featured_articles', 'shop_home',
                'landing_page', 'tagged_items', 'directory_cards', self::STOREFRONT_THEME_TYPE,
            ];
            $fallbackLayout = in_array($targetType, $fullTypes, true) ? 'full_width' : 'two_columns_8_4';
            $resolvedFallbackTwig = $isAuthEngineType
                ? $fallbackTwig : $this->packageResolver->resolve($fallbackTwig, $themePkg, $themePreset, $parentPkg);

            return $this->resolvedCache[$cacheKey] = [
                'template_id' => null, 'code' => 'default_' . $targetType,
                'twig_template' => $resolvedFallbackTwig,
                'layout_mode' => $fallbackLayout, 'sidebar_position' => $this->resolveSidebarPosition($fallbackLayout),
                'widgets_enabled' => true, 'style_config' => $baseStyle,
            ];
        }

        $rawTwig = $this->sanitizeTwigTemplatePath($row['twig_template'] ?? null, $fallbackTwig);
        $twigTemplate = (!$isAuthEngineType && $rawTwig === $fallbackTwig)
            ? $this->packageResolver->resolve($rawTwig, $themePkg, $themePreset, $parentPkg)
            : $rawTwig;
        $layoutMode = (string) ($row['layout_mode'] ?? 'two_columns_8_4');
        $isMaster = $targetType === self::STOREFRONT_THEME_TYPE;
        $styleConfig = $this->buildStyleConfig($row, $layoutMode, $baseStyle, $isMaster);
        $sidePos = (string) ($styleConfig['sidebar_position'] ?? $this->resolveSidebarPosition($layoutMode));

        return $this->resolvedCache[$cacheKey] = [
            'template_id' => (int) $row['id'], 'code' => (string) ($row['code'] ?? 'default'),
            'twig_template' => $twigTemplate, 'layout_mode' => $layoutMode, 'sidebar_position' => $sidePos,
            'widgets_enabled' => (bool) ($row['widgets_enabled'] ?? true), 'style_config' => $styleConfig,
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
        $cssPath = $this->packageResolver->resolveCustomStylesheetPath($packageCode, $preset);
        $cssDigest = ($cssPath !== null && is_file($cssPath)) ? (string) hash_file('sha256', $cssPath) : '';
        $verSeed = (string) ($row['updated_at'] ?? '') . ':' . (string) ($row['color_primary'] ?? '')
            . ':' . (string) ($row['color_accent'] ?? '') . ':' . (string) ($row['font_family'] ?? '')
            . ':' . (string) ($row['style_config_json'] ?? '') . ($cssDigest !== '' ? ':' . $cssDigest : '');

        return $this->resolvedCache[$cacheKey] = [
            'template_id' => (int) $row['id'], 'code' => (string) ($row['code'] ?? 'default_storefront_theme'),
            'name' => (string) ($row['name'] ?? 'Storefront Theme'), 'package_code' => $packageCode,
            'theme_slug' => StorefrontPackageTemplateResolver::normalizeThemeSlug($packageCode, $preset),
            'version_hash' => substr(hash('sha256', $verSeed), 0, 10),
            'is_active' => ((int) ($row['is_active'] ?? 1)) === 1 && ((int) ($row['special_access'] ?? 1)) === 1,
            'twig_template' => $rawTwig === self::DEFAULT_LAYOUT_TWIG
                ? $this->packageResolver->resolve($rawTwig, $packageCode, $preset) : $rawTwig,
            'layout_mode' => $layoutMode, 'sidebar_position' => $this->resolveSidebarPosition($layoutMode),
            'widgets_enabled' => (bool) ($row['widgets_enabled'] ?? true), 'style_config' => $styleConfig,
        ];
    }

    /**
     * @return list<array{
     *     id: int, code: string, theme_slug: string, name: string,
     *     label: string, package_code: string, is_default: bool
     * }>
     */
    public function listStorefrontThemes(): array
    {
        $rows = $this->repository->findAllActiveShells()
            ?: $this->repository->findAllActiveByType(self::STOREFRONT_THEME_TYPE);

        return array_values(array_map($this->mapStorefrontThemeItem(...), $rows));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{
     *     id: int, code: string, theme_slug: string, name: string,
     *     label: string, package_code: string, is_default: bool
     * }
     */
    private function mapStorefrontThemeItem(array $row): array
    {
        $code = (string) ($row['code'] ?? '');
        $pkg = trim((string) ($row['package_code'] ?? 'custom')) ?: 'custom';
        $rawJson = is_string($row['style_config_json'] ?? null) ? $row['style_config_json'] : '';
        $style = $rawJson !== '' ? json_decode($rawJson, true) : null;
        $preset = is_array($style) && is_string($style['preset'] ?? null) ? $style['preset'] : null;
        $isWcag = $code === 'shop_theme_wcag_aaa' || $pkg === 'template_storefront_wcag';
        $slug = $isWcag ? 'wcag' : (StorefrontPackageTemplateResolver::normalizeThemeSlug($pkg, $preset) ?? $code);
        $fallbackName = $code !== '' ? $code : 'Theme';
        $fullName = trim((string) ($row['name'] ?? $fallbackName));
        $short = trim(explode('—', $fullName, 2)[0]);

        return [
            'id' => (int) ($row['id'] ?? 0), 'code' => $code, 'theme_slug' => $slug,
            'name' => $fullName, 'label' => $short !== '' ? $short : $fullName,
            'package_code' => $pkg, 'is_default' => ((int) ($row['is_default'] ?? 0)) === 1,
        ];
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
            if (is_array($byId) && in_array($byId['view_type'] ?? '', self::MASTER_THEME_TYPES, true)) {
                return $byId;
            }
        }
        if ($explicitCode !== null && trim($explicitCode) !== '') {
            $byCode = $allowDraft
                ? $this->repository->findByCodeForPreview($explicitCode)
                : ($this->repository->findActiveByCode($explicitCode) ?? $this->findActiveByThemeSlug($explicitCode));
            if (is_array($byCode) && in_array($byCode['view_type'] ?? '', self::MASTER_THEME_TYPES, true)) {
                return $byCode;
            }
        }

        return $this->repository->findDefaultActiveShell()
            ?? $this->repository->findDefaultActiveByType(self::STOREFRONT_THEME_TYPE);
    }

    /** @return array<string, mixed>|null */
    private function findActiveByThemeSlug(string $candidate): ?array
    {
        $needle = strtolower(trim($candidate));
        foreach ($this->repository->findAllActiveShells() as $row) {
            $code = strtolower((string) ($row['code'] ?? ''));
            $pkg = strtolower((string) ($row['package_code'] ?? ''));
            $isWcag = $needle === 'wcag' && ($code === 'shop_theme_wcag_aaa' || $pkg === 'template_storefront_wcag');
            $slug = StorefrontPackageTemplateResolver::normalizeThemeSlug($pkg);
            if ($isWcag || $code === $needle || $slug === $needle) {
                return $row;
            }
        }

        return null;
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
        } elseif (($this->repository->findDefaultActiveShell()
            ?? $this->repository->findDefaultActiveByType(self::STOREFRONT_THEME_TYPE)) !== null
        ) {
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

    /** @param array<string, mixed> $row @param array<string, mixed> $baseStyle @return array<string, mixed> */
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
                $styleConfig = array_merge($styleConfig, StorefrontStyleTokenCompiler::sanitizeStyleConfig($decoded));
            }
        }

        $this->applyColumnStyleOverrides($styleConfig, $row, $isMasterTheme);
        if ($layoutMode === 'distraction_free') {
            $styleConfig = array_merge($styleConfig, [
                'header_variant' => 'minimal_checkout', 'show_topbar' => false,
                'show_breadcrumbs' => false, 'show_footer' => false,
            ]);
        }

        return $styleConfig;
    }

    /** @param array<string, mixed> $styleConfig @param array<string, mixed> $row */
    private function applyColumnStyleOverrides(array &$styleConfig, array $row, bool $isMasterTheme): void
    {
        $header = trim((string) ($row['header_variant'] ?? ''));
        if ($header !== '' && ($isMasterTheme || !in_array($header, ['standard', 'default'], true))) {
            $styleConfig['header_variant'] = $header;
        }
        $container = trim((string) ($row['container_width'] ?? ''));
        $jsonSize = is_string($styleConfig['container_size'] ?? null)
            ? strtolower(trim($styleConfig['container_size'])) : '';
        $hasCanon = in_array($jsonSize, StorefrontStyleTokenCompiler::CANONICAL_CONTAINER_SIZES, true);
        if ($container !== '' && !$hasCanon && ($isMasterTheme || $container !== 'container-xl')) {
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
