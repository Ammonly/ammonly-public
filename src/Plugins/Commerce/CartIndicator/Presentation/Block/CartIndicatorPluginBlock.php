<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\CartIndicator\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;

/**
 * Atomic Shopping Cart Indicator Page Plugin (`status` position in `cms`).
 *
 * Supports `pill` (default), `icon_only`, and `compact` variants and registers
 * `cms/partials/mini_cart_offcanvas.twig` once via `register_companion('shop_mini_cart_offcanvas', ...)`.
 */
final readonly class CartIndicatorPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['pill', 'icon_only', 'compact'];

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'pill'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if (($options['show_cart'] ?? true) === false) {
            return '';
        }

        $cartCount = max(0, (int) ($options['cart_count'] ?? 0));
        $cartUrl = SafeCmsUrlFilter::sanitize((string) ($options['cart_url'] ?? '/cms/cart'), '/cms/cart');
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('cart', 'Cart', 'cms');
        $ariaLabel = $this->translate('shop_cart_open_aria', 'Open shopping cart', 'cms');
        $variant = $this->resolveVariant($options, 'pill');

        $this->registerCompanionTemplate(
            $options,
            'shop_mini_cart_offcanvas',
            'cms/partials/mini_cart_offcanvas.twig',
            $options,
        );

        return $this->renderPluginTemplate(
            'cart_indicator',
            [
                'variant'    => $variant,
                'cart_count' => $cartCount,
                'cart_url'   => $cartUrl,
                'label'      => $label,
                'aria_label' => $ariaLabel,
                'gap_class'  => $variant === 'icon_only' ? 'gap-1' : 'gap-2',
                'show_label' => !in_array($variant, ['icon_only', 'compact'], true),
            ],
            'cms/blocks/cart_indicator.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
