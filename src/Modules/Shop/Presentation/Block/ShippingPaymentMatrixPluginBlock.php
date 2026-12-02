<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Checkout\Domain\Repository\ShopShippingAndPaymentMethodRepositoryInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Dynamic Shipping Rates & Payment Methods Matrix Plugin Block (`{{ plugin:shipping_payment_matrix }}`).
 *
 * Renders live shipping fees, optional free-shipping threshold, and accepted B2C/B2B payment methods
 * directly from `ShopShippingAndPaymentMethodRepositoryInterface` and `StorefrontConfigService`.
 */
final readonly class ShippingPaymentMatrixPluginBlock implements BlockInterface
{
    public function __construct(
        private ?StorefrontConfigService $configService = null,
        private ?TranslatorInterface $translator = null,
        private ?ShopShippingAndPaymentMethodRepositoryInterface $methodRepository = null
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $cfg = $this->configService ?? new StorefrontConfigService();
        $repo = $this->methodRepository ?? StorefrontConfigService::createDefaultMethodRepository();
        $lang = strtolower(trim((string) ($options['language_code'] ?? $cfg->defaultLocale())));
        $curr = htmlspecialchars($cfg->defaultCurrency(), ENT_QUOTES, 'UTF-8');
        $shippingMethods = $repo->findActiveShippingMethods(true);
        $rawThreshold = $this->resolveFreeShippingThreshold($shippingMethods, $cfg);

        $shipTitle = $this->t('matrix_shipping_title', 'Current Shipping Methods & Rates', $lang);
        $colMethod = htmlspecialchars($this->t('matrix_col_method', 'Delivery Method', $lang), ENT_QUOTES, 'UTF-8');
        $colEta = htmlspecialchars($this->t('matrix_col_eta', 'Estimated Transit', $lang), ENT_QUOTES, 'UTF-8');
        $colCost = htmlspecialchars($this->t('matrix_col_cost', 'Gross Fee', $lang), ENT_QUOTES, 'UTF-8');
        $bannerHtml = '';
        if ($rawThreshold > 0.0) {
            $threshold = number_format($rawThreshold, 2, '.', ' ') . ' ' . $curr;
            $freeBanner = $this->t(
                'matrix_free_shipping_banner',
                'Free standard shipping on orders from {threshold} gross!',
                $lang,
                ['threshold' => $threshold]
            );
            $bannerHtml = '<span class="badge bg-success-subtle text-success rounded-pill px-3 py-1.5">'
                . htmlspecialchars($freeBanner, ENT_QUOTES, 'UTF-8') . '</span>';
        }

        $tbody = '';
        foreach ($shippingMethods as $sm) {
            $price = (float) ($sm['price_gross'] ?? $sm['base_price_gross'] ?? 0.0);
            $fee = number_format($price, 2, '.', ' ') . ' ' . $curr;
            $label = $this->t('shipping_method_' . $sm['code'], (string) $sm['name'], $lang);
            $eta = (string) ($sm['lead_time_label'] !== '' ? $sm['lead_time_label'] : ($sm['lead_time_days'] . 'd'));
            $tbody .= '<tr><td class="fw-semibold shop-text-heading">'
                . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td class="shop-text-muted">' . htmlspecialchars($eta, ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td class="text-end fw-bold tabular-nums shop-text-heading">' . $fee . '</td></tr>';
        }

        $payTitle = $this->t('matrix_payments_title', 'Accepted Payment Methods', $lang);
        $payList = '';
        foreach ($repo->findActivePaymentMethods() as $pm) {
            $pName = $this->t('payment_method_' . $pm['code'], (string) $pm['name'], $lang);
            $surcharge = (float) ($pm['surcharge_fee_gross'] ?? 0.0);
            if ($surcharge > 0.0) {
                $pName .= ' (+' . number_format($surcharge, 2, '.', ' ') . ' ' . $cfg->defaultCurrency() . ')';
            }
            $payList .= '<li class="d-flex align-items-center gap-2 small shop-text-body">'
                . '<i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i>'
                . '<span>' . htmlspecialchars($pName, ENT_QUOTES, 'UTF-8') . '</span></li>';
        }

        return '<section class="shop-shipping-matrix shop-surface-card p-4 rounded-4 my-3">'
            . '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">'
            . '<h3 class="h6 fw-bold shop-text-heading m-0"><i class="bi bi-truck text-info me-2" '
            . 'aria-hidden="true"></i>' . htmlspecialchars($shipTitle, ENT_QUOTES, 'UTF-8') . '</h3>'
            . $bannerHtml . '</div>'
            . '<div class="table-responsive mb-3"><table class="table table-sm align-middle mb-0">'
            . '<thead><tr><th>' . $colMethod . '</th><th>' . $colEta . '</th>'
            . '<th class="text-end">' . $colCost . '</th></tr></thead>'
            . '<tbody>' . $tbody . '</tbody></table></div>'
            . '<div class="pt-2 border-top"><h4 class="extra-small text-uppercase fw-bold shop-text-muted mb-2">'
            . htmlspecialchars($payTitle, ENT_QUOTES, 'UTF-8') . '</h4>'
            . '<ul class="list-unstyled d-flex flex-wrap gap-3 mb-0">' . $payList . '</ul></div></section>';
    }

    /** @param list<array<string, mixed>> $shippingMethods */
    private function resolveFreeShippingThreshold(array $shippingMethods, StorefrontConfigService $cfg): float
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
            $translated = $this->translator->translate($key, $params, 'shop', $locale);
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
