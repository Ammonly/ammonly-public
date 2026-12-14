<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Http\SafeRedirectPathNormalizer;

/**
 * Atomic Language Switcher UI Plugin Block (`Translations` Module `#17`).
 *
 * Renders overrideable `blocks/language_switcher.twig` (`?lang=<code>`) for guest (`guest_only`) and
 * authenticated (`public`) positions (`topbar` / `status`) across `tabler`, `wcag`, `shop`, and imported shells.
 */
final readonly class LanguageSwitcherPluginBlock extends AbstractConfigurablePluginBlock
{
    private const array DEFAULT_LANGUAGES = [
        ['code' => 'pl', 'name' => 'Polish', 'native_name' => 'Polski'],
        ['code' => 'en', 'name' => 'English', 'native_name' => 'English'],
    ];

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['auto', 'pill', 'dropdown', 'wcag'];
    }

    /** {@inheritdoc} */
    public function getDefaultOptions(): array
    {
        return ['display_variant' => 'auto'];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        if (($options['show_lang'] ?? true) === false) {
            return '';
        }

        $currentLocale = strtolower(trim((string) ($options['current_locale'] ?? $options['language_code'] ?? 'pl')));
        if ($currentLocale === '' || $currentLocale === '*') {
            $currentLocale = 'pl';
        }
        $variant = $this->resolveVariant($options, 'auto');
        $isWcag = $this->isWcag($options) || $variant === 'wcag';
        $isShop = $this->isStorefrontSurface($options);
        $ariaLabel = trim((string) ($options['aria_label'] ?? ''))
            ?: $this->translate('ui_language_switcher', 'Select interface language');
        $urlOverrides = $this->extractSafeUrlMap(
            $options['language_switcher_urls'] ?? ($this->twig?->getGlobals()['language_switcher_urls'] ?? null)
        );
        $languages = $this->normalizeLanguages($options['available_languages'] ?? null, $currentLocale, $urlOverrides);

        $rendered = $this->renderBlockTemplate('blocks/language_switcher.twig', [
            'variant'                => $variant,
            'is_shop'                => $isShop,
            'is_wcag'                => $isWcag,
            'current_locale'         => $currentLocale,
            'aria_label'             => $ariaLabel,
            'languages'              => $languages,
            'language_switcher_urls' => $urlOverrides,
        ]);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($languages, $currentLocale, $ariaLabel, $isWcag, $isShop);
    }

    /**
     * @param list<array{code: string, label: string, active: bool, href: string}> $languages
     */
    private function renderFallbackHtml(
        array $languages,
        string $currentLocale,
        string $ariaLabel,
        bool $isWcag,
        bool $isShop,
    ): string {
        $btnClass = match (true) {
            $isWcag => 'btn wcag-a11y-btn dropdown-toggle d-inline-flex align-items-center gap-1',
            $isShop => 'shop-action-pill dropdown-toggle',
            default => 'auth-dock-btn dropdown-toggle',
        };
        $menuClass = $isWcag
            ? 'dropdown-menu shadow-none border border-2 rounded-1 p-1 auth-lang-menu'
            : 'dropdown-menu shadow-sm p-1 auth-lang-menu';

        $itemsHtml = '';
        foreach ($languages as $lang) {
            $codeEsc = $this->esc($lang['code']);
            $hrefEsc = $this->esc($lang['href']);
            $relAttr = str_contains($lang['href'], 'lang=') ? ' rel="nofollow"' : '';
            $itemCls = 'dropdown-item d-flex align-items-center justify-content-between gap-2 p-2'
                . ($isWcag ? ' fw-bold' : '')
                . ($lang['active'] ? ' active fw-bold' : '');
            $itemsHtml .= sprintf(
                '<li><a class="%s" href="%s"%s><span>%s</span>'
                . '<span class="badge text-uppercase text-secondary">%s</span></a></li>',
                $itemCls,
                $hrefEsc,
                $relAttr,
                $this->esc($lang['label']),
                strtoupper($codeEsc)
            );
        }

        $ariaEsc = $this->esc($ariaLabel);

        return sprintf(
            '<div class="dropdown ammonly-plugin-lang-switcher ammonly-plugin-lang">'
            . '<button class="%s" type="button" id="auth-lang-dropdown" data-bs-toggle="dropdown" '
            . 'aria-expanded="false" title="%s" aria-label="%s">'
            . '<i class="bi bi-translate" aria-hidden="true"></i>'
            . '<span class="text-uppercase">%s</span></button>'
            . '<ul class="%s" aria-labelledby="auth-lang-dropdown">%s</ul></div>',
            $btnClass,
            $ariaEsc,
            $ariaEsc,
            $this->esc($currentLocale),
            $menuClass,
            $itemsHtml
        );
    }

    /**
     * @param array<string, string> $urlOverrides
     * @return list<array{code: string, label: string, active: bool, href: string}>
     */
    private function normalizeLanguages(mixed $raw, string $currentLocale, array $urlOverrides = []): array
    {
        $source = is_array($raw) && $raw !== [] ? $raw : self::DEFAULT_LANGUAGES;
        $normalized = [];
        foreach ($source as $key => $entry) {
            if (is_array($entry)) {
                $code = strtolower(trim((string) ($entry['code'] ?? $key)));
                $label = trim((string) ($entry['native_name'] ?? $entry['name'] ?? strtoupper($code)));
            } else {
                $code = strtolower(trim((string) $key));
                $label = trim((string) $entry);
            }
            if ($code !== '' && preg_match('/^[a-z]{2,5}(-[a-z]{2,4})?$/', $code) === 1) {
                $normalized[] = [
                    'code'   => $code,
                    'label'  => $label !== '' ? $label : strtoupper($code),
                    'active' => $currentLocale === $code,
                    'href'   => $urlOverrides[$code] ?? ('?lang=' . rawurlencode($code)),
                ];
            }
        }

        return $normalized !== []
            ? $normalized
            : [
                [
                    'code'   => 'pl',
                    'label'  => 'Polski',
                    'active' => $currentLocale === 'pl',
                    'href'   => $urlOverrides['pl'] ?? '?lang=pl',
                ],
                [
                    'code'   => 'en',
                    'label'  => 'English',
                    'active' => $currentLocale === 'en',
                    'href'   => $urlOverrides['en'] ?? '?lang=en',
                ],
            ];
    }

    /**
     * @return array<string, string>
     */
    private function extractSafeUrlMap(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $safe = [];
        foreach ($raw as $code => $entry) {
            $normCode = strtolower(trim((string) $code));
            $candidate = '';
            if (is_array($entry)) {
                $candidate = trim((string) ($entry['url'] ?? ''));
            } elseif (is_string($entry)) {
                $candidate = trim($entry);
            }
            if ($normCode === '' || $candidate === '') {
                continue;
            }
            $probe = str_starts_with($candidate, '?') ? ('/' . $candidate) : $candidate;
            if (SafeRedirectPathNormalizer::isSafe($probe)) {
                $safe[$normCode] = $candidate;
            }
        }

        return $safe;
    }
}
