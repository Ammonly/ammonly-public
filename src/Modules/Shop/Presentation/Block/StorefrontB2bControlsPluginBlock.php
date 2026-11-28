<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Storefront B2B Net/Gross & NBP Multi-Currency Controls UI Plugin Block (`status` position).
 *
 * Allows pure B2C storefronts to toggle off B2B pricing controls via `#1081 layout_widgets` without
 * modifying template source files.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class StorefrontB2bControlsPluginBlock extends AbstractConfigurablePluginBlock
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
        $baseCurr = trim((string) ($options['base_currency'] ?? 'PLN')) ?: 'PLN';
        $currencies = $this->normalizeCurrencies($options['storefront_currencies'] ?? null, $baseCurr);
        $currencyLabel = $this->translate('shop_currency_aria', 'Select store currency', 'shop');

        $viewData = [
            'variant'        => $variant,
            'currencies'     => $currencies,
            'currency_label' => $currencyLabel,
        ];

        $rendered = $this->renderBlockTemplate('shop/blocks/storefront_b2b_controls.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }
        if ($variant === 'compact' || $currencies === []) {
            return '';
        }

        $optsHtml = '';
        foreach ($currencies as $cur) {
            $optsHtml .= sprintf(
                '<option value="%s" data-rate="%.4f">%s</option>',
                $this->esc($cur['code']),
                $cur['exchange_rate'],
                $this->esc($cur['code'])
            );
        }

        $currEsc = $this->esc($currencyLabel);

        return sprintf(
            '<div class="d-inline-flex align-items-center gap-2 ammonly-plugin-shop-b2b">'
            . '<select class="form-select form-select-sm shop-action-pill d-none d-xl-inline-block '
            . 'w-auto py-1 px-2 extra-small fw-bold" data-shop-currency-select title="%s" aria-label="%s">%s'
            . '</select></div>',
            $currEsc,
            $currEsc,
            $optsHtml
        );
    }

    /**
     * @return list<array{code: string, exchange_rate: float}>
     */
    private function normalizeCurrencies(mixed $raw, string $baseCurr): array
    {
        if (!is_array($raw) || $raw === []) {
            return [['code' => $baseCurr, 'exchange_rate' => 1.0]];
        }
        $list = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $code = strtoupper(trim((string) ($item['code'] ?? '')));
            if ($code !== '' && preg_match('/^[A-Z]{3}$/', $code) === 1) {
                $rate = is_numeric($item['exchange_rate'] ?? null) ? (float) $item['exchange_rate'] : 1.0;
                $list[] = ['code' => $code, 'exchange_rate' => $rate > 0.0 ? $rate : 1.0];
            }
        }

        return $list !== [] ? $list : [['code' => $baseCurr, 'exchange_rate' => 1.0]];
    }
}
