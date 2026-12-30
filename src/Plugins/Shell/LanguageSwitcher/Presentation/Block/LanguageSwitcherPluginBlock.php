<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\LanguageSwitcher\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Content\Settings\Presentation\Block\SafeCmsUrlFilter;

/**
 * Unified Multi-Tier & Storefront Language Switcher Page Plugin (`topbar` / `status` / `header-prefs` position).
 *
 * Consolidates workspace/shell dropdown switcher (`?lang=<code>`) and storefront hreflang association links
 * (`inline_links`) into a single independent plugin package.
 */
final readonly class LanguageSwitcherPluginBlock extends AbstractConfigurablePluginBlock
{
    private const string QUERY_LANG_PREFIX = 'lang=';
    private const array DEFAULT_LANGUAGES = [
        ['code' => 'en', 'name' => 'English', 'native_name' => 'English'],
        ['code' => 'pl', 'name' => 'Polish', 'native_name' => 'Polski'],
    ];

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['auto', 'pill', 'dropdown', 'wcag', 'inline_links'];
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

        $variant = $this->resolveVariant($options, 'auto');
        if ($variant === 'inline_links' || array_key_exists('language_links', $options)) {
            return $this->renderInlineLinks($options);
        }

        $currentLocale = strtolower(trim((string) ($options['current_locale'] ?? $options['language_code'] ?? 'en')));
        if ($currentLocale === '' || $currentLocale === '*') {
            $currentLocale = 'en';
        }
        $isWcag = $this->isWcag($options) || $variant === 'wcag';
        $isShop = $this->isStorefrontSurface($options);
        $ariaLabel = trim((string) ($options['aria_label'] ?? ''))
            ?: $this->translate('ui_language_switcher', 'Select interface language');
        $urlOverrides = $this->extractSafeUrlMap(
            $options['language_switcher_urls'] ?? ($this->twig?->getGlobals()['language_switcher_urls'] ?? null)
        );
        $languages = $this->normalizeLanguages($options['available_languages'] ?? null, $currentLocale, $urlOverrides);

        return $this->renderPluginTemplate(
            'language_switcher',
            [
                'variant'                => $variant,
                'is_shop'                => $isShop,
                'is_wcag'                => $isWcag,
                'current_locale'         => $currentLocale,
                'aria_label'             => $ariaLabel,
                'languages'              => $languages,
                'language_switcher_urls' => $urlOverrides,
            ],
            'blocks/language_switcher.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function renderInlineLinks(array $options): string
    {
        $activeLang = (string) ($options['active_language'] ?? $options['current_locale'] ?? 'en-GB');
        $rawLinks = array_key_exists('language_links', $options) && is_array($options['language_links'])
            ? $options['language_links']
            : ['en-GB' => '/cms?lang=en', 'pl-PL' => '/cms?lang=pl'];
        if ($rawLinks === []) {
            return '';
        }

        $links = [];
        foreach ($rawLinks as $langCode => $targetUrl) {
            $code = (string) $langCode;
            $short = strtoupper(substr($code, 0, 2));
            $isActive = $code === $activeLang
                || strtolower(substr($code, 0, 2)) === strtolower(substr($activeLang, 0, 2));
            $links[] = [
                'code'     => $code,
                'hreflang' => strtolower($code),
                'short'    => $short,
                'href'     => SafeCmsUrlFilter::sanitize((string) $targetUrl, '/cms'),
                'active'   => $isActive,
            ];
        }

        return $this->renderPluginTemplate(
            'language_switcher',
            ['variant' => 'inline_links', 'links' => $links],
            null,
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, string> $urlOverrides
     * @return list<array{code: string, label: string, active: bool, href: string, nofollow: bool}>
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
                $href = $urlOverrides[$code] ?? ('?' . self::QUERY_LANG_PREFIX . rawurlencode($code));
                $normalized[] = [
                    'code'     => $code,
                    'label'    => $label !== '' ? $label : strtoupper($code),
                    'active'   => $currentLocale === $code,
                    'href'     => $href,
                    'nofollow' => str_contains($href, self::QUERY_LANG_PREFIX),
                ];
            }
        }

        if ($normalized !== []) {
            return $normalized;
        }
        $enHref = $urlOverrides['en'] ?? ('?' . self::QUERY_LANG_PREFIX . 'en');
        $plHref = $urlOverrides['pl'] ?? ('?' . self::QUERY_LANG_PREFIX . 'pl');

        return [
            [
                'code' => 'en', 'label' => 'English', 'active' => $currentLocale === 'en',
                'href' => $enHref, 'nofollow' => str_contains($enHref, self::QUERY_LANG_PREFIX),
            ],
            [
                'code' => 'pl', 'label' => 'Polski', 'active' => $currentLocale === 'pl',
                'href' => $plHref, 'nofollow' => str_contains($plHref, self::QUERY_LANG_PREFIX),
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
