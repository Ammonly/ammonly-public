<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Atomic Global Tier Switcher UI Plugin Block (`sidebar-bottom` position in `panel`).
 *
 * Renders `#sidebar-tier-switcher` (`data-action="switch-admin-tier"`) through overrideable
 * `blocks/tier_switcher.twig` so Panel administrators can switch target management tier context.
 */
final readonly class TierSwitcherPluginBlock extends AbstractConfigurablePluginBlock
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
        $profile = strtolower(trim((string) ($options['app_profile'] ?? 'panel')));
        if ($profile !== 'panel') {
            return '';
        }

        $rendered = $this->renderBlockTemplate('blocks/tier_switcher.twig', $options);
        if ($rendered !== null) {
            return $rendered;
        }

        $activeTier = AppTier::tryFromProfile((string) ($options['active_tier'] ?? 'panel')) ?? AppTier::panel();
        $optsHtml = '';
        foreach (AppTier::cases() as $tier) {
            $sel = $tier === $activeTier ? ' selected' : '';
            $optsHtml .= sprintf(
                '<option value="%s" data-tier-url="/panel?tier=%s"%s>%s</option>',
                $this->esc($tier->value),
                $this->esc($tier->value),
                $sel,
                $this->esc($tier->displayName())
            );
        }

        return sprintf(
            '<div class="sidebar-tier-switcher-wrap d-flex align-items-center gap-2 min-w-0">'
            . '<i class="%s text-secondary flex-shrink-0 sidebar-tier-icon" aria-hidden="true"></i>'
            . '<select id="sidebar-tier-switcher" class="form-select form-select-sm sidebar-tier-select min-w-0" '
            . 'data-action="switch-admin-tier" title="Tier" aria-label="Tier">%s</select></div>',
            $this->esc($activeTier->iconClass()),
            $optsHtml
        );
    }
}
