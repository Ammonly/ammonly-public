<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\DeviceModeSwitcher\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Device Density / Mode Switcher Page Plugin (`topbar` / `status` / `login` position).
 */
final readonly class DeviceModeSwitcherPluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['auto', 'segmented_icons', 'segmented_labeled'];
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
        $curDevice = strtolower(trim((string) ($options['user_ui_mode'] ?? 'desktop')));
        if ($curDevice === 'standard' || !in_array($curDevice, ['desktop', 'tablet', 'mobile'], true)) {
            $curDevice = 'desktop';
        }

        $variant = $this->resolveVariant($options, 'auto');
        $pos = strtolower(trim((string) ($options['position_code'] ?? '')));
        $isCompactPill = $variant === 'segmented_icons'
            || ($variant === 'auto' && in_array($pos, ['topbar', 'status'], true));
        $groupLabel = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('ui_device_mode', 'Device mode');

        $modes = [
            [
                'id'      => 'ui-mode-desktop',
                'val'     => 'desktop',
                'icon'    => 'bi-display',
                'label'   => $this->translate('Desktop', 'Desktop'),
                'checked' => $curDevice === 'desktop',
            ],
            [
                'id'      => 'ui-mode-tablet',
                'val'     => 'tablet',
                'icon'    => 'bi-tablet-landscape',
                'label'   => $this->translate('Tablet', 'Tablet'),
                'checked' => $curDevice === 'tablet',
            ],
            [
                'id'      => 'ui-mode-mobile',
                'val'     => 'mobile',
                'icon'    => 'bi-phone',
                'label'   => $this->translate('Mobile', 'Mobile'),
                'checked' => $curDevice === 'mobile',
            ],
        ];

        return $this->renderPluginTemplate(
            'device_mode_switcher',
            [
                'variant'         => $variant,
                'is_compact_pill' => $isCompactPill,
                'group_label'     => $groupLabel,
                'modes'           => $modes,
            ],
            'blocks/device_mode_switcher.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
