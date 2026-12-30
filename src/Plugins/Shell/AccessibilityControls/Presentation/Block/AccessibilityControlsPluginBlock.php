<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\AccessibilityControls\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Accessibility & Theme Mode Controls Page Plugin (`topbar` / `header-prefs` position).
 */
final readonly class AccessibilityControlsPluginBlock extends AbstractConfigurablePluginBlock
{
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

        return $this->renderPluginTemplate(
            'a11y_controls',
            $viewData,
            'blocks/accessibility_controls.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
