<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Auth\TierShowcase\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Tier Showcase Page Plugin (`login-showcase` position).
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
        $tier = strtolower((string) ($options['active_tier'] ?? 'panel'));
        $showcaseTitle = match ($tier) {
            'workspace' => 'Daily Customer & Sales Operations',
            'cms'       => 'Public CMS & Storefront Operations',
            default     => 'System-Wide Administration',
        };

        return $this->renderPluginTemplate(
            'tier_showcase',
            array_merge($options, [
                'display_variant' => $variant,
                'showcase_title'  => $showcaseTitle,
            ]),
            'auth/partials/tier_showcase.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }
}
