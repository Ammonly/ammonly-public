<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;

/**
 * Storefront & CMS Search Box Plugin Block (Joomla 6 mod_finder equivalent).
 *
 * Supports display variants: 'inline_bar' (default), 'compact', 'hero_large'.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class SearchBoxPluginBlock implements BlockInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $rawAction = trim((string) ($options['action_url'] ?? '/shop/search'));
        $actionUrl = htmlspecialchars(
            SafeStorefrontUrlFilter::sanitize($rawAction, '/shop/search'),
            ENT_QUOTES,
            'UTF-8'
        );
        $query = htmlspecialchars((string) ($options['search_query'] ?? ''), ENT_QUOTES, 'UTF-8');
        $placeholder = htmlspecialchars(
            (string) ($options['placeholder'] ?? 'Search products, SKU, articles...'),
            ENT_QUOTES,
            'UTF-8'
        );
        $variant = (string) ($options['display_variant'] ?? $options['variant'] ?? 'inline_bar');

        $groupClass = match ($variant) {
            'hero_large' => 'input-group input-group-lg shop-search-group shadow-sm',
            'compact'    => 'input-group input-group-sm shop-search-group',
            default      => 'input-group input-group-sm shop-search-group',
        };

        return sprintf(
            '<form action="%s" method="GET" class="cms-plugin-search d-flex" role="search">'
            . '<div class="%s">'
            . '<span class="input-group-text shop-input-addon">'
            . '<i class="bi bi-search" aria-hidden="true"></i></span>'
            . '<input type="search" name="q" value="%s" '
            . 'class="form-control shop-input" '
            . 'placeholder="%s" aria-label="%s">'
            . '</div></form>',
            $actionUrl,
            $groupClass,
            $query,
            $placeholder,
            $placeholder
        );
    }
}
