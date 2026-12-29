<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\ViewTemplates\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Accessibility & Theme Mode Controls UI Plugin Block (`ViewTemplates` Module `#1080`).
 *
 * Renders WCAG 2.2 font scaling controls (`#wcag-font-dec` A-, `#wcag-font-reset` A, `#wcag-font-inc` A+)
 * and light/dark/high-contrast toggle (`#btn-auth-theme-toggle` / `#wcag-contrast-toggle` / shop toggles)
 * via overrideable `blocks/accessibility_controls.twig`.
 */
final readonly class AccessibilityControlsPluginBlock extends AbstractConfigurablePluginBlock
{
    private const string ACTIVE_CLS = ' is-active';
    private const string ARIA_PRESSED_TRUE = 'aria-pressed="true"';
    private const string ARIA_PRESSED_FALSE = 'aria-pressed="false"';

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['auto', 'compact_icons', 'expanded_wcag', 'shop_pills'];
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'auto'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options, 'auto');
        $curFont = strtolower(trim((string) ($options['active_font_size'] ?? 'normal')));
        $isWcag = $this->isWcag($options) || $variant === 'expanded_wcag';
        $isShop = $this->isStorefrontSurface($options) || $variant === 'shop_pills';
        $isDark = strtolower(trim((string) ($options['active_theme_mode'] ?? 'light'))) === 'dark';

        $modeKey = $isWcag ? 'ui_toggle_high_contrast' : 'ui_toggle_theme_mode';
        $modeFallback = $isWcag ? 'Toggle high contrast' : 'Toggle light or dark mode';
        $modeLabelOverride = trim((string) ($options['mode_toggle_label'] ?? ''));

        $viewData = [
            'variant'     => $variant,
            'cur_font'    => $curFont,
            'is_wcag'     => $isWcag,
            'is_shop'     => $isShop,
            'is_dark'     => $isDark,
            'scale_label' => trim((string) ($options['font_scale_label'] ?? ''))
                ?: $this->translate('ui_font_reset', 'Font size'),
            'dec_label'   => trim((string) ($options['font_dec_label'] ?? ''))
                ?: $this->translate('ui_font_decrease', 'Decrease font size'),
            'reset_label' => trim((string) ($options['font_reset_label'] ?? ''))
                ?: $this->translate('ui_font_reset', 'Reset font size'),
            'inc_label'   => trim((string) ($options['font_inc_label'] ?? ''))
                ?: $this->translate('ui_font_increase', 'Increase font size'),
            'mode_label'  => $modeLabelOverride !== ''
                ? $modeLabelOverride
                : $this->translate($modeKey, $modeFallback),
            'wcag_label'  => $this->translate('shop_wcag_toggle_label', 'WCAG AAA contrast', 'shop'),
        ];

        $rendered = $this->renderBlockTemplate('blocks/accessibility_controls.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($viewData);
    }

    /** @param array<string, mixed> $d */
    private function renderFallbackHtml(array $d): string
    {
        if (!empty($d['is_shop'])) {
            return $this->renderShopFallbackHtml($d);
        }

        $isWcag = !empty($d['is_wcag']);
        $curFont = (string) $d['cur_font'];
        $btnBase = $isWcag ? 'btn wcag-a11y-btn fw-bold' : 'auth-dock-btn';
        $decCls = $btnBase . ($isWcag ? '' : ' rounded-end-0 px-2') . ($curFont === 'small' ? self::ACTIVE_CLS : '');
        $rstCls = $btnBase . ($isWcag ? '' : ' rounded-0 border-start-0 border-end-0 px-2')
            . ($curFont === 'normal' ? self::ACTIVE_CLS : '');
        $incCls = $btnBase . ($isWcag ? '' : ' rounded-start-0 px-2') . ($curFont === 'large' ? self::ACTIVE_CLS : '');

        $fontGroup = sprintf(
            '<div class="btn-group auth-font-group" role="group" aria-label="%s">'
            . '<button type="button" class="%s" id="wcag-font-dec" title="%s" aria-label="%s">A-</button>'
            . '<button type="button" class="%s" id="wcag-font-reset" title="%s" %s '
            . 'aria-label="%s">A</button>'
            . '<button type="button" class="%s" id="wcag-font-inc" title="%s" aria-label="%s">A+</button></div>',
            $this->esc((string) $d['scale_label']),
            $decCls,
            $this->esc((string) $d['dec_label']),
            $this->esc((string) $d['dec_label']),
            $rstCls,
            $this->esc((string) $d['reset_label']),
            $curFont === 'normal' ? self::ARIA_PRESSED_TRUE : self::ARIA_PRESSED_FALSE,
            $this->esc((string) $d['reset_label']),
            $incCls,
            $this->esc((string) $d['inc_label']),
            $this->esc((string) $d['inc_label'])
        );

        $modeEsc = $this->esc((string) $d['mode_label']);
        $pressedAttr = !empty($d['is_dark']) ? self::ARIA_PRESSED_TRUE : self::ARIA_PRESSED_FALSE;
        $modeBtn = $isWcag
            ? sprintf(
                '<button type="button" class="btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1" '
                . 'id="wcag-contrast-toggle" title="%s" %s aria-label="%s">'
                . '<i class="bi bi-circle-half" aria-hidden="true"></i><span>%s</span></button>',
                $modeEsc,
                $pressedAttr,
                $modeEsc,
                $modeEsc
            )
            : sprintf(
                '<button type="button" class="auth-dock-btn" id="btn-auth-theme-toggle" title="%s" aria-label="%s">'
                . '<i class="bi bi-moon-stars-fill" aria-hidden="true"></i></button>',
                $modeEsc,
                $modeEsc
            );

        return '<div class="d-inline-flex align-items-center gap-2 ammonly-plugin-a11y-controls">'
            . $fontGroup . $modeBtn . '</div>';
    }

    /** @param array<string, mixed> $d */
    private function renderShopFallbackHtml(array $d): string
    {
        $icon = !empty($d['is_dark']) ? 'bi-sun-fill' : 'bi-moon-stars-fill';
        $darkPressed = !empty($d['is_dark']) ? self::ARIA_PRESSED_TRUE : self::ARIA_PRESSED_FALSE;

        return sprintf(
            '<div class="d-inline-flex align-items-center gap-1 ammonly-plugin-a11y-controls ammonly-plugin-a11y-shop">'
            . '<button type="button" class="shop-action-pill shop-theme-toggle" id="btn-shop-theme-toggle" '
            . 'data-shop-theme-toggle="1" %s title="%s" aria-label="%s">'
            . '<i class="bi %s" aria-hidden="true"></i></button></div>',
            $darkPressed,
            $this->esc((string) $d['mode_label']),
            $this->esc((string) $d['mode_label']),
            $icon
        );
    }
}
