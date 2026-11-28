<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\ViewTemplates\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Shell Template Switcher UI Plugin Block (`ViewTemplates` Module `#1080`).
 *
 * Renders an inline 38px pill in `topbar`/`status` positions (auto/pill) or a full labeled form
 * control in `login`/`sidebar-*` positions via overrideable `blocks/guest_template_switcher.twig`.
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
        $rawTemplates = $this->normalizeTemplates($options['available_shell_templates'] ?? null);
        if (count($rawTemplates) < 2) {
            return '';
        }

        $activeTheme = strtolower(trim((string) ($options['active_theme'] ?? 'tabler')));
        $activeShell = is_array($options['active_shell_template'] ?? null) ? $options['active_shell_template'] : [];
        $activeCode = strtolower(trim((string) ($activeShell['code'] ?? $activeTheme)));
        $variant = $this->resolveVariant($options, 'auto');
        $pos = strtolower(trim((string) ($options['position_code'] ?? '')));
        $isCompactPill = $variant === 'pill' || ($variant === 'auto' && in_array($pos, ['topbar', 'status'], true));
        $isAuthenticated = ($options['is_authenticated'] ?? false) === true;
        $label = trim((string) ($options['label'] ?? ''))
            ?: $this->translate('ui_interface_template', 'Interface template');

        $templates = [];
        foreach ($rawTemplates as $tpl) {
            $value = $tpl['theme_slug'] !== '' ? $tpl['theme_slug'] : $tpl['code'];
            $selected = $activeCode === strtolower($tpl['code'])
                || $activeTheme === strtolower($value)
                || ($activeTheme === 'desktop' && strtolower($value) === 'tabler');
            $templates[] = ['value' => $value, 'label' => $tpl['label'], 'selected' => $selected];
        }

        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $viewData = [
            'variant'          => $variant,
            'is_authenticated' => $isAuthenticated,
            'is_compact_pill'  => $isCompactPill,
            'label'            => $label,
            'templates'        => $templates,
            'action_url'       => $basePath . '/ui/theme',
            'csrf_token'       => (string) ($options['csrf_token'] ?? ''),
            'return_url'       => (string) ($options['current_path'] ?? ($basePath ?: '/')),
        ];

        $rendered = $this->renderBlockTemplate('blocks/guest_template_switcher.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($viewData, $activeTheme === 'wcag');
    }

    /** @param array<string, mixed> $d */
    private function renderFallbackHtml(array $d, bool $isWcag): string
    {
        $optionsHtml = '';
        /** @var list<array{value: string, label: string, selected: bool}> $templates */
        $templates = $d['templates'];
        foreach ($templates as $tpl) {
            $optionsHtml .= sprintf(
                '<option value="%s"%s>%s</option>',
                $this->esc($tpl['value']),
                $tpl['selected'] ? ' selected' : '',
                $this->esc($tpl['label'])
            );
        }

        $labelEsc = $this->esc((string) $d['label']);
        if (!empty($d['is_authenticated'])) {
            return sprintf(
                '<form action="%s" method="POST" class="d-inline-flex align-items-center gap-1 m-0 '
                . 'ammonly-plugin-template-switcher"><input type="hidden" name="_csrf" value="%s">'
                . '<input type="hidden" name="return_url" value="%s">'
                . '<select name="theme" class="form-select form-select-sm" aria-label="%s" data-auto-submit="change">'
                . '%s</select><button type="submit" class="btn btn-sm btn-ghost-secondary" aria-label="%s">'
                . '<i class="bi bi-check2" aria-hidden="true"></i></button></form>',
                $this->esc((string) $d['action_url']),
                $this->esc((string) $d['csrf_token']),
                $this->esc((string) $d['return_url']),
                $labelEsc,
                $optionsHtml,
                $labelEsc
            );
        }

        if (!empty($d['is_compact_pill']) && !$isWcag) {
            return sprintf(
                '<div class="ammonly-plugin-template-switcher ammonly-dock-select-pill" title="%s">'
                . '<i class="bi bi-palette2 text-secondary" aria-hidden="true"></i>'
                . '<select id="select-ui-theme" name="ui_theme" form="login-form" '
                . 'class="form-select form-select-sm" aria-label="%s">%s</select></div>',
                $labelEsc,
                $labelEsc,
                $optionsHtml
            );
        }

        $selectClass = $isWcag
            ? 'form-select rounded-2 py-2 ps-3 pe-4 fs-6 fw-bold'
            : 'form-select form-select-sm';

        return sprintf(
            '<div class="ammonly-plugin-template-switcher">'
            . '<label for="select-ui-theme" class="form-label small fw-semibold mb-1">%s</label>'
            . '<select id="select-ui-theme" name="ui_theme" form="login-form" class="%s" aria-label="%s">'
            . '%s</select></div>',
            $labelEsc,
            $selectClass,
            $labelEsc,
            $optionsHtml
        );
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
