<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;
use App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver;
use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Native Storefront Pricing & Plan Comparison Matrix Widget Block (`pricing_comparison`).
 *
 * Configurable via `params_json` (`plans`, `comparison_rows`, `tax_rate`, `billing_period`),
 * integrating natively with `StorefrontCurrencyService` and the Storefront Net / Gross price switcher.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class PricingComparisonWidgetBlock implements BlockInterface
{
    public const array SUPPORTED_VARIANTS = ['default', 'cards_only', 'matrix_only', 'compact'];

    public function __construct(
        private ?StorefrontCurrencyService $currencyService = null,
        private ?TwigEnvironment $twig = null,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if (!ShopBlockSupport::isWithinSchedule(
            isset($options['publish_up']) ? (string) $options['publish_up'] : null,
            isset($options['publish_down']) ? (string) $options['publish_down'] : null
        )) {
            return '';
        }

        $currencyCtx = $this->resolveCurrencyContext($options);
        $taxRate = max(0.0, min(100.0, (float) ($options['tax_rate'] ?? 0.0)));
        $base = ShopBlockSupport::shopBase($options);
        $locale = ShopBlockSupport::locale($options, 'en');
        $plans = $this->normalizePlans($options['plans'] ?? [], $taxRate, $currencyCtx, $base, $locale);
        if ($plans === []) {
            return '';
        }

        $rows = $this->normalizeComparisonRows($options['comparison_rows'] ?? $options['matrix_rows'] ?? [], $plans);
        $variant = $this->resolveVariant($options);
        $twigGlobals = $this->twig?->getGlobals() ?? [];
        $rawSetting = (string) ($options['price_display_mode'] ?? ($twigGlobals['price_display_mode'] ?? 'gross'));
        $isLocked = !empty($options['price_display_locked'])
            || !empty($twigGlobals['price_display_locked'])
            || TierPriceDisplayModeResolver::isLocked($rawSetting);
        $effMode = (string) ($options['effective_price_mode']
            ?? ($twigGlobals['effective_price_mode'] ?? TierPriceDisplayModeResolver::defaultDisplayMode($rawSetting)));
        $isNetMode = strtolower(trim($effMode)) === 'net';
        $showToggle = !$isLocked && (
            !isset($options['show_price_mode_toggle'])
            || filter_var($options['show_price_mode_toggle'], FILTER_VALIDATE_BOOL)
        );
        $wrapped = ShopBlockSupport::isWrappedByChrome($options);
        $ctx = [
            'title'                  => trim((string) ($options['title'] ?? '')),
            'subtitle'               => trim((string) ($options['subtitle'] ?? '')),
            'billing_period'         => trim((string) ($options['billing_period'] ?? '')),
            'variant'                => $variant,
            'plans'                  => $plans,
            'comparison_rows'        => $rows,
            'currency_code'          => $currencyCtx['active_code'],
            'base_currency'          => $currencyCtx['base_code'],
            'show_price_mode_toggle' => $showToggle,
            'effective_price_mode'   => $isNetMode ? 'net' : 'gross',
            'price_display_locked'   => $isLocked,
            'gross_label'            => strtoupper(ShopBlockSupport::t(
                $this->translator, 'shop_b2b_gross_label', 'Gross', [], $locale
            )),
            'net_label'              => strtoupper(ShopBlockSupport::t(
                $this->translator, 'shop_b2b_net_label', 'Net', [], $locale
            )),
            'net_suffix'             => ShopBlockSupport::t(
                $this->translator, 'shop_price_net_suffix', 'net', [], $locale
            ),
            'gross_suffix'           => ShopBlockSupport::t(
                $this->translator, 'shop_price_gross_suffix', 'gross', [], $locale
            ),
            'wrapped_by_chrome'      => $wrapped,
        ];

        return ShopBlockSupport::renderTwig($this->twig, 'shop/plugins/pricing_comparison.twig', $ctx)
            ?? $this->renderFallback($ctx);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{base_code: string, active_code: string, rate: float}
     */
    private function resolveCurrencyContext(array $options): array
    {
        $svc = $this->currencyService ?? new StorefrontCurrencyService();
        $baseCode = trim((string) ($options['base_currency'] ?? '')) ?: $svc->resolveBaseCurrencyCode();
        $requested = strtoupper(trim((string) ($options['currency_code'] ?? $options['active_currency'] ?? $baseCode)));
        $snap = $requested !== '' ? $svc->resolveCurrencySnapshot($requested) : [
            'code' => $baseCode, 'rate' => 1.0, 'is_base' => true,
        ];
        $activeCode = (string) ($snap['code'] ?? $baseCode);
        $rate = max(0.00000001, (float) ($snap['rate'] ?? 1.0));

        return ['base_code' => $baseCode, 'active_code' => $activeCode, 'rate' => $rate];
    }

    /**
     * @param array{base_code: string, active_code: string, rate: float} $currencyCtx
     * @return list<array<string, mixed>>
     */
    private function normalizePlans(
        mixed $rawPlans, float $taxRate, array $currencyCtx, string $base, string $locale
    ): array {
        if (!is_array($rawPlans)) {
            return [];
        }
        $normalized = [];
        foreach (array_slice($rawPlans, 0, 6) as $idx => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $plan = $this->normalizeSinglePlan($raw, (int) $idx, $taxRate, $currencyCtx, $base, $locale);
            if ($plan !== null) {
                $normalized[] = $plan;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed>                                    $raw
     * @param array{base_code: string, active_code: string, rate: float} $currencyCtx
     * @return array<string, mixed>|null
     */
    private function normalizeSinglePlan(
        array $raw, int $idx, float $taxRate, array $currencyCtx, string $base, string $locale
    ): ?array {
        $name = trim((string) ($raw['name'] ?? $raw['title'] ?? ''));
        if ($name === '') {
            return null;
        }
        [$netBase, $grossBase, $isCustom] = $this->resolveNetAndGrossAmounts($raw, $taxRate);
        $dispGross = $this->projectDisplayAmount($grossBase, $currencyCtx);
        $dispNet = $this->projectDisplayAmount($netBase, $currencyCtx);
        $code = preg_replace('/[^a-z0-9_-]/i', '', (string) ($raw['code'] ?? ('plan_' . ($idx + 1)))) ?: 'plan';
        $rawUrl = trim((string) ($raw['cta_url'] ?? ''));
        $fallbackHref = $base !== '' ? $base : '/';
        $ctaUrl = $rawUrl !== '' ? SafeStorefrontUrlFilter::sanitize($rawUrl, $fallbackHref) : '';

        return [
            'code'              => strtolower($code),
            'name'              => $name,
            'badge'             => trim((string) ($raw['badge'] ?? '')),
            'description'       => trim((string) ($raw['description'] ?? '')),
            'is_featured'       => !empty($raw['is_featured']),
            'is_custom_price'   => $isCustom,
            'custom_price_text' => trim((string) ($raw['custom_price_text'] ?? 'Custom')),
            'price_net_base'    => number_format($netBase, 2, '.', ''),
            'price_gross_base'  => number_format($grossBase, 2, '.', ''),
            'formatted_gross'   => ShopBlockSupport::formatPrice($dispGross, $currencyCtx['active_code'], $locale),
            'formatted_net'     => ShopBlockSupport::formatPrice($dispNet, $currencyCtx['active_code'], $locale),
            'period_label'      => trim((string) ($raw['period'] ?? $raw['billing_period'] ?? '')),
            'cta_label'         => trim((string) ($raw['cta_label'] ?? '')),
            'cta_url'           => $ctaUrl,
            'open_in_new_tab'   => !empty($raw['open_in_new_tab']),
            'features'          => $this->extractScalarFeatures($raw['features'] ?? null),
        ];
    }

    /** @return list<string> */
    private function extractScalarFeatures(mixed $rawFeatures): array
    {
        if (!is_array($rawFeatures)) {
            return [];
        }
        $features = [];
        foreach ($rawFeatures as $feat) {
            $txt = is_scalar($feat) ? trim((string) $feat) : '';
            if ($txt !== '') {
                $features[] = $txt;
            }
        }

        return $features;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{0: float, 1: float, 2: bool}
     */
    private function resolveNetAndGrossAmounts(array $raw, float $taxRate): array
    {
        $hasNet = isset($raw['price_net']) && is_numeric($raw['price_net']);
        $hasGross = isset($raw['price_gross']) && is_numeric($raw['price_gross']);
        if (!$hasNet && !$hasGross) {
            return [0.0, 0.0, !empty($raw['custom_price_text'])];
        }
        $mult = 1.0 + ($taxRate / 100.0);
        $net = $hasNet ? max(0.0, (float) $raw['price_net']) : round(max(0.0, (float) $raw['price_gross']) / $mult, 2);
        $gross = $hasGross ? max(0.0, (float) $raw['price_gross']) : round($net * $mult, 2);

        return [$net, $gross, false];
    }

    /** @param array{base_code: string, active_code: string, rate: float} $ctx */
    private function projectDisplayAmount(float $baseAmount, array $ctx): float
    {
        return ($ctx['active_code'] === $ctx['base_code'] || $ctx['rate'] <= 0.0)
            ? round($baseAmount, 2)
            : round($baseAmount / $ctx['rate'], 2);
    }

    /**
     * @param list<array<string, mixed>> $plans
     * @return list<array{label: string, cells: list<array{type: string, text: string}>}>
     */
    private function normalizeComparisonRows(mixed $rawRows, array $plans): array
    {
        if (!is_array($rawRows)) {
            return [];
        }
        $rows = [];
        foreach (array_slice($rawRows, 0, 40) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? $row['feature'] ?? ''));
            $vals = is_array($row['values'] ?? null) ? $row['values'] : [];
            if ($label !== '' && $vals !== []) {
                $rows[] = ['label' => $label, 'cells' => $this->buildComparisonCells($vals, $plans)];
            }
        }

        return $rows;
    }

    /**
     * @param array<int|string, mixed>   $vals
     * @param list<array<string, mixed>> $plans
     * @return list<array{type: string, text: string}>
     */
    private function buildComparisonCells(array $vals, array $plans): array
    {
        $cells = [];
        foreach ($plans as $idx => $plan) {
            $rawVal = $vals[$plan['code']] ?? ($vals[$idx] ?? false);
            if (is_bool($rawVal)) {
                $cells[] = ['type' => $rawVal ? 'yes' : 'no', 'text' => ''];
            } else {
                $strVal = trim((string) $rawVal);
                $cells[] = ['type' => 'text', 'text' => $strVal !== '' ? $strVal : '—'];
            }
        }

        return $cells;
    }

    /** @param array<string, mixed> $options */
    private function resolveVariant(array $options): string
    {
        $raw = strtolower(trim((string) ($options['display_variant'] ?? $options['variant'] ?? 'default')));

        return in_array($raw, self::SUPPORTED_VARIANTS, true) ? $raw : 'default';
    }

    /** @param array<string, mixed> $ctx */
    private function renderFallback(array $ctx): string
    {
        $e = ShopBlockSupport::esc(...);
        $cards = '';
        /** @var list<array<string, mixed>> $plans */
        $plans = $ctx['plans'];
        $isNet = ($ctx['effective_price_mode'] ?? 'gross') === 'net';
        foreach ($plans as $p) {
            $fmtPrimary = $isNet ? (string) $p['formatted_net'] : (string) $p['formatted_gross'];
            $priceHtml = !empty($p['is_custom_price'])
                ? '<strong>' . $e((string) $p['custom_price_text']) . '</strong>'
                : '<strong data-price-gross="' . $e((string) $p['price_gross_base'])
                    . '" data-price-net="' . $e((string) $p['price_net_base']) . '">'
                    . $e($fmtPrimary) . '</strong>';
            $cards .= '<article class="shop-card p-4"><h3>' . $e((string) $p['name'])
                . '</h3>' . $priceHtml . '</article>';
        }

        return '<section class="shop-pricing-matrix">' . $cards . '</section>';
    }
}
