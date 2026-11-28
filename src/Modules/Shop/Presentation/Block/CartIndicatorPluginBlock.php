<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Shopping Cart Indicator UI Plugin Block (`status` position in Tier 4 `shop`).
 *
 * Supports `pill` (default), `icon_only`, and `compact` variants via overrideable
 * `shop/blocks/cart_indicator.twig` and registers `shop/partials/mini_cart_offcanvas.twig`
 * once via `register_companion('shop_mini_cart_offcanvas', ...)`.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class CartIndicatorPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['pill', 'icon_only', 'compact'];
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
        $cartUrl = SafeStorefrontUrlFilter::sanitize((string) ($options['cart_url'] ?? '/shop/cart'), '/shop/cart');
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('cart', 'Cart', 'shop');
        $ariaLabel = $this->translate('shop_cart_open_aria', 'Open shopping cart', 'shop');
        $variant = $this->resolveVariant($options, 'pill');

        $this->registerCompanionTemplate(
            $options,
            'shop_mini_cart_offcanvas',
            'shop/partials/mini_cart_offcanvas.twig',
            $options
        );

        $viewData = [
            'variant'    => $variant,
            'cart_count' => $cartCount,
            'cart_url'   => $cartUrl,
            'label'      => $label,
            'aria_label' => $ariaLabel,
        ];

        $rendered = $this->renderBlockTemplate('shop/blocks/cart_indicator.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($cartUrl, $label, $cartCount, $variant);
    }

    private function renderFallbackHtml(string $cartUrl, string $label, int $cartCount, string $variant): string
    {
        $cartUrlEsc = $this->esc($cartUrl);
        $labelEsc = $this->esc($label);
        $badgeHtml = sprintf(
            '<span class="badge bg-danger text-white rounded-pill tabular-nums" id="cart-counter-badge">%d</span>',
            $cartCount
        );
        $gapCls = $variant === 'icon_only' ? 'gap-1' : 'gap-2';
        $labelSpan = in_array($variant, ['icon_only', 'compact'], true)
            ? ''
            : sprintf('<span class="d-none d-xl-inline fw-semibold">%s</span>', $labelEsc);

        return sprintf(
            '<a href="%s" id="cart-indicator-btn" data-bs-toggle="offcanvas" '
            . 'data-bs-target="#shopMiniCartOffcanvas" aria-controls="shopMiniCartOffcanvas" '
            . 'class="shop-cart-pill text-decoration-none position-relative d-inline-flex align-items-center %s" '
            . 'aria-label="%s" title="%s">'
            . '<i class="bi bi-cart3 fs-5 shop-cart-icon" aria-hidden="true"></i>%s%s</a>',
            $cartUrlEsc,
            $gapCls,
            $labelEsc,
            $labelEsc,
            $labelSpan,
            $badgeHtml
        );
    }
}
