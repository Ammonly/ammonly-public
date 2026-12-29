<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\ApiClientInterface;
use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Layout\Domain\Contract\ConfigurableBlockInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\System\Menu\Application\Service\MenuTreeApplicationService;
use App\Modules\Panel\System\Menu\Domain\Model\MenuItem;
use App\Modules\Panel\System\Menu\Presentation\Api\MenuApiController;
use App\Modules\Panel\System\Menu\Presentation\Service\SidebarSsrStateResolver;
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/**
 * Multi-Variant Dynamic Navigation Menu Block (`Menu` Module `#12`).
 *
 * Supports 3 layout variants across all 4 tiers (`panel`, `helpdesk`, `crm`, `shop`):
 * - `vertical_sidebar`: Collapsible accordion sidebar navigation (`blocks/sidebar_menu.twig`)
 * - `horizontal_navbar`: Top bar dropdown navigation (`blocks/navigation_horizontal.twig`),
 *   automatically selected when placed in `menu`, `topbar`, `header-top`, or `below-top`
 * - `footer_links`: Inline footer link list (`blocks/navigation_footer.twig`)
 */
final readonly class NavigationMenuBlock implements ConfigurableBlockInterface
{
    public const string VARIANT_DEFAULT = 'default';
    public const string VARIANT_VERTICAL = 'vertical_sidebar';
    public const string VARIANT_HORIZONTAL = 'horizontal_navbar';
    public const string VARIANT_FOOTER = 'footer_links';

    private const array HORIZONTAL_POSITIONS = ['menu', 'topbar', 'header-top', 'below-top'];

    public function __construct(
        private MenuApiController|TierApiClientInterface|ApiClientInterface|MenuTreeApplicationService $menuSource,
        private TwigEnvironment $twig,
        private ?ServerRequestInterface $request = null,
        private SidebarSsrStateResolver $ssrResolver = new SidebarSsrStateResolver(),
    ) {
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return [self::VARIANT_DEFAULT, self::VARIANT_VERTICAL, self::VARIANT_HORIZONTAL, self::VARIANT_FOOTER];
    }

    /** {@inheritdoc} */
    public function getCachePolicy(): array
    {
        return ['mode' => 'none', 'ttl' => 0, 'tags' => ['menu']];
    }

    /** {@inheritdoc} */
    public function getDisplayConditions(): array
    {
        return [];
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => self::VARIANT_DEFAULT, 'position_code' => 'sidebar-left'];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function render(array $context = []): string
    {
        $request = $this->ssrResolver->resolveRequest($context, $this->request);
        $menuTree = $this->resolveMenuTree($context, $request);
        $currentPath = $this->ssrResolver->resolveCurrentPath($context, $request);
        $currentScope = $this->resolveCurrentScope($currentPath, $context);
        $basePath = $this->resolveBasePath($currentPath, $context);
        $navSource = $this->ssrResolver->resolveNavSource($context, $request);
        $variant = $this->resolveEffectiveVariant($context);

        $template = match ($variant) {
            self::VARIANT_HORIZONTAL => 'blocks/navigation_horizontal.twig',
            self::VARIANT_FOOTER     => 'blocks/navigation_footer.twig',
            default                  => 'blocks/sidebar_menu.twig',
        };

        $pinnedCompanionRegistered = false;
        $pinnedItems = [];
        if ($template === 'blocks/sidebar_menu.twig') {
            $pinnedCompanionRegistered = $this->registerPinnedMenuCompanion($context, $menuTree, $basePath);
            $cookies = $this->ssrResolver->resolveCookies($context, $request);
            $tierSlug = $this->resolveActiveTierSlug($currentPath, $context);
            $pinnedItems = $this->ssrResolver->resolvePinnedItems($cookies, $tierSlug, $currentScope, $basePath);
        }

        $renderParams = [
            'menuTree'         => $menuTree,
            'currentPath'      => $currentPath,
            'currentScope'     => $currentScope,
            'base_path'        => $basePath,
            'navSource'        => $navSource,
            'best_matched_url' => $this->ssrResolver->resolveBestMatchedUrl($menuTree, $currentPath, $basePath),
            'pinned_items'     => $pinnedItems,
        ];
        if ($pinnedCompanionRegistered) {
            $renderParams['pinned_modal_companion_registered'] = true;
        }

        return $this->twig->render($template, $renderParams);
    }

    /**
     * @param array<string, mixed> $context
     * @param array<int, MenuItem> $menuTree
     */
    private function registerPinnedMenuCompanion(array $context, array $menuTree, string $basePath): bool
    {
        $registrar = $context['register_companion'] ?? null;
        if (!is_callable($registrar) || !$this->twig->getLoader()->exists('layouts/partials/_pinned_menu_modal.twig')) {
            return false;
        }
        try {
            $html = trim($this->twig->render('layouts/partials/_pinned_menu_modal.twig', [
                'menuTree'  => $menuTree,
                'base_path' => $basePath,
            ]));
            if ($html !== '') {
                $registrar('pinned_menu_modal', $html);
                return true;
            }
        } catch (Exception $e) {
            error_log('[NavigationMenuBlock] Pinned menu companion notice: ' . $e->getMessage());
        }

        return false;
    }

    /** @param array<string, mixed> $context */
    private function resolveEffectiveVariant(array $context): string
    {
        $raw = strtolower(trim((string) ($context['display_variant'] ?? $context['variant'] ?? '')));
        $position = strtolower(trim((string) ($context['position_code'] ?? '')));
        $isFooterPos = $position === 'footer' || str_starts_with($position, 'footer-');

        return match (true) {
            in_array($raw, ['navbar_horizontal', self::VARIANT_HORIZONTAL], true) => self::VARIANT_HORIZONTAL,
            $raw === self::VARIANT_FOOTER                                         => self::VARIANT_FOOTER,
            in_array($raw, [self::VARIANT_VERTICAL, 'sidebar_pills'], true)       => self::VARIANT_VERTICAL,
            in_array($position, self::HORIZONTAL_POSITIONS, true)                 => self::VARIANT_HORIZONTAL,
            $isFooterPos                                                          => self::VARIANT_FOOTER,
            default                                                               => self::VARIANT_VERTICAL,
        };
    }

    /** @param array<string, mixed> $context */
    private function resolveActiveTierSlug(string $currentPath, array $context): string
    {
        $contextTier = (isset($context['active_tier']) && is_string($context['active_tier'])
            ? AppTier::tryFromProfile($context['active_tier'])
            : null)
            ?? (isset($context['app_profile']) && is_string($context['app_profile'])
                ? AppTier::tryFromProfile($context['app_profile'])
                : null)
            ?? $this->findTierMatchingPath($currentPath)
            ?? (defined('AMMONLY_APP_PROFILE')
                ? AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'))
                : null)
            ?? AppTier::panel();

        return $contextTier->value;
    }

    /** @param array<string, mixed> $context */
    private function resolveBasePath(string $currentPath, array $context): string
    {
        if (isset($context['base_path']) && is_string($context['base_path'])) {
            return rtrim($context['base_path'], '/');
        }
        $profileTier = defined('AMMONLY_APP_PROFILE')
            ? AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'))
            : null;
        if ($profileTier !== null) {
            return $profileTier->baseUri();
        }
        $matchedTier = $this->findTierMatchingPath($currentPath);

        return $matchedTier !== null ? '/' . $matchedTier->value : '';
    }

    /** @param array<string, mixed> $context */
    private function resolveCurrentScope(string $currentPath, array $context): string
    {
        if (isset($context['currentScope']) && is_string($context['currentScope']) && $context['currentScope'] !== '') {
            return $context['currentScope'];
        }
        $contextTier = (isset($context['active_tier']) && is_string($context['active_tier'])
            ? AppTier::tryFromProfile($context['active_tier'])
            : null)
            ?? (isset($context['app_profile']) && is_string($context['app_profile'])
                ? AppTier::tryFromProfile($context['app_profile'])
                : null)
            ?? $this->findTierMatchingPath($currentPath)
            ?? (defined('AMMONLY_APP_PROFILE')
                ? AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'))
                : null)
            ?? AppTier::panel();

        return $contextTier->value;
    }

    private function findTierMatchingPath(string $currentPath): ?AppTier
    {
        foreach (AppTier::cases() as $tier) {
            $prefix = '/' . $tier->value;
            if ($currentPath === $prefix || str_starts_with($currentPath, $prefix . '/')) {
                return $tier;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<int, MenuItem>
     */
    private function resolveMenuTree(array $context, ?ServerRequestInterface $request): array
    {
        if (isset($context['storefront_header_menu']) && is_array($context['storefront_header_menu'])
            && $context['storefront_header_menu'] !== []
        ) {
            /** @var array<int, array<string, mixed>> $shopRaw */
            $shopRaw = array_values(array_filter($context['storefront_header_menu'], 'is_array'));
            return $this->hydrateMenuItems($shopRaw);
        }

        return $this->fetchMenuTree($request);
    }

    /** @return array<int, MenuItem> */
    private function fetchMenuTree(?ServerRequestInterface $request): array
    {
        if ($this->menuSource instanceof MenuTreeApplicationService) {
            return $this->menuSource->getActiveMenuTree();
        }

        try {
            if ($this->menuSource instanceof MenuApiController) {
                $response = $this->menuSource->tree($request);
                /** @var array<string, mixed> $payload */
                $payload = JsonArrayHelper::decode((string) $response->getBody());
                $rawItems = (array) ($payload['tree'] ?? $payload['data'] ?? []);
            } elseif ($this->menuSource instanceof TierApiClientInterface) {
                $path = $this->ssrResolver->resolveCurrentPath([], $request);
                $profTier = defined('AMMONLY_APP_PROFILE')
                    ? AppTier::tryFromProfile((string) constant('AMMONLY_APP_PROFILE'))
                    : null;
                $tier = $this->findTierMatchingPath($path) ?? $profTier ?? AppTier::panel();
                $res = $this->menuSource->get($tier, '/menu/tree', [], ApiPlane::User);
                $rawItems = (array) ($res->data['tree'] ?? $res->data);
            } else {
                $payload = $this->menuSource->get('/api/v1/menu/tree');
                $rawItems = (array) ($payload['tree'] ?? $payload['data'] ?? []);
            }

            /** @var array<int, array<string, mixed>> $rawItems */
            return $this->hydrateMenuItems($rawItems);
        } catch (Exception $e) {
            error_log('[NavigationMenuBlock] Failed to fetch menu tree: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rawItems
     * @return array<int, MenuItem>
     */
    private function hydrateMenuItems(array $rawItems): array
    {
        $items = [];
        foreach ($rawItems as $raw) {
            if (!isset($raw['show_in_menu']) || (int) $raw['show_in_menu'] !== 0) {
                $items[] = $this->hydrateSingleMenuItem($raw);
            }
        }

        return $items;
    }

    /** @param array<string, mixed> $raw */
    private function hydrateSingleMenuItem(array $raw): MenuItem
    {
        $children = is_array($raw['children'] ?? null) ? $this->hydrateMenuItems($raw['children']) : [];
        $item = (new MenuItem(
            (int) ($raw['id'] ?? 0),
            isset($raw['parent_id']) ? (int) $raw['parent_id'] : null,
            (string) ($raw['type'] ?? 'link'),
            (string) ($raw['label'] ?? ''),
            isset($raw['route_url']) ? (string) $raw['route_url'] : null,
            isset($raw['icon_class']) ? (string) $raw['icon_class'] : null,
            (int) ($raw['sort_order'] ?? 0),
            (bool) ($raw['is_active'] ?? true)
        ))->withCatalogMeta(
            isset($raw['module_name']) && is_string($raw['module_name']) ? $raw['module_name'] : null,
            isset($raw['tier_code']) && is_string($raw['tier_code']) ? $raw['tier_code'] : null,
            isset($raw['category_type']) && is_string($raw['category_type']) ? $raw['category_type'] : null,
        );
        foreach ($children as $child) {
            $item->addChild($child);
        }

        return $item;
    }
}
