<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Commerce\CmsB2bControls\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver;

/**
 * Atomic Storefront B2B Net/Gross & Multi-Currency Controls Page Plugin (`status` / `header-prefs` position).
 */
final readonly class CmsB2bControlsPluginBlock extends AbstractConfigurablePluginBlock
{
    public const array SUPPORTED_VARIANTS = ['default', 'compact'];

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
        $variant = $this->resolveVariant($options);
        $baseCurr = self::normalizeCode($options['base_currency'] ?? ($options['storefront_config']['currency'] ?? ''));
        $currencies = $this->normalizeCurrencies($options['storefront_currencies'] ?? null, $baseCurr);
        [$showPriceToggle, $showCurrencySelect, $isNetActive] = $this->resolveVisibility($options, $currencies);
        $viewData = [
            'variant'                => $variant,
            'currencies'             => $currencies,
            'show_price_mode_toggle' => $showPriceToggle,
            'show_currency_select'   => $showCurrencySelect,
            'is_net_active'          => $isNetActive,
            'toggle_label'           => $this->translate(
                'shop_b2b_mode_aria',
                'Toggle net or gross pricing display',
                'cms',
            ),
            'gross_label'            => mb_strtoupper($this->translate('shop_b2b_gross_label', 'Gross', 'cms')),
            'net_label'              => mb_strtoupper($this->translate('shop_b2b_net_label', 'Net', 'cms')),
            'currency_label'         => $this->translate('shop_currency_aria', 'Select store currency', 'cms'),
        ];

        $themeRendered = $this->renderBlockTemplate('cms/blocks/storefront_b2b_controls.twig', $viewData);
        if ($themeRendered !== null) {
            return $themeRendered;
        }
        if ($variant === 'compact' || (!$showPriceToggle && !$showCurrencySelect)) {
            return '';
        }

        return $this->renderPluginTemplate(
            'b2b_controls',
            $viewData,
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed>                                                $options
     * @param list<array{code: string, exchange_rate: float, rate_formatted: string}> $currencies
     * @return array{0: bool, 1: bool, 2: bool}
     */
    private function resolveVisibility(array $options, array $currencies): array
    {
        $rawSetting = (string) ($options['price_display_mode']
            ?? ($options['storefront_config']['price_display_mode'] ?? 'gross'));
        $isLocked = !empty($options['price_display_locked']) || TierPriceDisplayModeResolver::isLocked($rawSetting);
        $effMode = (string) ($options['effective_price_mode']
            ?? TierPriceDisplayModeResolver::defaultDisplayMode($rawSetting));
        $showToggle = !$isLocked && (
            !array_key_exists('show_price_mode_toggle', $options)
            || filter_var($options['show_price_mode_toggle'], FILTER_VALIDATE_BOOL)
        );
        $showCurrency = $currencies !== [] && (
            !array_key_exists('show_currency_select', $options)
            || filter_var($options['show_currency_select'], FILTER_VALIDATE_BOOL)
        );

        return [$showToggle, $showCurrency, strtolower(trim($effMode)) === 'net'];
    }

    /**
     * @return list<array{code: string, exchange_rate: float, rate_formatted: string}>
     */
    private function normalizeCurrencies(mixed $raw, string $baseCurr): array
    {
        $fallbackList = $baseCurr !== ''
            ? [['code' => $baseCurr, 'exchange_rate' => 1.0, 'rate_formatted' => '1.0000']]
            : [];
        $list = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            $code = is_array($item) ? self::normalizeCode($item['code'] ?? '') : '';
            if ($code !== '') {
                $rate = is_numeric($item['exchange_rate'] ?? null) ? (float) $item['exchange_rate'] : 1.0;
                $safeRate = $rate > 0.0 ? $rate : 1.0;
                $list[] = [
                    'code'           => $code,
                    'exchange_rate'  => $safeRate,
                    'rate_formatted' => sprintf('%.4f', $safeRate),
                ];
            }
        }

        return $list !== [] ? $list : $fallbackList;
    }

    private static function normalizeCode(mixed $raw): string
    {
        $code = is_scalar($raw) ? strtoupper(trim((string) $raw)) : '';

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : '';
    }
}
