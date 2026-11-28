<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Application\Service\ShopCartExtendedService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use App\Modules\Shop\Presentation\Service\StorefrontThemeModeResolver;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Pure presentation helper assembling Cart v2 Twig context, undo snapshots,
 * just-added mini-cart feedback items, and in-stock cross-sell suggestions.
 */
final readonly class ShopCartPresentationHelper
{
    public function __construct(
        private ShopCatalogService $catalogService,
        private ?ShopCartExtendedService $extendedService = null
    ) {
    }

    /**
     * @param ?array<string, mixed> $resolved
     * @param array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function buildCartPageContext(
        ServerRequestInterface $request,
        Cart $cart,
        ?int $customerId,
        mixed $customer,
        ?array $resolved,
        array $params
    ): array {
        $enrichment = $this->extendedService?->buildCartEnrichment($cart, $customerId) ?? [];

        return array_merge([
            'page_title'        => 'Your Cart',
            'cart'              => $cart,
            'mini_cart'         => $cart,
            'cart_count'        => $cart->totalQuantity(),
            'cart_items_count'  => $cart->totalQuantity(),
            'categories'        => $this->catalogService->getAllCategories(),
            'is_restored'       => !empty($params['restored']),
            'is_reordered'      => !empty($params['reordered']),
            'recovery_error'    => ($params['error'] ?? '') === 'recovery_expired',
            'coupon_error'      => !empty($params['coupon_error']),
            'coupon_applied'    => !empty($params['coupon_applied']),
            'gift_card_applied' => !empty($params['gift_card_applied']),
            'gift_card_error'   => !empty($params['gift_card_error']),
            'customer'          => $customer,
            'view_template'     => $resolved,
            'style_config'      => StorefrontThemeModeResolver::enrichStyleConfig(
                $request,
                $resolved['style_config'] ?? []
            ),
            'shop_theme_mode'   => StorefrontThemeModeResolver::resolveThemeMode($request),
            'sidebar_position'  => $resolved['sidebar_position'] ?? 'right',
            'menu_route'        => $request->getAttribute('resolved_menu_route'),
        ], $enrichment);
    }

    /** @return array<string, mixed> */
    public function buildUndoSnapshot(CartItem $item): array
    {
        $cpq = is_array($item->attributesSnapshot['cpq'] ?? null) ? $item->attributesSnapshot['cpq'] : [];

        return [
            'name'        => $item->itemName,
            'item_type'   => $item->itemType,
            'product_id'  => $item->productId,
            'variant_id'  => $item->variantId,
            'service_id'  => $item->serviceId,
            'quantity'    => $item->quantity,
            'cpq_options' => $cpq,
        ];
    }

    /** @return ?array<string, mixed> */
    public function extractAddedItemSnapshot(Cart $cart, string $itemType, int $itemId, ?int $variantId): ?array
    {
        foreach ($cart->items as $item) {
            $matches = $itemType === 'service'
                ? $item->serviceId === $itemId
                : ($item->productId === $itemId && ($variantId === null || $item->variantId === $variantId));
            if ($matches) {
                return [
                    'name'             => $item->itemName,
                    'thumbnail_url'    => $item->thumbnailUrl,
                    'unit_price_gross' => $item->unitPriceGross,
                ];
            }
        }

        return null;
    }

    /** @return list<Product> */
    public function resolveCrossSellProducts(Cart $cart, int $limit = 3): array
    {
        if ($cart->isEmpty()) {
            return [];
        }
        $inCartIds = [];
        foreach ($cart->items as $item) {
            if ($item->productId !== null && $item->productId > 0) {
                $inCartIds[$item->productId] = true;
            }
        }
        $suggestions = [];
        foreach ($this->catalogService->getActiveProducts(limit: max(6, $limit * 2)) as $prod) {
            if (!isset($inCartIds[$prod->id]) && $prod->isAvailableForSale()) {
                $suggestions[] = $prod;
                if (count($suggestions) >= $limit) {
                    break;
                }
            }
        }

        return $suggestions;
    }
}
