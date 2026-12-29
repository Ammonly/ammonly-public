<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Calendar Quick Action UI Plugin Block (`Calendar` Module, `status` position).
 *
 * Renders `#btn-topbar-calendar` via overrideable `blocks/quick_action_button.twig`
 * when the `calendar` module is active in the current tier.
 */
final readonly class CalendarQuickActionPluginBlock extends AbstractConfigurablePluginBlock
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
        if (!$this->isTierModuleEnabled('calendar', $options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $href = rtrim((string) ($options['base_path'] ?? ''), '/') . '/calendar';
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_calendar_module', 'Calendar');

        $rendered = $this->renderBlockTemplate('blocks/quick_action_button.twig', [
            'variant'        => $variant,
            'href'           => $href,
            'button_id'      => 'btn-topbar-calendar',
            'icon_cls'       => 'bi-calendar3 fs-3',
            'wcag_icon_cls'  => 'bi-calendar3',
            'label'          => $label,
            'badge_id'       => '',
            'responsive_cls' => 'd-none d-md-inline-flex',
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
                '<a href="%s" id="btn-topbar-calendar" '
                . 'class="btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1" title="%s" aria-label="%s">'
                . '<i class="bi bi-calendar3" aria-hidden="true"></i><span>%s</span></a>',
                $hrefEsc,
                $labelEsc,
                $labelEsc,
                $labelEsc
            );
        }

        return sprintf(
            '<a href="%s" class="btn btn-icon btn-ghost-secondary rounded-circle position-relative '
            . 'd-none d-md-inline-flex" id="btn-topbar-calendar" data-bs-toggle="tooltip" '
            . 'data-bs-placement="bottom" title="%s" aria-label="%s">'
            . '<i class="bi bi-calendar3 fs-3 text-body" aria-hidden="true"></i></a>',
            $hrefEsc,
            $labelEsc,
            $labelEsc
        );
    }
}
