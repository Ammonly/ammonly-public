<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Plugins\Shell\BrandIdentity\Presentation\Block;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Layout\Presentation\Block\AbstractConfigurablePluginBlock;

/**
 * Atomic Brand Identity & Logo Page Plugin (`brand` position).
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
        $isCms = in_array($tier, ['cms', 'shop'], true);
        $shopHref = $basePath !== '' ? $basePath : '/cms';
        $targetHref = $isCms ? $shopHref : ($basePath . '/dashboard');

        $appName = trim((string) ($options['app_name'] ?? '')) ?: $this->resolveDefaultAppName($tier);
        $logoUrl = $this->resolveLogoUrl($options);
        [$badgeCls, $iconCls, $subLabel] = $this->resolveTierIdentity($tier);
        $defaultRole = $tier === 'panel'
            ? $this->translate('Administrator', 'Administrator')
            : $this->translate('User', 'User');
        if (!$isCms) {
            $this->registerWorkspaceProfileCompanions($options);
        }

        $viewData = [
            'variant'           => $variant,
            'tier'              => $tier,
            'is_cms'            => $isCms,
            'is_wcag'           => $this->isWcag($options),
            'target_href'       => $targetHref,
            'app_name'          => $appName,
            'home_title'        => $this->translate('ui_home_page', 'Home Page'),
            'logo_url'          => $logoUrl,
            'badge_cls'         => $badgeCls,
            'icon_cls'          => $iconCls,
            'sub_label'         => $subLabel,
            'default_user_name' => $defaultRole,
            'default_role_name' => $defaultRole,
            'settings_label'    => $this->translate(self::DEFAULT_SETTINGS_LABEL, self::DEFAULT_SETTINGS_LABEL),
            'user_name'         => trim((string) ($options['user_name'] ?? '')),
            'user_role'         => trim((string) ($options['user_role'] ?? '')),
            'user_avatar'       => $this->sanitizeAssetUrl($options['user_avatar'] ?? null),
        ];

        return $this->renderPluginTemplate(
            'brand_identity',
            $viewData,
            'blocks/brand_identity.twig',
            dirname(__DIR__, 2) . '/Resources/views',
        );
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
            'workspace'   => 'Ammonly Workspace',
            'cms', 'shop' => 'Ammonly CMS',
            default       => 'Ammonly Admin',
        };
    }

    /** @return array{0: string, 1: string, 2: string} */
    private function resolveTierIdentity(string $tier): array
    {
        return match ($tier) {
            'workspace' => [
                'bg-azure-lt text-azure',
                'bi-building',
                $this->translate('ui_crm_workspace', 'CRM Workspace'),
            ],
            'cms', 'shop' => [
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
