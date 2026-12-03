<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\ViewTemplates\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Brand Identity & Logo UI Plugin Block (`ViewTemplates` Module `#1080`, `brand` position).
 *
 * Renders tier-aware brand emblem or custom template `logo_url` + application title + subtitle
 * through overrideable `blocks/brand_identity.twig` across all 4 tiers and imported shell templates.
 */
final readonly class BrandIdentityPluginBlock extends AbstractConfigurablePluginBlock
{
    private const string VARIANT_DEFAULT = 'default';
    private const string VARIANT_COMPACT = 'compact_icon';
    private const string VARIANT_LOGO_ONLY = 'logo_only';
    private const string VARIANT_HORIZONTAL = 'horizontal_bar';
    private const string DEFAULT_SETTINGS_LABEL = 'Open profile settings';

    /** {@inheritdoc} */
    public function getLayoutVariants(): array
    {
        return [self::VARIANT_DEFAULT, self::VARIANT_COMPACT, self::VARIANT_LOGO_ONLY, self::VARIANT_HORIZONTAL];
    }

    /**
     * @param array<string, mixed> $options
     */
    public function render(array $options = []): string
    {
        $tier = strtolower(trim((string) ($options['active_tier'] ?? $options['app_profile'] ?? 'panel')));
        $variant = $this->resolveVariant($options, self::VARIANT_DEFAULT);
        $basePath = rtrim((string) ($options['base_path'] ?? ''), '/');
        $shopHref = $basePath !== '' ? $basePath : '/shop';
        $targetHref = $tier === 'shop' ? $shopHref : ($basePath . '/dashboard');

        $appName = trim((string) ($options['app_name'] ?? '')) ?: $this->resolveDefaultAppName($tier);
        $logoUrl = $this->resolveLogoUrl($options);
        [$badgeCls, $iconCls, $subLabel] = $this->resolveTierIdentity($tier);
        $homeTitle = $this->translate('ui_home_page', 'Home Page');
        $defaultRole = $tier === 'panel'
            ? $this->translate('Administrator', 'Administrator')
            : $this->translate('User', 'User');
        $settingsLabel = $this->translate(self::DEFAULT_SETTINGS_LABEL, self::DEFAULT_SETTINGS_LABEL);
        if ($tier !== 'shop') {
            $this->registerWorkspaceProfileCompanions($options);
        }

        $viewData = [
            'variant'           => $variant,
            'tier'              => $tier,
            'target_href'       => $targetHref,
            'app_name'          => $appName,
            'home_title'        => $homeTitle,
            'logo_url'          => $logoUrl,
            'badge_cls'         => $badgeCls,
            'icon_cls'          => $iconCls,
            'sub_label'         => $subLabel,
            'default_user_name' => $defaultRole,
            'default_role_name' => $defaultRole,
            'settings_label'    => $settingsLabel,
            'user_name'         => trim((string) ($options['user_name'] ?? '')),
            'user_role'         => trim((string) ($options['user_role'] ?? '')),
            'user_avatar'       => $this->sanitizeAssetUrl($options['user_avatar'] ?? null),
        ];
        $rendered = $this->renderBlockTemplate('blocks/brand_identity.twig', $viewData);
        if ($rendered !== null) {
            return $rendered;
        }

        return $this->renderFallbackHtml($viewData, $this->isWcag($options));
    }

    /** @param array<string, mixed> $options */
    private function registerWorkspaceProfileCompanions(array $options): void
    {
        $this->registerCompanionTemplate(
            $options,
            'user_profile_offcanvas',
            'layouts/_user_profile_offcanvas.twig',
            $options
        );
        $this->registerCompanionTemplate(
            $options,
            'change_password_modal',
            'layouts/_change_password_modal.twig',
            $options
        );
        $this->registerCompanionTemplate(
            $options,
            'mfa_management_modal',
            'layouts/_mfa_management_modal.twig',
            $options
        );
    }

    private function resolveDefaultAppName(string $tier): string
    {
        return match ($tier) {
            'crm'      => 'Ammonly User',
            'helpdesk' => 'Ammonly Helpdesk',
            'shop'     => 'Ammonly Store',
            default    => 'Ammonly Admin',
        };
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function resolveTierIdentity(string $tier): array
    {
        return match ($tier) {
            'crm' => [
                'bg-azure-lt text-azure',
                'bi-building',
                $this->translate('ui_crm_workspace', 'CRM Workspace'),
            ],
            'helpdesk' => [
                'bg-teal-lt text-teal',
                'bi-headset',
                $this->translate('ui_helpdesk_console', 'Helpdesk Portal'),
            ],
            'shop' => [
                'bg-primary-lt text-primary',
                'bi-bag-check',
                $this->translate('ui_shop_storefront', 'Online Storefront'),
            ],
            default => [
                'bg-indigo-lt text-indigo',
                'bi-shield-lock',
                $this->translate('ui_panel_console', 'Management Console'),
            ],
        };
    }

    /** @param array<string, mixed> $options */
    private function resolveLogoUrl(array $options): ?string
    {
        $shell = is_array($options['active_shell_template'] ?? null) ? $options['active_shell_template'] : [];
        $style = is_array($shell['style_config'] ?? null) ? $shell['style_config'] : [];
        $isDark = strtolower(trim((string) ($options['active_theme_mode'] ?? 'light'))) === 'dark';
        $preferred = $isDark ? ($options['app_logo_dark'] ?? null) : null;

        return $this->sanitizeAssetUrl($style['logo_url'] ?? $preferred ?? ($options['app_logo'] ?? null));
    }

    /** @param array<string, mixed> $d */
    private function renderFallbackHtml(array $d, bool $isWcag): string
    {
        $hrefEsc = $this->esc((string) $d['target_href']);
        $nameEsc = $this->esc((string) $d['app_name']);
        $logoUrl = is_string($d['logo_url'] ?? null) ? $d['logo_url'] : null;
        $badgeCls = (string) $d['badge_cls'];
        $iconCls = (string) $d['icon_cls'];
        $subLabel = (string) $d['sub_label'];
        $variant = (string) $d['variant'];
        if ($isWcag) {
            return sprintf(
                '<a href="%s" class="d-flex align-items-center gap-2 text-decoration-none ammonly-brand-link" '
                . 'id="sidebar-brand-link" title="%s" aria-label="%s">'
                . '<span class="p-1 fw-bold"><i class="bi bi-shield-check fs-4" aria-hidden="true"></i></span>'
                . '<span class="fw-bold fs-5">%s</span></a>',
                $hrefEsc,
                $nameEsc,
                $nameEsc,
                $nameEsc
            );
        }

        $visual = $logoUrl !== null
            ? sprintf(
                '<span class="ammonly-brand-logo-wrap is-custom-logo">'
                . '<img src="%s" alt="%s" height="28" class="ammonly-brand-logo-img sidebar-brand-logo"></span>',
                $this->esc($logoUrl),
                $nameEsc
            )
            : sprintf(
                '<span class="ammonly-brand-logo-wrap sidebar-brand-icon %s">'
                . '<i class="bi %s fs-4" aria-hidden="true"></i></span>',
                $this->esc($badgeCls),
                $this->esc($iconCls)
            );

        $userName = trim((string) ($d['user_name'] ?? ''));
        $userRole = trim((string) ($d['user_role'] ?? ''));
        $resolvedRole = $userRole !== '' ? $userRole : (string) $d['default_role_name'];
        $titleText = $userName !== '' ? $userName : (string) $d['app_name'];
        $subText = $userName !== '' ? $resolvedRole : $subLabel;
        $showText = !in_array($variant, [self::VARIANT_COMPACT, self::VARIANT_LOGO_ONLY], true);
        $subHtml = ($showText && $variant !== self::VARIANT_HORIZONTAL)
            ? sprintf('<span class="ammonly-brand-subtitle">%s</span>', $this->esc($subText))
            : '';
        $textHtml = $showText
            ? sprintf(
                '<span class="ammonly-brand-text sidebar-brand-text">'
                . '<span class="ammonly-brand-title">%s</span>%s</span>',
                $this->esc($titleText),
                $subHtml
            )
            : '';
        $linkHtml = sprintf(
            '<a href="%s" class="ammonly-brand-link" id="sidebar-brand-link" title="%s" aria-label="%s">%s%s</a>',
            $hrefEsc,
            $nameEsc,
            $nameEsc,
            $visual,
            $textHtml
        );
        if ((string) $d['tier'] === 'shop' || !$showText) {
            return $linkHtml;
        }
        $settingsEsc = $this->esc((string) ($d['settings_label'] ?? self::DEFAULT_SETTINGS_LABEL));

        return sprintf(
            '<div class="ammonly-sidebar-user-card d-flex align-items-center justify-content-between gap-2 w-100">'
            . '%s<button type="button" class="btn btn-icon btn-sm btn-ghost-secondary rounded-circle '
            . 'sidebar-user-settings-btn" id="btn-topbar-user-profiles" data-bs-toggle="modal" '
            . 'data-bs-target="#modal-user-profiles" title="%s" aria-label="%s">'
            . '<i class="bi bi-gear fs-4" aria-hidden="true"></i></button></div>',
            $linkHtml,
            $settingsEsc,
            $settingsEsc
        );
    }

    private function sanitizeAssetUrl(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if (
            $trimmed === ''
            || !str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '//')
            || str_starts_with($trimmed, '/\\')
            || str_contains($trimmed, '\\')
        ) {
            return null;
        }

        return str_contains($trimmed, '..') ? null : $trimmed;
    }
}
