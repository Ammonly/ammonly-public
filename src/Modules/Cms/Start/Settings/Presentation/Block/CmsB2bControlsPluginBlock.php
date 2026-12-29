<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Settings\Domain\Service\TierPriceDisplayModeResolver;

/**
 * Atomic Storefront B2B Net/Gross & Multi-Currency Controls UI Plugin Block (`status` position).
 *
 * Allows pure B2C or `*_only` storefronts to toggle off B2B pricing controls independently from
 * multi-currency selection (`#122`).
 *
 * @package App\Modules\Cms\Presentation\Block
 */
final readonly class CmsB2bControlsPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'compact'];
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
                'shop_b2b_mode_aria', 'Toggle net or gross pricing display', 'cms'
            ),
            'gross_label'            => mb_strtoupper($this->translate('shop_b2b_gross_label', 'Gross', 'cms')),
            'net_label'              => mb_strtoupper($this->translate('shop_b2b_net_label', 'Net', 'cms')),
            'currency_label'         => $this->translate('shop_currency_aria', 'Select store currency', 'cms'),
        ];

        return $this->renderBlockTemplate('cms/blocks/storefront_b2b_controls.twig', $viewData)
            ?? $this->renderFallbackHtml($viewData);
    }

    /**
     * @param array<string, mixed>                        $options
     * @param list<array{code: string, exchange_rate: float}> $currencies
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

    /** @param array<string, mixed> $viewData */
    private function renderFallbackHtml(array $viewData): string
    {
        $hasControl = !empty($viewData['show_price_mode_toggle']) || !empty($viewData['show_currency_select']);
        if (($viewData['variant'] ?? 'default') === 'compact' || !$hasControl) {
            return '';
        }
        $btnHtml = '';
        if (!empty($viewData['show_price_mode_toggle'])) {
            $toggleEsc = $this->esc((string) $viewData['toggle_label']);
            $grossEsc = $this->esc((string) $viewData['gross_label']);
            $netEsc = $this->esc((string) $viewData['net_label']);
            $isNet = !empty($viewData['is_net_active']);
            $pressedAttr = $isNet ? 'aria-pressed="true"' : 'aria-pressed="false"';
            $btnHtml = sprintf(
                '<button type="button" class="shop-action-pill d-none d-md-inline-flex align-items-center gap-1 '
                . 'py-1 px-2 extra-small fw-bold" data-shop-price-mode-toggle %s '
                . 'title="%s" aria-label="%s"><i class="bi bi-calculator" aria-hidden="true"></i>'
                . '<span data-price-mode-label data-gross-label="%s" data-net-label="%s">%s</span></button>',
                $pressedAttr, $toggleEsc, $toggleEsc, $grossEsc, $netEsc, $isNet ? $netEsc : $grossEsc
            );
        }

        $selHtml = '';
        if (!empty($viewData['show_currency_select']) && is_array($viewData['currencies'] ?? null)) {
            $optsHtml = '';
            foreach ($viewData['currencies'] as $cur) {
                $optsHtml .= sprintf(
                    '<option value="%s" data-rate="%.4f">%s</option>',
                    $this->esc((string) $cur['code']), (float) $cur['exchange_rate'], $this->esc((string) $cur['code'])
                );
            }
            $currEsc = $this->esc((string) $viewData['currency_label']);
            $selHtml = sprintf(
                '<select class="form-select form-select-sm shop-action-pill d-none d-xl-inline-block '
                . 'w-auto py-1 px-2 extra-small fw-bold" data-shop-currency-select title="%s" aria-label="%s">%s'
                . '</select>',
                $currEsc, $currEsc, $optsHtml
            );
        }

        return '<div class="d-inline-flex align-items-center gap-2 ammonly-plugin-shop-b2b">'
            . $btnHtml . $selHtml . '</div>';
    }

    /**
     * @return list<array{code: string, exchange_rate: float}>
     */
    private function normalizeCurrencies(mixed $raw, string $baseCurr): array
    {
        $fallbackList = $baseCurr !== '' ? [['code' => $baseCurr, 'exchange_rate' => 1.0]] : [];
        $list = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            $code = is_array($item) ? self::normalizeCode($item['code'] ?? '') : '';
            if ($code !== '') {
                $rate = is_numeric($item['exchange_rate'] ?? null) ? (float) $item['exchange_rate'] : 1.0;
                $list[] = ['code' => $code, 'exchange_rate' => $rate > 0.0 ? $rate : 1.0];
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
