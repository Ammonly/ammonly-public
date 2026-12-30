<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\SearchBox\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;

/**
 * Storefront & CMS Search Box Page Plugin (`inline_bar`, `compact`, `hero_large`).
 */
final readonly class SearchBoxPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['inline_bar', 'compact', 'hero_large'];

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'inline_bar'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $rawAction = trim((string) ($options['action_url'] ?? '/cms/search'));
        $actionUrl = SafeCmsUrlFilter::sanitize($rawAction, '/cms/search');
        $query = (string) ($options['search_query'] ?? '');
        $rawPh = trim((string) ($options['placeholder'] ?? ''));
        $placeholder = ($rawPh === '' || $rawPh === 'Search products, SKU, articles...')
            ? $this->translate('search_box_placeholder', 'Search products, SKU, articles...', 'cms')
            : $rawPh;
        $variant = $this->resolveVariant($options, 'inline_bar');

        $groupClass = match ($variant) {
            'hero_large' => 'input-group input-group-lg shop-search-group shadow-sm',
            default      => 'input-group input-group-sm shop-search-group',
        };

        return $this->renderPluginTemplate(
            'search_box',
            [
                'variant'     => $variant,
                'action_url'  => $actionUrl,
                'query'       => $query,
                'placeholder' => $placeholder,
                'group_class' => $groupClass,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
