<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Mentions (`@`) Quick Action UI Plugin Block (`Comments` Module, `status` position).
 *
 * Renders `#btn-topbar-mentions` + `#topbar-mentions-badge` via overrideable `blocks/quick_action_button.twig`
 * across `tabler`, `wcag`, and imported shell templates.
 */
final readonly class MentionsQuickActionPluginBlock extends AbstractConfigurablePluginBlock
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
        if (!$this->isTierModuleEnabled('comments', $options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $href = rtrim((string) ($options['base_path'] ?? ''), '/') . '/mentions';
        $label = trim((string) ($options['label'] ?? '')) ?: $this->translate('ui_mentions_inbox', 'Mentions (@)');

        $rendered = $this->renderBlockTemplate('blocks/quick_action_button.twig', [
            'variant'        => $variant,
            'href'           => $href,
            'button_id'      => 'btn-topbar-mentions',
            'icon_cls'       => 'bi-at fs-2',
            'wcag_icon_cls'  => 'bi-at',
            'label'          => $label,
            'badge_id'       => 'topbar-mentions-badge',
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
                '<a href="%s" id="btn-topbar-mentions" '
                . 'class="btn wcag-a11y-btn fw-bold d-inline-flex align-items-center gap-1" title="%s" aria-label="%s">'
                . '<i class="bi bi-at" aria-hidden="true"></i><span>%s</span>'
                . '<span id="topbar-mentions-badge" '
                . 'class="badge bg-red text-white rounded-pill topbar-action-badge d-none"></span></a>',
                $hrefEsc,
                $labelEsc,
                $labelEsc,
                $labelEsc
            );
        }

        return sprintf(
            '<a href="%s" class="btn btn-icon btn-ghost-secondary rounded-circle position-relative '
            . 'd-none d-md-inline-flex" id="btn-topbar-mentions" data-bs-toggle="tooltip" '
            . 'data-bs-placement="bottom" data-bs-title="%s" aria-label="%s">'
            . '<i class="bi bi-at fs-2 text-body" aria-hidden="true"></i>'
            . '<span id="topbar-mentions-badge" '
            . 'class="badge bg-red text-white rounded-pill topbar-action-badge d-none"></span></a>',
            $hrefEsc,
            $labelEsc,
            $labelEsc
        );
    }
}
