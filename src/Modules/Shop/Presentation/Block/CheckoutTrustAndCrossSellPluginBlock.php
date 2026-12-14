<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Catalog\Application\Service\ShopCatalogService;
use App\Modules\Shop\Catalog\Domain\Model\Product;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Transactional Trust Badges, Configurable Local Payment Badges, Post-Order Help & Cross-Sell Cards.
 *
 * Supports display variants: `trust_badges`, `default`, `compact_ssl`, `post_order_help`, `cross_sell`.
 * Zero external image/icon URLs.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class CheckoutTrustAndCrossSellPluginBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = [
        'trust_badges',
        'default',
        'compact_ssl',
        'post_order_help',
        'cross_sell',
    ];
    private const string CLOSE_SPAN = '</span>';
    private const string CLOSE_SPAN_DIV = '</span></div>';
    private const string CLOSE_DIV = '</div>';

    /** @var array<string, array{label: string, icon: string}> */
    private const array PAYMENT_ICON_CATALOG = [
        'card'        => ['label' => 'Card', 'icon' => 'bi bi-credit-card-2-front'],
        'instant'     => ['label' => 'Instant payment', 'icon' => 'bi bi-lightning-charge'],
        'transfer'    => ['label' => 'Bank transfer', 'icon' => 'bi bi-bank'],
        'cod'         => ['label' => 'Cash on delivery', 'icon' => 'bi bi-cash-coin'],
        'apple_pay'   => ['label' => 'Apple Pay', 'icon' => 'bi bi-wallet2'],
        'google_pay'  => ['label' => 'Google Pay', 'icon' => 'bi bi-wallet2'],
        'invoice_vat' => ['label' => 'VAT Invoice', 'icon' => 'bi bi-receipt-cutoff'],
    ];

    public function __construct(
        private ?StorefrontConfigService $configService = null,
        private ?TranslatorInterface $translator = null,
        private ?TwigEnvironment $twig = null,
        private ?ShopCatalogService $catalogService = null,
        private StorefrontViewAccessPolicy $viewAccessPolicy = new StorefrontViewAccessPolicy(),
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $rawVariant = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'trust_badges')));
        $variant = in_array($rawVariant, self::SUPPORTED_VARIANTS, true) ? $rawVariant : 'trust_badges';
        $locale = $this->resolveLocale($options);
        $base = ShopBlockSupport::shopBase($options);
        $rawPhone = array_key_exists('support_phone', $options)
            ? trim((string) $options['support_phone'])
            : trim($this->configService?->contactPhone() ?? '');
        $returnDays = isset($options['return_days']) && is_numeric($options['return_days'])
            ? max(1, (int) $options['return_days'])
            : ($this->configService?->returnWindowDays() ?? 14);
        $paymentMethods = $this->normalizePaymentMethods($options);
        $defaultLoc = $this->configService?->defaultLocale() ?? 'en';
        $crossSellItems = $this->normalizeCrossSellItems($options, $base, $locale ?? $defaultLoc);
        $labels = $this->buildLabels($rawPhone, $returnDays, $locale);

        $twigHtml = ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/checkout_trust.twig', [
            'variant'          => $variant,
            'support_phone'    => $rawPhone,
            'return_days'      => $returnDays,
            'payment_methods'  => $paymentMethods,
            'cross_sell_items' => $crossSellItems,
            'shop_base'        => $base,
            'labels'           => $labels,
        ]);
        if ($twigHtml !== null) {
            return $twigHtml;
        }

        return match ($variant) {
            'compact_ssl'     => $this->renderCompactSslFallback($labels),
            'post_order_help' => $this->renderPostOrderHelpFallback($labels, $base),
            default           => $this->renderTrustFallback($labels, $rawPhone, $paymentMethods, $crossSellItems),
        };
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{code: string, label: string, icon: string}>
     */
    private function normalizePaymentMethods(array $options): array
    {
        $raw = $options['payment_methods'] ?? null;
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            if (is_string($entry)) {
                $code = strtolower(trim($entry));
                if (isset(self::PAYMENT_ICON_CATALOG[$code])) {
                    $meta = self::PAYMENT_ICON_CATALOG[$code];
                    $out[] = ['code' => $code, 'label' => $meta['label'], 'icon' => $meta['icon']];
                }
                continue;
            }
            if (!is_array($entry)) {
                continue;
            }
            $label = trim((string) ($entry['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $code = strtolower(trim((string) ($entry['code'] ?? 'custom')));
            $defaultIcon = self::PAYMENT_ICON_CATALOG[$code]['icon'] ?? 'bi bi-credit-card';
            $out[] = [
                'code'  => $code,
                'label' => $label,
                'icon'  => ShopBlockSupport::sanitizeIcon((string) ($entry['icon'] ?? ''), $defaultIcon),
            ];
        }

        return $out;
    }

    /**
     * @param list<mixed>          $raw
     * @param array<string, mixed> $options
     * @return array<int, true>|null
     */
    private function resolveAllowedCrossSellProductIds(array $raw, array $options): ?array
    {
        if ($this->catalogService === null) {
            return null;
        }
        $prodObjs = array_values(array_filter($raw, static fn(mixed $i): bool => $i instanceof Product));
        if ($prodObjs === []) {
            return null;
        }
        $filtered = $this->catalogService->filterProductsByCategoryAccess(
            $prodObjs,
            $this->catalogService->getAllCategories(),
            $this->viewAccessPolicy,
            ShopBlockSupport::visitorContext($options)
        );

        return array_fill_keys(array_map(static fn(Product $p): int => $p->id, $filtered), true);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<array{name: string, url: string, price: string, image_url: string}>
     */
    private function normalizeCrossSellItems(array $options, string $base, string $locale): array
    {
        $raw = $options['cross_sell_products'] ?? $options['products'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $allowedProductIds = $this->resolveAllowedCrossSellProductIds($raw, $options);
        $out = [];
        foreach (array_slice($raw, 0, 4) as $item) {
            if ($item instanceof Product) {
                if ($allowedProductIds !== null && !isset($allowedProductIds[$item->id])) {
                    continue;
                }
                $out[] = [
                    'name'      => $item->productName,
                    'url'       => $base . '/p/' . rawurlencode($item->slug),
                    'price'     => ShopBlockSupport::formatPrice($item->salesPriceGross, $item->currency, $locale),
                    'image_url' => $item->primaryImageUrl(),
                ];
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? $item['product_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $rawUrl = trim((string) ($item['url'] ?? ($base . '/p/' . rawurlencode((string) ($item['slug'] ?? '')))));
            $price = isset($item['price_formatted'])
                ? trim((string) $item['price_formatted'])
                : ShopBlockSupport::formatPrice(
                    (float) ($item['price_gross'] ?? $item['price'] ?? 0.0),
                    (string) ($item['currency'] ?? ($this->configService?->defaultCurrency() ?? 'EUR')),
                    $locale
                );
            $out[] = [
                'name'      => $name,
                'url'       => SafeStorefrontUrlFilter::sanitize($rawUrl, $base . '/products'),
                'price'     => $price,
                'image_url' => ShopBlockSupport::sanitizeLocalMediaUrl((string) ($item['image_url'] ?? ''), ''),
            ];
        }

        return $out;
    }

    /** @return array<string, string> */
    private function buildLabels(string $rawPhone, int $returnDays, ?string $locale): array
    {
        $t = fn(string $k, string $fb, array $p = []): string => ShopBlockSupport::t(
            $this->translator,
            $k,
            $fb,
            $p,
            $locale
        );

        return [
            'ssl'           => $t('trust_badge_ssl', '256-bit SSL'),
            'vat'           => $t('trust_badge_vat_invoice', 'VAT invoice'),
            'returns'       => $t('trust_badge_returns', '{days}-day returns', ['days' => $returnDays]),
            'safe'          => $t('trust_safe_checkout', 'Secure SSL checkout and buyer protection'),
            'fast'          => $t('trust_fast_dispatch', 'Fast order processing and dispatch'),
            'hotline'       => $t('trust_hotline_label', 'Customer hotline:'),
            'post_title'    => $t('trust_post_order_title', 'Customer support'),
            'post_subtitle' => $rawPhone !== ''
                ? $t('trust_post_order_call', 'Questions about your order? Call {phone}', ['phone' => $rawPhone])
                : $t('trust_post_order_contact', 'Questions about your order? Contact our support team.'),
            'track_btn'     => $t('trust_track_order_btn', 'Track order'),
        ];
    }

    /** @param array<string, string> $labels */
    private function renderCompactSslFallback(array $labels): string
    {
        $e = ShopBlockSupport::esc(...);

        return '<div class="shop-trust-compact">'
            . '<span class="shop-trust-compact__item"><i class="bi bi-shield-lock-fill" aria-hidden="true"></i> '
            . $e($labels['ssl']) . self::CLOSE_SPAN
            . '<span class="shop-trust-compact__item"><i class="bi bi-receipt-cutoff" aria-hidden="true"></i> '
            . $e($labels['vat']) . self::CLOSE_SPAN
            . '<span class="shop-trust-compact__item"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> '
            . $e($labels['returns']) . self::CLOSE_SPAN_DIV;
    }

    /** @param array<string, string> $labels */
    private function renderPostOrderHelpFallback(array $labels, string $base): string
    {
        $e = ShopBlockSupport::esc(...);

        return '<div class="shop-card shop-post-order-help">'
            . '<div class="shop-post-order-help__copy"><strong class="shop-post-order-help__title">'
            . '<i class="bi bi-headset" aria-hidden="true"></i> ' . $e($labels['post_title']) . '</strong>'
            . '<span class="shop-post-order-help__sub">' . $e($labels['post_subtitle']) . self::CLOSE_SPAN_DIV
            . '<a href="' . $e($base . '/account/orders') . '" class="shop-btn shop-btn--secondary shop-btn--sm">'
            . $e($labels['track_btn']) . '</a></div>';
    }

    /**
     * @param array<string, string>                                                     $labels
     * @param list<array{code: string, label: string, icon: string}>                    $paymentMethods
     * @param list<array{name: string, url: string, price: string, image_url: string}> $crossSellItems
     */
    private function renderTrustFallback(
        array $labels,
        string $rawPhone,
        array $paymentMethods,
        array $crossSellItems
    ): string {
        $e = ShopBlockSupport::esc(...);
        $phoneRow = $rawPhone !== ''
            ? '<div class="shop-trust-list__row"><i class="bi bi-telephone" aria-hidden="true"></i>'
                . '<span>' . $e($labels['hotline']) . ' <strong>' . $e($rawPhone) . '</strong>' . self::CLOSE_SPAN_DIV
            : '';
        $pmHtml = '';
        if ($paymentMethods !== []) {
            foreach ($paymentMethods as $pm) {
                $pmHtml .= '<span class="shop-payment-badge" role="listitem"><i class="'
                    . $e($pm['icon']) . '" aria-hidden="true"></i> ' . $e($pm['label']) . self::CLOSE_SPAN;
            }
            $pmHtml = '<div class="shop-payment-badges" role="list">' . $pmHtml . self::CLOSE_DIV;
        }
        $csHtml = '';
        if ($crossSellItems !== []) {
            foreach ($crossSellItems as $it) {
                $csHtml .= '<article class="shop-card shop-cross-sell__card">'
                    . '<div class="shop-cross-sell__info"><a href="' . $e($it['url'])
                    . '" class="shop-cross-sell__name">' . $e($it['name']) . '</a>'
                    . '<span class="shop-cross-sell__price tabular-nums">' . $e($it['price']) . self::CLOSE_SPAN_DIV
                    . '</article>';
            }
            $csHtml = '<div class="shop-cross-sell"><div class="shop-cross-sell__grid">'
                . $csHtml . '</div></div>';
        }

        return '<div class="shop-trust-panel"><div class="shop-trust-list">'
            . '<div class="shop-trust-list__row"><i class="bi bi-shield-check" aria-hidden="true"></i><span>'
            . $e($labels['safe']) . self::CLOSE_SPAN_DIV
            . '<div class="shop-trust-list__row"><i class="bi bi-lightning-charge" aria-hidden="true"></i><span>'
            . $e($labels['fast']) . self::CLOSE_SPAN_DIV
            . $phoneRow . self::CLOSE_DIV . $pmHtml . $csHtml . self::CLOSE_DIV;
    }

    /** @param array<string, mixed> $options */
    private function resolveLocale(array $options): ?string
    {
        $raw = strtolower(trim((string) ($options['language_code'] ?? $options['locale'] ?? '')));

        return $raw !== '' ? $raw : null;
    }
}
