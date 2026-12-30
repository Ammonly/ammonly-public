<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\ShippingPaymentMatrix\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Content\Settings\Application\Service\CmsShippingPaymentMatrixService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Dynamic Shipping Rates & Payment Methods Matrix Page Plugin (`{{ plugin:shipping_payment_matrix }}`).
 */
final readonly class ShippingPaymentMatrixPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default'];

    public function __construct(
        private ?CmsConfigService $configService = null,
        ?TranslatorInterface $translator = null,
        private ?CmsShippingPaymentMatrixService $matrixService = null,
        ?TwigEnvironment $twig = null,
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
        $cfg = $this->configService ?? new CmsConfigService();
        $service = $this->matrixService ?? new CmsShippingPaymentMatrixService();
        $lang = strtolower(trim((string) ($options['language_code'] ?? $cfg->defaultLocale())));
        $curr = $cfg->defaultCurrency();
        $shippingMethods = $service->findActiveShippingMethods(true);
        $rawThreshold = $this->resolveFreeShippingThreshold($shippingMethods, $cfg);

        $freeBanner = '';
        if ($rawThreshold > 0.0) {
            $threshold = rtrim(number_format($rawThreshold, 2, '.', ' ') . ' ' . $curr);
            $freeBanner = $this->t(
                'matrix_free_shipping_banner',
                'Free standard shipping on orders from {threshold} gross!',
                $lang,
                ['threshold' => $threshold],
            );
        }

        $shippingRows = [];
        foreach ($shippingMethods as $sm) {
            $price = (float) ($sm['price_gross'] ?? $sm['base_price_gross'] ?? 0.0);
            $shippingRows[] = [
                'label' => $this->t('shipping_method_' . $sm['code'], (string) $sm['name'], $lang),
                'eta'   => (string) ($sm['lead_time_label'] !== ''
                    ? $sm['lead_time_label']
                    : ($sm['lead_time_days'] . 'd')),
                'fee'   => rtrim(number_format($price, 2, '.', ' ') . ' ' . $curr),
            ];
        }

        $paymentItems = [];
        foreach ($service->findActivePaymentMethods() as $pm) {
            $pName = $this->t('payment_method_' . $pm['code'], (string) $pm['name'], $lang);
            $surcharge = (float) ($pm['surcharge_fee_gross'] ?? 0.0);
            if ($surcharge > 0.0) {
                $pName .= ' (+' . rtrim(number_format($surcharge, 2, '.', ' ') . ' ' . $curr) . ')';
            }
            $paymentItems[] = $pName;
        }

        return $this->renderPluginTemplate(
            'shipping_payment_matrix',
            [
                'variant'       => 'default',
                'ship_title'    => $this->t('matrix_shipping_title', 'Current Shipping Methods & Rates', $lang),
                'col_method'    => $this->t('matrix_col_method', 'Delivery Method', $lang),
                'col_eta'       => $this->t('matrix_col_eta', 'Estimated Transit', $lang),
                'col_cost'      => $this->t('matrix_col_cost', 'Gross Fee', $lang),
                'free_banner'   => $freeBanner,
                'shipping_rows' => $shippingRows,
                'pay_title'     => $this->t('matrix_payments_title', 'Accepted Payment Methods', $lang),
                'payment_items' => $paymentItems,
            ],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /** @param list<array<string, mixed>> $shippingMethods */
    private function resolveFreeShippingThreshold(array $shippingMethods, CmsConfigService $cfg): float
    {
        foreach ($shippingMethods as $method) {
            if (!empty($method['free_shipping_eligible']) && isset($method['free_from_gross'])) {
                $val = (float) $method['free_from_gross'];
                if ($val > 0.0) {
                    return round($val, 2);
                }
            }
        }

        return $cfg->freeShippingThreshold();
    }

    /**
     * @param array<string, string> $params
     */
    private function t(string $key, string $fallback, string $locale, array $params = []): string
    {
        if ($this->translator !== null) {
            $translated = $this->translator->translate($key, $params, 'cms', $locale);
            if ($translated !== $key && $translated !== '') {
                return $translated;
            }
        }
        $out = $fallback;
        foreach ($params as $k => $v) {
            $out = str_replace('{' . $k . '}', $v, $out);
        }

        return $out;
    }
}
