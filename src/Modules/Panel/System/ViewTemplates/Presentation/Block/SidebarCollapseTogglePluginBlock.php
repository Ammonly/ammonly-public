<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\ViewTemplates\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Sidebar Collapse/Expand Toggle UI Plugin Block (`ViewTemplates` `#1080`, `sidebar-bottom`).
 *
 * Replaces the previously hardcoded `#btn-toggle-main-sidebar` control in `_sidebar.twig` so every
 * interactive shell button is managed via `#1081` UI plugins and overrideable `blocks/*.twig`.
 */
final readonly class SidebarCollapseTogglePluginBlock extends AbstractConfigurablePluginBlock
{
    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['default', 'labeled'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $variant = $this->resolveVariant($options);
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('ui_collapse_sidebar', 'Collapse or expand sidebar');

        $rendered = $this->renderBlockTemplate('blocks/sidebar_collapse_toggle.twig', [
            'variant' => $variant,
            'label'   => $label,
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        $labelEsc = $this->esc($label);
        $btnCls = $variant === 'labeled'
            ? 'btn btn-sm btn-ghost-secondary gap-1'
            : 'btn btn-icon btn-ghost-secondary rounded-circle';
        $textSpan = $variant === 'labeled' ? sprintf('<span class="small fw-medium">%s</span>', $labelEsc) : '';

        return sprintf(
            '<button class="%s ammonly-plugin-sidebar-collapse" type="button" id="btn-toggle-main-sidebar" '
            . 'data-bs-toggle="tooltip" data-bs-placement="right" title="%s" aria-label="%s">'
            . '<i class="bi bi-layout-sidebar-inset fs-3 text-body" aria-hidden="true"></i>%s</button>',
            $btnCls,
            $labelEsc,
            $labelEsc,
            $textSpan
        );
    }
}
