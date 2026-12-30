<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\GuestTemplateSwitcher\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;
use App\Core\Security\Csrf\TwigCsrfExtension;

/**
 * Atomic Shell Template Switcher Page Plugin (`topbar` / `status` / `header-prefs` position).
 */
final readonly class GuestTemplateSwitcherPluginBlock extends AbstractConfigurablePluginBlock
{
    private const array FALLBACK_TEMPLATES = [
        ['code' => 'tabler', 'theme_slug' => 'tabler', 'label' => 'Ammonly Modern UI'],
        ['code' => 'wcag', 'theme_slug' => 'wcag', 'label' => 'WCAG 2.2 AAA'],
    ];

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return ['auto', 'pill', 'form'];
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
        $globals = $this->twig !== null ? $this->twig->getGlobals() : [];
        $rawTemplates = $this->normalizeTemplates(
            $options['available_shell_templates']
                ?? ($options['available_storefront_themes']
                ?? ($globals['available_shell_templates']
                ?? ($globals['available_storefront_themes'] ?? null)))
        );
        if (count($rawTemplates) < 2) {
            return '';
        }

        $activeTheme = strtolower(trim((string) ($options['active_theme'] ?? ($globals['active_theme'] ?? 'tabler'))));
        $activeShell = $this->extractActiveShell($options, $globals);
        $variant = $this->resolveVariant($options, 'auto');
        $pos = strtolower(trim((string) ($options['position_code'] ?? ($options['position_name'] ?? ''))));
        $isCompactPill = $variant === 'pill'
            || ($variant === 'auto' && in_array($pos, ['topbar', 'status', 'header-prefs'], true));
        $isAuthenticated = ($options['is_authenticated'] ?? false) === true;
        $activeTier = strtolower(trim((string) ($options['active_tier'] ?? ($globals['active_tier'] ?? ''))));
        $usePostForm = $isAuthenticated
            || in_array($activeTier, ['cms', 'shop'], true)
            || ($options['theme_name'] ?? '') === 'shop';
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('ui_interface_template', 'Interface template');

        $basePath = rtrim((string) ($options['base_path'] ?? ($globals['base_path'] ?? '')), '/');
        $viewData = [
            'variant'          => $variant,
            'is_authenticated' => $isAuthenticated,
            'use_post_form'    => $usePostForm,
            'is_compact_pill'  => $isCompactPill,
            'is_shop_pill'     => $pos === 'header-prefs',
            'is_wcag'          => $activeTheme === 'wcag',
            'label'            => $label,
            'templates'        => $this->buildTemplateItems($rawTemplates, $activeTheme, $activeShell),
            'action_url'       => $basePath . '/switch-theme',
            'csrf_token'       => $this->resolveCsrfToken($options),
            'return_url'       => $this->resolveReturnUrl($options, $globals, $basePath),
        ];

        return $this->renderPluginTemplate(
            'template_switcher',
            $viewData,
            'blocks/guest_template_switcher.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $globals
     * @return array<string, mixed>
     */
    private function extractActiveShell(array $options, array $globals): array
    {
        $raw = $options['active_storefront_theme']
            ?? ($options['active_shell_template']
            ?? ($globals['active_storefront_theme']
            ?? ($globals['active_shell_template'] ?? [])));

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param list<array{code: string, theme_slug: string, label: string}> $rawTemplates
     * @param array<string, mixed> $activeShell
     * @return list<array{value: string, label: string, selected: bool}>
     */
    private function buildTemplateItems(array $rawTemplates, string $activeTheme, array $activeShell): array
    {
        $activeCode = strtolower(trim((string) ($activeShell['code'] ?? $activeTheme)));
        $activeSlug = strtolower(trim((string) ($activeShell['theme_slug'] ?? '')));
        $templates = [];
        foreach ($rawTemplates as $tpl) {
            $value = $tpl['theme_slug'] !== '' ? $tpl['theme_slug'] : $tpl['code'];
            $lowVal = strtolower($value);
            $selected = $activeCode === strtolower($tpl['code'])
                || ($activeSlug !== '' && $activeSlug === $lowVal)
                || $activeTheme === $lowVal
                || ($activeTheme === 'desktop' && $lowVal === 'tabler');
            $templates[] = ['value' => $value, 'label' => $tpl['label'], 'selected' => $selected];
        }

        return $templates;
    }

    /** @param array<string, mixed> $options */
    private function resolveCsrfToken(array $options): string
    {
        $csrfToken = trim((string) ($options['csrf_token'] ?? ''));
        if ($csrfToken === '' && $this->twig !== null && $this->twig->hasExtension(TwigCsrfExtension::class)) {
            return $this->twig->getExtension(TwigCsrfExtension::class)->getCsrfToken();
        }

        return $csrfToken;
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $globals
     */
    private function resolveReturnUrl(array $options, array $globals, string $basePath): string
    {
        $curPath = (string) ($options['current_path'] ?? ($globals['current_path'] ?? ''));
        if ($curPath !== '') {
            return $curPath;
        }

        return $basePath !== '' ? $basePath : '/';
    }

    /** @return list<array{code: string, theme_slug: string, label: string}> */
    private function normalizeTemplates(mixed $raw): array
    {
        $source = is_array($raw) && $raw !== [] ? $raw : self::FALLBACK_TEMPLATES;
        $list = [];
        foreach ($source as $item) {
            if (!is_array($item)) {
                continue;
            }
            $code = trim((string) ($item['code'] ?? ''));
            $slug = trim((string) ($item['theme_slug'] ?? $code));
            $label = trim((string) ($item['label'] ?? $item['name'] ?? $code));
            if ($code !== '' && preg_match('/^[a-z0-9_.-]{2,80}$/i', $code) === 1) {
                $list[] = ['code' => $code, 'theme_slug' => $slug, 'label' => $label !== '' ? $label : $code];
            }
        }

        return $list;
    }
}
