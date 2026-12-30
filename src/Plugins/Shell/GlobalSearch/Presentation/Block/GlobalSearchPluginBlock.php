<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\GlobalSearch\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Global Search Page Plugin (`search` position across all tiers).
 */
final readonly class GlobalSearchPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact', 'storefront'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $isShop = $this->isStorefrontSurface($options) || $variant === 'storefront';
        $searchLabel = trim((string) ($options['search_label'] ?? ''))
            ?: $this->translate('app.search', 'Search');

        if (!$isShop) {
            $this->registerCompanionTemplate(
                $options,
                'global_search_modal',
                'search/global_search_modal.twig',
                $options
            );
            $this->registerCompanionTemplate(
                $options,
                'search_settings_modal',
                'search/search_settings_modal.twig',
                $options
            );
            $this->registerCompanionTemplate(
                $options,
                'keyboard_shortcuts_modal',
                'layouts/_keyboard_shortcuts_modal.twig',
                $options
            );
        }

        $basePath = rtrim((string) ($options['base_path'] ?? ($isShop ? '/cms' : '')), '/');
        $rawPh = trim((string) ($options['placeholder'] ?? ''));
        $placeholder = ($rawPh === '' || $rawPh === 'Search products, SKU, articles...')
            ? $this->translate('search_box_placeholder', 'Search products, SKU, articles...', 'cms')
            : $rawPh;
        $headerPartial = !$isShop ? $this->renderBlockTemplate('layouts/partials/_header_search.twig', $options) : null;

        $viewData = array_merge($options, [
            'variant'        => $variant,
            'is_shop'        => $isShop,
            'is_wcag'        => $this->isWcag($options),
            'search_label'   => $searchLabel,
            'placeholder'    => $placeholder,
            'search_query'   => (string) ($options['search_query'] ?? ''),
            'shop_action'    => $basePath . '/search',
            'shop_suggest'   => $basePath . '/search/suggest',
            'header_partial' => $headerPartial,
        ]);

        return $this->renderPluginTemplate(
            'global_search',
            $viewData,
            'blocks/global_search.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
