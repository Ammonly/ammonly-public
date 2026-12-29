<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Maps Quick Action UI Plugin Block (`Maps` Module, `status` position).
 *
 * Renders `#btn-topbar-maps` via overrideable `blocks/quick_action_button.twig` across
 * `tabler`, `wcag`, and imported shell templates when `maps` is installed in the active tier.
 */
final readonly class MapsQuickActionPluginBlock extends AbstractConfigurablePluginBlock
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
        if (!$this->isTierModuleEnabled('maps', $options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $href = rtrim((string) ($options['base_path'] ?? ''), '/') . '/maps';
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_maps_module', 'Maps');

        $rendered = $this->renderBlockTemplate('blocks/quick_action_button.twig', [
            'variant'        => $variant,
            'href'           => $href,
            'button_id'      => 'btn-topbar-maps',
            'icon_cls'       => 'bi-geo-alt fs-3',
            'wcag_icon_cls'  => 'bi-geo-alt-fill',
            'label'          => $label,
            'badge_id'       => '',
            'responsive_cls' => 'd-none d-lg-inline-flex',
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($href, $label, $this->isWcag($options));
    }

    private function renderFallbackHtml(string $href, string $label, bool $isWcag): string
    {
        $hrefEsc = $this->esc($href);
        $labelEsc = $this->esc($label);
        if ($isWcag) {
            return sprintf(
                '<a href="%s" id="btn-topbar-maps" '
                . 'class="btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1" title="%s" aria-label="%s">'
                . '<i class="bi bi-geo-alt-fill" aria-hidden="true"></i><span>%s</span></a>',
                $hrefEsc,
                $labelEsc,
                $labelEsc,
                $labelEsc
            );
        }

        return sprintf(
            '<a href="%s" class="btn btn-icon btn-ghost-secondary rounded-circle position-relative '
            . 'd-none d-lg-inline-flex" id="btn-topbar-maps" data-bs-toggle="tooltip" '
            . 'data-bs-placement="bottom" data-bs-title="%s" aria-label="%s">'
            . '<i class="bi bi-geo-alt fs-3 text-body" aria-hidden="true"></i></a>',
            $hrefEsc,
            $labelEsc,
            $labelEsc
        );
    }
}
