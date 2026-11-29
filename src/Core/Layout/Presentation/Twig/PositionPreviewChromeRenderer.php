<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Layout\Presentation\Twig;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Renders non-destructive `?tp=1` visual position inspector frames with Quick-Jump links
 * ("Edit Plugin" / "+ Add HTML Block") exclusively for authorized operators.
 *
 * @package App\Core\Layout\Presentation\Twig
 */
final readonly class PositionPreviewChromeRenderer
{
    /**
     * Wraps position output in an authorized `?tp=1` visual inspector frame with quick-jump links.
     *
     * @param list<array<string, mixed>> $plugins Active plugin rows in this position.
     */
    public static function wrap(
        string $positionCode,
        string $themeName,
        string $html,
        array $plugins = [],
        string $tierSlug = 'shop',
    ): string {
        $posEsc = htmlspecialchars($positionCode, ENT_QUOTES, 'UTF-8');
        $themeEsc = htmlspecialchars($themeName, ENT_QUOTES, 'UTF-8');
        $statusBadge = trim($html) !== '' ? 'Active' : 'Empty Slot';
        $resolvedTier = AppTier::tryFromProfile($tierSlug);
        $safeTier = $resolvedTier !== null ? $resolvedTier->value : 'shop';
        $addUrl = sprintf(
            '/panel/system/widgets-layout/create?tier=%s&position_code=%s&widget_type=custom_html',
            rawurlencode($safeTier),
            rawurlencode($positionCode)
        );

        $pluginLinks = self::renderPluginQuickLinks($plugins, $safeTier);
        $actionsBar = '<div class="d-flex align-items-center flex-wrap gap-1">'
            . $pluginLinks
            . '<a href="' . htmlspecialchars($addUrl, ENT_QUOTES, 'UTF-8') . '" '
            . 'class="badge bg-success-lt text-success text-decoration-none ammonly-tp-action-link" '
            . 'target="_blank" rel="noopener noreferrer">'
            . '<i class="bi bi-plus-circle me-1" aria-hidden="true"></i>Add HTML</a>'
            . '<span class="badge bg-secondary-lt text-secondary">' . $statusBadge . '</span>'
            . '</div>';

        return sprintf(
            '<div class="ammonly-tp-preview border border-primary rounded-3 p-2 my-1" '
            . 'data-tp-position="%s" data-tp-theme="%s">'
            . '<div class="d-flex align-items-center justify-content-between flex-wrap gap-1 mb-1">'
            . '<span class="badge bg-primary text-white font-monospace">[Position: %s]</span>'
            . '%s</div>%s</div>',
            $posEsc,
            $themeEsc,
            $posEsc,
            $actionsBar,
            $html
        );
    }

    /** @param list<array<string, mixed>> $plugins */
    private static function renderPluginQuickLinks(array $plugins, string $safeTier): string
    {
        $out = '';
        foreach (array_slice($plugins, 0, 4) as $plugin) {
            $id = (int) ($plugin['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $title = trim((string) ($plugin['title'] ?? ('Plugin #' . $id)));
            $editUrl = sprintf('/panel/system/widgets-layout/%d?tier=%s', $id, rawurlencode($safeTier));
            $out .= '<a href="' . htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') . '" '
                . 'class="badge bg-primary-lt text-primary text-decoration-none ammonly-tp-action-link" '
                . 'target="_blank" rel="noopener noreferrer" '
                . 'title="Edit plugin in 8/12 Visual Studio">'
                . '<i class="bi bi-pencil-square me-1" aria-hidden="true"></i>'
                . htmlspecialchars(mb_substr($title, 0, 28), ENT_QUOTES, 'UTF-8')
                . '</a>';
        }

        return $out;
    }
}
