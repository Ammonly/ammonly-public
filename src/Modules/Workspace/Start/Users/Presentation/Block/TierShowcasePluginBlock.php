<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Tier Showcase UI Plugin Block (`Users` Module `#250`, `login-showcase` position).
 *
 * Renders contextual workspace capability summary (`auth/partials/tier_showcase.twig`) on
 * split-screen authentication templates (`tabler`), while remaining omitted in `wcag`.
 */
final readonly class TierShowcasePluginBlock extends AbstractConfigurablePluginBlock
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
        if ($this->isWcag($options)) {
            return '';
        }

        $variant = $this->resolveVariant($options);
        $rendered = $this->renderBlockTemplate(
            'auth/partials/tier_showcase.twig',
            array_merge($options, ['display_variant' => $variant])
        );
        if ($rendered !== null) {
            return $rendered;
        }

        $tier = strtolower((string) ($options['active_tier'] ?? 'panel'));
        $title = match ($tier) {
            'workspace' => 'Daily Customer & Sales Operations',
            'cms'       => 'Public CMS & Storefront Operations',
            default     => 'System-Wide Administration',
        };
        $titleEsc = $this->esc($title);

        return sprintf(
            '<aside class="auth-showcase" aria-label="%s"><h2 class="auth-showcase__title">%s</h2></aside>',
            $titleEsc,
            $titleEsc
        );
    }
}
