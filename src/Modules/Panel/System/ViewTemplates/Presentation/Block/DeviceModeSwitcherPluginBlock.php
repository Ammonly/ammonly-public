<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\ViewTemplates\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Device Density / Mode Switcher UI Plugin Block (`ViewTemplates` Module `#1080`).
 *
 * Renders a compact 38px 3-icon segmented pill in `topbar`/`status` positions (`auto`/`segmented_icons`)
 * or a full labeled radio group in `login`/`sidebar-*` via overrideable `blocks/device_mode_switcher.twig`.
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

        $viewData = [
            'variant'         => $variant,
            'is_compact_pill' => $isCompactPill,
            'group_label'     => $groupLabel,
            'modes'           => $modes,
        ];

        $rendered = $this->renderBlockTemplate('blocks/device_mode_switcher.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($modes, $groupLabel, $isCompactPill);
    }

    /** @param list<array{id: string, val: string, icon: string, label: string, checked: bool}> $modes */
    private function renderFallbackHtml(array $modes, string $groupLabel, bool $isCompactPill): string
    {
        $radiosHtml = '';
        foreach ($modes as $mode) {
            $lblEsc = $this->esc($mode['label']);
            $checked = $mode['checked'] ? ' checked' : '';
            $activeSuffix = $mode['checked'] ? ' is-active' : '';
            $btnCls = $isCompactPill
                ? ('ammonly-device-opt' . $activeSuffix)
                : 'auth-ui-mode-btn';
            $textSpan = $isCompactPill ? '' : sprintf('<span>%s</span>', $lblEsc);
            $radiosHtml .= sprintf(
                '<input type="radio" class="btn-check" name="ui_mode" form="login-form" id="%s" '
                . 'value="%s" autocomplete="off"%s>'
                . '<label class="%s" for="%s" title="%s" aria-label="%s">'
                . '<i class="bi %s" aria-hidden="true"></i>%s</label>',
                $mode['id'],
                $mode['val'],
                $checked,
                $btnCls,
                $mode['id'],
                $lblEsc,
                $lblEsc,
                $mode['icon'],
                $textSpan
            );
        }

        $groupEsc = $this->esc($groupLabel);
        if ($isCompactPill) {
            return sprintf(
                '<div class="ammonly-plugin-device-mode ammonly-dock-device-pill" role="radiogroup" '
                . 'aria-label="%s">%s</div>',
                $groupEsc,
                $radiosHtml
            );
        }

        return sprintf(
            '<div class="ammonly-plugin-device-mode">'
            . '<span class="form-label small fw-semibold mb-1 d-block">%s</span>'
            . '<div class="auth-ui-mode-bar" role="radiogroup" aria-label="%s">%s</div></div>',
            $groupEsc,
            $groupEsc,
            $radiosHtml
        );
    }
}
