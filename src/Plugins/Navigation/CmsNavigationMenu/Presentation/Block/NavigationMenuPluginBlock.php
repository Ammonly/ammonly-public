<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Navigation\CmsNavigationMenu\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;

/**
 * Universal CMS Page Navigation Menu Plugin.
 */
final readonly class NavigationMenuPluginBlock extends AbstractConfigurablePluginBlock
{
    private const array ALLOWED_HEADING_TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['sidebar_pills', 'navbar_horizontal', 'footer_links', 'quick_pills'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $items = $this->normalizeItems($options);
        if ($items === []) {
            return '';
        }

        $variant = $this->resolveVariant($options, 'sidebar_pills');
        $currentPath = (string) ($options['current_path'] ?? '');
        $currentSlug = (string) ($options['current_slug'] ?? '');
        $rawTag = strtolower((string) ($options['heading_tag'] ?? 'h3'));
        $tag = in_array($rawTag, self::ALLOWED_HEADING_TAGS, true) ? $rawTag : 'h3';
        $title = trim((string) ($options['title'] ?? ($variant === 'footer_links' ? '' : 'Navigation')));
        $showTitle = (bool) ($options['show_title'] ?? true) && $title !== '' && $rawTag !== 'hidden';

        $enrichedItems = [];
        foreach ($items as $item) {
            $isActive = ($currentSlug !== '' && $item['slug'] === $currentSlug)
                || ($currentPath !== '' && $item['url'] === $currentPath);
            $enrichedItems[] = [...$item, 'active' => $isActive];
        }

        return $this->renderPluginTemplate(
            'cms_navigation_menu',
            [
                'variant'     => $variant,
                'title'       => $title,
                'nav_aria'    => $title !== '' ? $title : 'Sidebar Navigation',
                'show_title'  => $showTitle,
                'heading_tag' => $tag,
                'items'       => $enrichedItems,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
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
            $rawUrl = isset($item->routeUrl) && $item->routeUrl !== '' ? (string) $item->routeUrl : '/cms/' . $slug;
            $url = SafeCmsUrlFilter::sanitize($rawUrl, '#');

            return $label !== ''
                ? ['label' => $label, 'url' => $url, 'slug' => $slug, 'icon' => '', 'new_tab' => false]
                : null;
        }

        if (!is_array($item) || (int) ($item['show_in_menu'] ?? 1) === 0) {
            return null;
        }

        $slug = (string) ($item['slug'] ?? '');
        $label = trim((string) ($item['label'] ?? $item['title'] ?? ''));
        $rawUrl = trim((string) ($item['route_url'] ?? $item['url'] ?? ($slug !== '' ? '/cms/' . $slug : '#')));
        $url = SafeCmsUrlFilter::sanitize($rawUrl, '#');
        $icon = trim((string) ($item['icon_class'] ?? $item['icon'] ?? ''));

        return $label !== ''
            ? [
                'label'   => $label,
                'url'     => $url,
                'slug'    => $slug,
                'icon'    => $icon,
                'new_tab' => !empty($item['open_in_new_tab']),
            ]
            : null;
    }
}
