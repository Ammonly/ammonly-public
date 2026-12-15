<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Asset;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Infrastructure\Twig\AbstractAttributeTwigExtension;
use App\Core\Tier\Domain\Model\AppTier;
use Twig\Attribute\AsTwigFunction;

/**
 * Exposes `resolve_view_asset_scripts()` to Twig layouts for capability-scoped, deduplicated `<script>` loading.
 */
final class TwigViewAssetExtension extends AbstractAttributeTwigExtension
{
    public function __construct(
        private readonly ViewAssetCapabilities $capabilities = new ViewAssetCapabilities(),
    ) {
    }

    /**
     * @return list<string>
     */
    #[AsTwigFunction('resolve_view_asset_scripts')]
    public function resolveViewAssetScripts(
        AppTier $tier,
        string $themeCode,
        ?string $appProfile = null,
        bool $browserExtensionAllowed = false,
        bool $isMobileOrTablet = false,
        string $surfaceProfile = '',
    ): array {
        return $this->capabilities->resolveAdminShellScripts(
            $tier,
            $themeCode,
            (string) ($appProfile ?? ''),
            $browserExtensionAllowed,
            $isMobileOrTablet,
            $surfaceProfile,
        );
    }
}
