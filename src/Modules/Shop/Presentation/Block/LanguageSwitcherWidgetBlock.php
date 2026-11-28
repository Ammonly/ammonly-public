<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Domain\Contract\BlockInterface;

/**
 * Storefront Language Switcher Widget Block inspired by Joomla 6 mod_languages.
 *
 * Renders links to associated translations of the current page/article/category/menu item
 * when available, or falls back to the language storefront home URL.
 *
 * @package App\Modules\Shop\Presentation\Block
 */
final readonly class LanguageSwitcherWidgetBlock implements BlockInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $activeLang = (string) ($options['active_language'] ?? 'pl-PL');
        /** @var array<string, string> $languageLinks */
        $languageLinks = is_array($options['language_links'] ?? null)
            ? $options['language_links']
            : [
                'pl-PL' => '/shop?lang=pl',
                'en-GB' => '/shop?lang=en',
            ];

        if ($languageLinks === []) {
            return '';
        }

        $itemsHtml = '';
        foreach ($languageLinks as $langCode => $targetUrl) {
            $safeCode = htmlspecialchars((string) $langCode, ENT_QUOTES, 'UTF-8');
            $cleanUrl = SafeStorefrontUrlFilter::sanitize((string) $targetUrl, '/shop');
            $safeUrl = htmlspecialchars($cleanUrl, ENT_QUOTES, 'UTF-8');
            $shortLabel = strtoupper(substr($safeCode, 0, 2));
            $isActive = $langCode === $activeLang
                || strtolower(substr((string) $langCode, 0, 2)) === strtolower(substr($activeLang, 0, 2));
            $activeClass = $isActive ? ' active fw-bold text-primary' : ' text-secondary';

            $itemsHtml .= sprintf(
                '<a href="%s" class="btn btn-sm btn-link text-decoration-none px-2%s" '
                . 'hreflang="%s" aria-label="Switch language to %s" title="Switch language to %s">%s</a>',
                $safeUrl,
                $activeClass,
                strtolower($safeCode),
                $safeCode,
                $safeCode,
                $shortLabel
            );
        }

        return '<nav class="shop-lang-switcher d-inline-flex align-items-center gap-1" '
            . 'aria-label="Language switcher">' . $itemsHtml . '</nav>';
    }
}
