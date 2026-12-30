<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\CheckoutTrustAndCrossSell\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Commerce\Catalog\Application\Service\CmsCatalogService;
use App\Core\Commerce\Catalog\Domain\Model\Product;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Presentation\Block\CmsBlockSupport;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Transactional Trust Badges, Configurable Local Payment Badges, Post-Order Help & Cross-Sell Cards Page Plugin.
 */
final readonly class CheckoutTrustAndCrossSellPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = [
        'trust_badges',
        'default',
        'compact_ssl',
        'post_order_help',
        'cross_sell',
    ];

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
        private ?CmsConfigService $configService = null,
        ?TranslatorInterface $translator = null,
        ?TwigEnvironment $twig = null,
        private ?CmsCatalogService $catalogService = null,
        private TierVisibilityAccessPolicy $viewAccessPolicy = new TierVisibilityAccessPolicy(),
    ) {
        parent::__construct($twig, $translator);
    }

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return self::SUPPORTED_VARIANTS;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options, 'trust_badges');
        $locale = $this->resolveLocale($options);
        $base = CmsBlockSupport::shopBase($options);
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

        return $this->renderPluginTemplate(
            'checkout_trust',
            [
                'variant'          => $variant,
                'support_phone'    => $rawPhone,
                'return_days'      => $returnDays,
                'payment_methods'  => $paymentMethods,
                'cross_sell_items' => $crossSellItems,
                'shop_base'        => $base,
                'orders_url'       => $base . '/account/orders',
                'labels'           => $labels,
            ],
            'cms/plugins/checkout_trust.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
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
                'icon'  => CmsBlockSupport::sanitizeIcon((string) ($entry['icon'] ?? ''), $defaultIcon),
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
            CmsBlockSupport::visitorContext($options),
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
                    'price'     => CmsBlockSupport::formatPrice($item->salesPriceGross, $item->currency, $locale),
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
                : CmsBlockSupport::formatPrice(
                    (float) ($item['price_gross'] ?? $item['price'] ?? 0.0),
                    (string) ($item['currency'] ?? ($this->configService?->defaultCurrency() ?? '')),
                    $locale,
                );
            $out[] = [
                'name'      => $name,
                'url'       => SafeCmsUrlFilter::sanitize($rawUrl, $base . '/products'),
                'price'     => $price,
                'image_url' => CmsBlockSupport::sanitizeLocalMediaUrl((string) ($item['image_url'] ?? ''), ''),
            ];
        }

        return $out;
    }

    /** @return array<string, string> */
    private function buildLabels(string $rawPhone, int $returnDays, ?string $locale): array
    {
        $t = fn(string $k, string $fb, array $p = []): string => CmsBlockSupport::t(
            $this->translator,
            $k,
            $fb,
            $p,
            $locale,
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

    /** @param array<string, mixed> $options */
    private function resolveLocale(array $options): ?string
    {
        $raw = strtolower(trim((string) ($options['language_code'] ?? $options['locale'] ?? '')));

        return $raw !== '' ? $raw : null;
    }
}
