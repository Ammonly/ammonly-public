<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;

/**
 * Universal Navigation Menu UI & CMS Plugin Block (Joomla 6 mod_menu equivalent).
 *
 * Renders menus in multiple display variants:
 * - 'navbar_horizontal' (top header navigation)
 * - 'sidebar_pills' (left/right vertical sidebar menu)
 * - 'footer_links' (footer column vertical link list)
 * - 'quick_pills' (compact inline pill bar)
 *
 * Automatically filters out items with `show_in_menu = 0` (hidden Landing Page routes).
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class NavigationMenuPluginBlock implements BlockInterface
{
    private const ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
    private const string TARGET_BLANK_ATTR = ' target="_blank" rel="noopener noreferrer"';

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $items = $this->normalizeItems($options);
        if ($items === []) {
            return '';
        }

        $variant = (string) ($options['display_variant'] ?? $options['variant'] ?? 'sidebar_pills');
        $currentPath = (string) ($options['current_path'] ?? '');
        $currentSlug = (string) ($options['current_slug'] ?? '');

        return match ($variant) {
            'navbar_horizontal' => $this->renderHorizontal($items, $currentPath, $currentSlug),
            'footer_links'      => $this->renderFooterLinks($items, $options),
            'quick_pills'       => $this->renderQuickPills($items, $currentPath, $currentSlug),
            default             => $this->renderSidebarPills($items, $currentPath, $currentSlug, $options),
        };
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{label: string, url: string, slug: string, icon: string, new_tab: bool}>
     */
    private function normalizeItems(array $options): array
    {
        $rawItems = [];
        if (is_array($options['items'] ?? null)) {
            $rawItems = $options['items'];
        } elseif (is_array($options['nav_pages'] ?? null)) {
            $rawItems = $options['nav_pages'];
        }

        $normalized = [];
        foreach ($rawItems as $item) {
            $entry = $this->extractEntry($item);
            if ($entry !== null) {
                $normalized[] = $entry;
            }
        }

        return $normalized;
    }

    /**
     * @return array{label: string, url: string, slug: string, icon: string, new_tab: bool}|null
     */
    private function extractEntry(mixed $item): ?array
    {
        if (is_object($item)) {
            $slug = (string) ($item->slug ?? '');
            $label = (string) ($item->title ?? $item->label ?? '');
            $rawUrl = isset($item->routeUrl) && $item->routeUrl !== '' ? (string) $item->routeUrl : '/shop/' . $slug;
            $url = SafeStorefrontUrlFilter::sanitize($rawUrl, '#');
            return $label !== ''
                ? ['label' => $label, 'url' => $url, 'slug' => $slug, 'icon' => '', 'new_tab' => false]
                : null;
        }

        if (!is_array($item) || (int) ($item['show_in_menu'] ?? 1) === 0) {
            return null;
        }

        $slug = (string) ($item['slug'] ?? '');
        $label = trim((string) ($item['label'] ?? $item['title'] ?? ''));
        $rawUrl = trim((string) ($item['route_url'] ?? $item['url'] ?? ($slug !== '' ? '/shop/' . $slug : '#')));
        $url = SafeStorefrontUrlFilter::sanitize($rawUrl, '#');
        $icon = trim((string) ($item['icon_class'] ?? $item['icon'] ?? ''));
        $newTab = !empty($item['open_in_new_tab']);

        return $label !== ''
            ? ['label' => $label, 'url' => $url, 'slug' => $slug, 'icon' => $icon, 'new_tab' => $newTab]
            : null;
    }

    /**
     * @param list<array{label: string, url: string, slug: string, icon: string, new_tab: bool}> $items
     * @param array<string, mixed> $options
     */
    private function renderSidebarPills(
        array $items,
        string $currentPath,
        string $currentSlug,
        array $options
    ): string {
        $title = trim((string) ($options['title'] ?? 'Navigation'));
        $showTitle = (bool) ($options['show_title'] ?? true);
        $rawTag = strtolower((string) ($options['heading_tag'] ?? 'h3'));
        $tag = in_array($rawTag, self::ALLOWED_HEADING_TAGS, true) ? $rawTag : 'h3';

        $headerHtml = ($showTitle && $title !== '' && $rawTag !== 'hidden')
            ? sprintf(
                '<div class="card-header bg-transparent border-secondary-subtle py-3">'
                . '<%s class="card-title h6 fw-bold mb-0 text-uppercase tracking-wide text-secondary">'
                . '<i class="bi bi-compass me-2 text-primary" aria-hidden="true"></i>%s</%s></div>',
                $tag,
                htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
                $tag
            )
            : '';

        $linksHtml = '';
        foreach ($items as $item) {
            $isActive = ($currentSlug !== '' && $item['slug'] === $currentSlug)
                || ($currentPath !== '' && $item['url'] === $currentPath);
            $activeClass = $isActive ? ' active bg-primary text-white fw-semibold' : ' shop-text-heading';
            $ariaCurrent = $isActive ? ' aria-current="page"' : '';
            $targetAttr = $item['new_tab'] ? self::TARGET_BLANK_ATTR : '';

            $linksHtml .= sprintf(
                '<a href="%s" class="list-group-item list-group-item-action bg-transparent '
                . 'shop-border-subtle d-flex align-items-center justify-content-between py-2 px-3%s"%s%s>'
                . '<span>%s</span><i class="bi bi-chevron-right small opacity-75" aria-hidden="true"></i></a>',
                htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8'),
                $activeClass,
                $ariaCurrent,
                $targetAttr,
                htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8')
            );
        }

        return sprintf(
            '<nav aria-label="%s" class="card shop-surface-card border-0 rounded-4 mb-3">%s'
            . '<div class="list-group list-group-flush">%s</div></nav>',
            htmlspecialchars($title !== '' ? $title : 'Sidebar Navigation', ENT_QUOTES, 'UTF-8'),
            $headerHtml,
            $linksHtml
        );
    }

    /**
     * @param list<array{label: string, url: string, slug: string, icon: string, new_tab: bool}> $items
     */
    private function renderHorizontal(array $items, string $currentPath, string $currentSlug): string
    {
        $html = '<ul class="navbar-nav me-auto mb-2 mb-lg-0 gap-lg-1">';
        foreach ($items as $item) {
            $isActive = ($currentSlug !== '' && $item['slug'] === $currentSlug)
                || ($currentPath !== '' && $item['url'] === $currentPath);
            $activeClass = $isActive ? ' active shop-text-heading fw-semibold' : '';
            $iconHtml = $item['icon'] !== ''
                ? '<i class="' . htmlspecialchars($item['icon'], ENT_QUOTES, 'UTF-8')
                    . ' me-1 text-primary" aria-hidden="true"></i>'
                : '';
            $targetAttr = $item['new_tab'] ? self::TARGET_BLANK_ATTR : '';

            $html .= sprintf(
                '<li class="nav-item"><a class="nav-link px-3%s" href="%s"%s>%s%s</a></li>',
                $activeClass,
                htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8'),
                $targetAttr,
                $iconHtml,
                htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8')
            );
        }

        return $html . '</ul>';
    }

    /**
     * @param list<array{label: string, url: string, slug: string, icon: string, new_tab: bool}> $items
     * @param array<string, mixed> $options
     */
    private function renderFooterLinks(array $items, array $options): string
    {
        $title = trim((string) ($options['title'] ?? ''));
        $headerHtml = $title !== ''
            ? '<h3 class="h6 text-uppercase tracking-wide shop-text-heading fw-bold mb-3">'
                . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h3>'
            : '';

        $listHtml = '<ul class="list-unstyled d-flex flex-column gap-2 small mb-0">';
        foreach ($items as $item) {
            $targetAttr = $item['new_tab'] ? self::TARGET_BLANK_ATTR : '';
            $listHtml .= sprintf(
                '<li><a href="%s" class="shop-footer-link text-decoration-none"%s>%s</a></li>',
                htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8'),
                $targetAttr,
                htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8')
            );
        }

        return $headerHtml . $listHtml . '</ul>';
    }

    /**
     * @param list<array{label: string, url: string, slug: string, icon: string, new_tab: bool}> $items
     */
    private function renderQuickPills(array $items, string $currentPath, string $currentSlug): string
    {
        $html = '<nav aria-label="Quick navigation" class="d-flex flex-wrap gap-2 mb-3">';
        foreach ($items as $item) {
            $isActive = ($currentSlug !== '' && $item['slug'] === $currentSlug)
                || ($currentPath !== '' && $item['url'] === $currentPath);
            $btnClass = $isActive
                ? 'btn btn-sm btn-primary rounded-pill'
                : 'btn btn-sm btn-outline-secondary rounded-pill';
            $html .= sprintf(
                '<a href="%s" class="%s">%s</a>',
                htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8'),
                $btnClass,
                htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8')
            );
        }

        return $html . '</nav>';
    }
}
