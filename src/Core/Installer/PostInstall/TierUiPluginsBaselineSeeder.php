<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Presentation\Block\AiCopilotLauncherPluginBlock;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Contract\PostInstallHookInterface;
use App\Core\Search\Presentation\Block\GlobalSearchPluginBlock;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Presentation\Block\TierSwitcherPluginBlock;
use App\Core\Translation\Presentation\Block\LanguageSwitcherPluginBlock;
use App\Modules\About\Presentation\Block\SystemFooterStatusPluginBlock;
use App\Modules\Admin\Notifications\Presentation\Block\NotificationBannerPluginBlock;
use App\Modules\Admin\Notifications\Presentation\Block\NotificationsBellPluginBlock;
use App\Modules\Admin\ViewTemplates\Presentation\Block\AccessibilityControlsPluginBlock;
use App\Modules\Admin\ViewTemplates\Presentation\Block\BrandIdentityPluginBlock;
use App\Modules\Admin\ViewTemplates\Presentation\Block\DeviceModeSwitcherPluginBlock;
use App\Modules\Admin\ViewTemplates\Presentation\Block\GuestTemplateSwitcherPluginBlock;
use App\Modules\Admin\ViewTemplates\Presentation\Block\SidebarCollapseTogglePluginBlock;
use App\Modules\Admin\ViewTemplates\Presentation\Block\WorkspaceBreadcrumbsPluginBlock;
use App\Modules\Calendar\Presentation\Block\CalendarFilterSidebarPluginBlock;
use App\Modules\Calendar\Presentation\Block\CalendarQuickActionPluginBlock;
use App\Modules\Comments\Presentation\Block\MentionsQuickActionPluginBlock;
use App\Modules\Documents\Presentation\Block\DocumentFoldersTreePluginBlock;
use App\Modules\Map\Presentation\Block\MapsQuickActionPluginBlock;
use App\Modules\Map\Presentation\Block\MapToolsSidebarPluginBlock;
use App\Modules\Menu\Presentation\Block\MobileBottomNavPluginBlock;
use App\Modules\Menu\Presentation\Block\NavigationMenuBlock;
use App\Modules\Shop\Presentation\Block\CartIndicatorPluginBlock;
use App\Modules\Shop\Presentation\Block\StorefrontAccountMenuPluginBlock;
use App\Modules\Shop\Presentation\Block\StorefrontB2bControlsPluginBlock;
use App\Modules\Shop\Presentation\Block\StorefrontBrandPluginBlock;
use App\Modules\Shop\Presentation\Block\StoreIdentityWidgetBlock;
use App\Modules\User\Presentation\Block\AuthLoginFormPluginBlock;
use App\Modules\User\Presentation\Block\ImpersonationSwitcherPluginBlock;
use App\Modules\User\Presentation\Block\LogoutActionPluginBlock;
use App\Modules\User\Presentation\Block\TierShowcasePluginBlock;
use App\Modules\User\Presentation\Block\UserProfileLauncherPluginBlock;
use App\Modules\User\Webmail\Presentation\Block\WebmailQuickActionPluginBlock;
use PDO;
use PDOException;

/**
 * Seeds baseline Joomla 6-aligned atomic UI shell plugins (`{prefix}core_layout_widgets`)
 * across all 4 tiers (`panel` `p_`, `helpdesk` `h_`, `crm` `c_`, `shop` `s_`).
 */
final readonly class TierUiPluginsBaselineSeeder implements PostInstallHookInterface
{
    /** {@inheritdoc} */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        unset($options);
        $rawPrefix = rtrim($prefix, '_');
        if (!SqlIdentifierValidator::isValid($rawPrefix)) {
            return;
        }
        $tierName = strtolower(trim((string) ($tierConfig['name'] ?? '')));
        if ($tierName === '') {
            $tierName = match ($prefix) {
                'h_'    => 'helpdesk',
                'c_'    => 'crm',
                's_'    => 'shop',
                default => 'panel',
            };
        }

        try {
            $moduleIds = $this->loadModuleIdMap($pdo, $prefix, $tierName);
            $definitions = $tierName === 'shop' ? $this->buildShopPlugins() : $this->buildWorkspacePlugins($tierName);
            $this->upsertMissingPlugins($pdo, $prefix, $definitions, $moduleIds);
            if ($tierName === 'shop') {
                $this->repairLegacyShopBrandPlugin($pdo, $prefix);
            }
        } catch (PDOException $e) {
            error_log('[TierUiPluginsBaselineSeeder] Skipped for ' . $prefix . ': ' . $e->getMessage());
        }
    }

    /** @return array<string, int> */
    private function loadModuleIdMap(PDO $pdo, string $prefix, string $tierName): array
    {
        $modulesTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $targetTierId = AppTier::tryFromProfile($tierName)?->tierId() ?? 1;
        $rows = $this->fetchModuleCatalogRows($pdo, $modulesTable);

        $map = [];
        $preferredTier = [];
        foreach ($rows as $row) {
            $this->registerCatalogRow($row, $targetTierId, $map, $preferredTier);
        }

        return $map;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, int>   $map
     * @param array<string, bool>  $preferredTier
     */
    private function registerCatalogRow(array $row, int $targetTierId, array &$map, array &$preferredTier): void
    {
        $name = is_string($row['name'] ?? null) ? $row['name'] : '';
        $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
        if ($name === '' || $id <= 0) {
            return;
        }
        $isTargetTier = is_numeric($row['tier_id'] ?? null) && (int) $row['tier_id'] === $targetTierId;
        if (!isset($map[$name]) || ($isTargetTier && !isset($preferredTier[$name]))) {
            $map[$name] = $id;
            if ($isTargetTier) {
                $preferredTier[$name] = true;
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchModuleCatalogRows(PDO $pdo, string $modulesTable): array
    {
        try {
            $stmt = $pdo->query("SELECT `name`, `id`, `tier_id` FROM {$modulesTable} ORDER BY `id` ASC");
            return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException) {
            try {
                $stmt = $pdo->query("SELECT `name`, `id` FROM {$modulesTable} ORDER BY `id` ASC");
                return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            } catch (PDOException $e) {
                error_log('[TierUiPluginsBaselineSeeder] Module catalog lookup skipped: ' . $e->getMessage());
                return [];
            }
        }
    }

    /**
     * Repairs legacy installations where `ui_shop_brand_identity` pointed to legal `StoreIdentityWidgetBlock`
     * and migrates regional/accessibility preferences into the dedicated `header-prefs` capsule.
     */
    private function repairLegacyShopBrandPlugin(PDO $pdo, string $prefix): void
    {
        $table = SqlIdentifierValidator::quote($prefix . 'core_layout_widgets');
        $stmt = $pdo->prepare(
            "UPDATE {$table} SET `block_class` = :newClass, `widget_type` = 'storefront_brand' "
            . "WHERE `widget_key` = 'ui_shop_brand_identity' AND `block_class` = :oldClass"
        );
        $stmt->execute([
            ':newClass' => StorefrontBrandPluginBlock::class,
            ':oldClass' => StoreIdentityWidgetBlock::class,
        ]);

        $pdo->exec(
            "UPDATE {$table} SET `position_code` = 'header-prefs' "
            . "WHERE `widget_key` IN ('ui_shop_language_switcher', 'ui_shop_accessibility_controls', "
            . "'ui_shop_b2b_controls') AND `position_code` = 'status'"
        );
    }

    /**
     * @param list<array<string, mixed>> $definitions
     * @param array<string, int>         $moduleIds
     */
    private function upsertMissingPlugins(PDO $pdo, string $prefix, array $definitions, array $moduleIds): void
    {
        $table = SqlIdentifierValidator::quote($prefix . 'core_layout_widgets');
        $existingStmt = $pdo->query("SELECT `widget_key` FROM {$table}");
        $rawKeys = $existingStmt !== false ? $existingStmt->fetchAll(PDO::FETCH_COLUMN) : [];
        $existingKeys = array_fill_keys(array_map('strval', $rawKeys), true);
        $missing = array_values(array_filter(
            $definitions,
            static fn(array $def): bool => !isset($existingKeys[(string) $def['wkey']])
        ));
        if ($missing === []) {
            return;
        }

        $insert = $pdo->prepare(
            "INSERT INTO {$table} ("
            . '`widget_key`, `owner_module_id`, `plugin_type`, `widget_type`, `title`, `show_title`, '
            . '`module_tag`, `heading_tag`, `position_code`, `theme_name`, `display_variant`, `chrome`, '
            . '`block_class`, `language_code`, `view_access`, `menu_assignment`, `sort_order`, '
            . '`is_active`, `special_access`, `owner`, `created_by`'
            . ') VALUES ('
            . ':wkey, :mod_id, \'ui_shell\', :wtype, :title, 0, '
            . "'div', 'h3', :pos, :theme, :variant, :chrome, "
            . ":bclass, '*', :access, 'all', :sort, "
            . '1, 1, 1, 1)'
        );

        $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            foreach ($missing as $def) {
                $modName = is_string($def['mod_name'] ?? null) ? $def['mod_name'] : '';
                $insert->execute([
                    ':wkey'    => $def['wkey'],
                    ':mod_id'  => $modName !== '' ? ($moduleIds[$modName] ?? null) : null,
                    ':wtype'   => $def['wtype'],
                    ':title'   => $def['title'],
                    ':pos'     => $def['pos'],
                    ':theme'   => $def['theme'] ?? '*',
                    ':variant' => $def['variant'] ?? 'default',
                    ':chrome'  => $def['chrome'] ?? 'inherited',
                    ':bclass'  => $def['bclass'],
                    ':access'  => $def['access'],
                    ':sort'    => $def['sort'],
                ]);
            }
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->commit();
            }
        } catch (PDOException $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildWorkspacePlugins(string $tierName): array
    {
        $plugins = [
            ['wkey' => 'ui_guest_language_switcher', 'mod_name' => 'system_languages',
                'wtype' => 'language_switcher', 'title' => 'Guest Language Switcher', 'pos' => 'topbar',
                'bclass' => LanguageSwitcherPluginBlock::class, 'access' => 'guest_only', 'sort' => 10],
            ['wkey' => 'ui_guest_accessibility_controls', 'mod_name' => 'view_templates',
                'wtype' => 'a11y_controls', 'title' => 'Guest Font & Contrast Controls', 'pos' => 'topbar',
                'bclass' => AccessibilityControlsPluginBlock::class, 'access' => 'guest_only', 'sort' => 20],
            ['wkey' => 'ui_guest_template_switcher', 'mod_name' => 'view_templates',
                'wtype' => 'template_switcher', 'title' => 'Guest Shell Template Switcher', 'pos' => 'topbar',
                'bclass' => GuestTemplateSwitcherPluginBlock::class, 'access' => 'guest_only', 'sort' => 30],
            ['wkey' => 'ui_guest_device_mode', 'mod_name' => 'view_templates',
                'wtype' => 'device_mode_switcher', 'title' => 'Guest Device Mode Selector', 'pos' => 'topbar',
                'bclass' => DeviceModeSwitcherPluginBlock::class, 'access' => 'guest_only', 'sort' => 40],
            ['wkey' => 'ui_guest_tier_showcase', 'mod_name' => 'users',
                'wtype' => 'tier_showcase', 'title' => 'Login Workspace Showcase', 'pos' => 'login-showcase',
                'theme' => 'tabler', 'bclass' => TierShowcasePluginBlock::class,
                'access' => 'guest_only', 'sort' => 10],
            ['wkey' => 'ui_guest_auth_login_form', 'mod_name' => 'users',
                'wtype' => 'auth_login_form', 'title' => 'Authentication Sign-In Form', 'pos' => 'login',
                'bclass' => AuthLoginFormPluginBlock::class, 'access' => 'guest_only', 'sort' => 10],
            ['wkey' => 'ui_shell_brand_identity', 'mod_name' => 'view_templates',
                'wtype' => 'brand_identity', 'title' => 'Application Brand Identity & Logo', 'pos' => 'brand',
                'bclass' => BrandIdentityPluginBlock::class, 'access' => 'authenticated', 'sort' => 10],
            ['wkey' => 'ui_shell_navigation_menu', 'mod_name' => 'system_menu',
                'wtype' => 'navigation_menu', 'title' => 'Primary Navigation Menu', 'pos' => 'sidebar-left',
                'variant' => 'default', 'bclass' => NavigationMenuBlock::class,
                'access' => 'authenticated', 'sort' => 10],
            ['wkey' => 'ui_shell_global_search', 'mod_name' => 'system_modules',
                'wtype' => 'global_search', 'title' => 'Global Search Bar', 'pos' => 'search',
                'bclass' => GlobalSearchPluginBlock::class, 'access' => 'authenticated', 'sort' => 10],
            ['wkey' => 'ui_shell_breadcrumbs', 'mod_name' => 'view_templates',
                'wtype' => 'breadcrumbs', 'title' => 'Workspace Breadcrumbs & View Switcher',
                'pos' => 'breadcrumbs', 'chrome' => 'raw',
                'bclass' => WorkspaceBreadcrumbsPluginBlock::class, 'access' => 'authenticated', 'sort' => 10],
            ['wkey' => 'ui_shell_impersonation_switcher', 'mod_name' => 'impersonation',
                'wtype' => 'impersonation_switcher', 'title' => 'User Impersonation Switcher',
                'pos' => 'status', 'bclass' => ImpersonationSwitcherPluginBlock::class,
                'access' => 'authenticated', 'sort' => 10],
        ];

        if ($tierName === 'panel') {
            $plugins[] = ['wkey' => 'ui_shell_tier_switcher', 'mod_name' => 'server_instances',
                'wtype' => 'tier_switcher', 'title' => 'Global Tier Context Switcher', 'pos' => 'sidebar-bottom',
                'bclass' => TierSwitcherPluginBlock::class, 'access' => 'authenticated', 'sort' => 10];
        }
        if ($tierName === 'helpdesk') {
            $plugins[] = ['wkey' => 'ui_documents_folder_tree', 'mod_name' => 'documents',
                'wtype' => 'document_folders_tree', 'title' => 'Document Folders', 'pos' => 'sidebar-right',
                'chrome' => 'raw', 'bclass' => DocumentFoldersTreePluginBlock::class,
                'access' => 'authenticated', 'sort' => 10];
        }
        if ($tierName === 'crm') {
            array_push(
                $plugins,
                ['wkey' => 'ui_shell_quick_webmail', 'mod_name' => 'webmail', 'wtype' => 'quick_webmail',
                    'title' => 'Webmail Quick Action', 'pos' => 'status',
                    'bclass' => WebmailQuickActionPluginBlock::class, 'access' => 'authenticated', 'sort' => 20],
                ['wkey' => 'ui_shell_quick_mentions', 'mod_name' => 'comments', 'wtype' => 'quick_mentions',
                    'title' => 'Mentions (@) Quick Action', 'pos' => 'status',
                    'bclass' => MentionsQuickActionPluginBlock::class, 'access' => 'authenticated', 'sort' => 30],
                ['wkey' => 'ui_shell_quick_maps', 'mod_name' => 'maps', 'wtype' => 'quick_maps',
                    'title' => 'Maps Quick Action', 'pos' => 'status',
                    'bclass' => MapsQuickActionPluginBlock::class, 'access' => 'authenticated', 'sort' => 40],
                ['wkey' => 'ui_shell_quick_calendar', 'mod_name' => 'calendar', 'wtype' => 'quick_calendar',
                    'title' => 'Calendar Quick Action', 'pos' => 'status',
                    'bclass' => CalendarQuickActionPluginBlock::class, 'access' => 'authenticated', 'sort' => 50],
                ['wkey' => 'ui_calendar_filter_sidebar', 'mod_name' => 'calendar',
                    'wtype' => 'calendar_filter_sidebar', 'title' => 'Calendar Filters', 'pos' => 'sidebar-right',
                    'chrome' => 'raw', 'bclass' => CalendarFilterSidebarPluginBlock::class,
                    'access' => 'authenticated', 'sort' => 10],
                ['wkey' => 'ui_documents_folder_tree', 'mod_name' => 'documents',
                    'wtype' => 'document_folders_tree', 'title' => 'Document Folders', 'pos' => 'sidebar-right',
                    'chrome' => 'raw', 'bclass' => DocumentFoldersTreePluginBlock::class,
                    'access' => 'authenticated', 'sort' => 20],
            );
        }

        array_push(
            $plugins,
            ['wkey' => 'ui_maps_tools_sidebar', 'mod_name' => 'maps',
                'wtype' => 'map_tools_sidebar', 'title' => 'Map Tools & Navigation', 'pos' => 'sidebar-right',
                'chrome' => 'raw', 'bclass' => MapToolsSidebarPluginBlock::class,
                'access' => 'authenticated', 'sort' => 30],
            ['wkey' => 'ui_shell_notification_banner', 'mod_name' => 'notifications',
                'wtype' => 'notification_banner', 'title' => 'Active Scheduled Notifications Banner',
                'pos' => 'below-top', 'bclass' => NotificationBannerPluginBlock::class,
                'access' => 'authenticated', 'sort' => 5],
            ['wkey' => 'ui_shell_ai_copilot', 'mod_name' => 'integrations',
                'wtype' => 'ai_copilot_launcher', 'title' => 'AI Copilot Assistant', 'pos' => 'status',
                'bclass' => AiCopilotLauncherPluginBlock::class, 'access' => 'authenticated', 'sort' => 55],
            ['wkey' => 'ui_shell_notifications_bell', 'mod_name' => 'notifications',
                'wtype' => 'notifications_bell', 'title' => 'Notifications Bell', 'pos' => 'status',
                'bclass' => NotificationsBellPluginBlock::class, 'access' => 'authenticated', 'sort' => 60],
            ['wkey' => 'ui_shell_user_profile', 'mod_name' => 'users', 'wtype' => 'user_profile_launcher',
                'title' => 'User Profile & Avatar Launcher', 'pos' => 'status',
                'bclass' => UserProfileLauncherPluginBlock::class, 'access' => 'authenticated', 'sort' => 70],
            ['wkey' => 'ui_shell_logout_action', 'mod_name' => 'users', 'wtype' => 'logout_action',
                'title' => 'Sign Out Action Button', 'pos' => 'status',
                'bclass' => LogoutActionPluginBlock::class, 'access' => 'authenticated', 'sort' => 80],
            ['wkey' => 'ui_shell_footer_status', 'mod_name' => 'about_licenses',
                'wtype' => 'system_footer_status', 'title' => 'System Footer Status & Version', 'pos' => 'footer',
                'bclass' => SystemFooterStatusPluginBlock::class, 'access' => 'authenticated', 'sort' => 10],
            ['wkey' => 'ui_sidebar_collapse_toggle', 'mod_name' => 'view_templates',
                'wtype' => 'sidebar_collapse_toggle', 'title' => 'Sidebar Collapse Toggle Button',
                'pos' => 'sidebar-bottom', 'bclass' => SidebarCollapseTogglePluginBlock::class,
                'access' => 'authenticated', 'sort' => 20],
            ['wkey' => 'ui_mobile_bottom_nav', 'mod_name' => 'system_menu', 'wtype' => 'mobile_bottom_nav',
                'title' => 'Mobile Bottom Navigation Dock', 'pos' => 'mobile-nav',
                'bclass' => MobileBottomNavPluginBlock::class, 'access' => 'authenticated', 'sort' => 10],
        );

        return $plugins;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildShopPlugins(): array
    {
        return [
            ['wkey' => 'ui_shop_notification_banner', 'mod_name' => 'notifications',
                'wtype' => 'notification_banner', 'title' => 'Storefront Scheduled Notifications Bar',
                'pos' => 'announcement-bar', 'bclass' => NotificationBannerPluginBlock::class,
                'access' => 'guest', 'sort' => 1],
            ['wkey' => 'ui_shop_brand_identity', 'mod_name' => 'view_templates', 'wtype' => 'storefront_brand',
                'title' => 'Storefront Brand Logo', 'pos' => 'brand',
                'bclass' => StorefrontBrandPluginBlock::class, 'access' => 'guest', 'sort' => 10],
            ['wkey' => 'ui_shop_navigation_menu', 'mod_name' => 'system_menu', 'wtype' => 'navigation_menu',
                'title' => 'Storefront Primary Menu', 'pos' => 'menu', 'variant' => 'horizontal_navbar',
                'bclass' => NavigationMenuBlock::class, 'access' => 'guest', 'sort' => 10],
            ['wkey' => 'ui_shop_search_box', 'mod_name' => 'layout_widgets', 'wtype' => 'search_box',
                'title' => 'Storefront Catalog Search', 'pos' => 'search',
                'bclass' => GlobalSearchPluginBlock::class, 'access' => 'guest', 'sort' => 10],
            ['wkey' => 'ui_shop_language_switcher', 'mod_name' => 'system_languages',
                'wtype' => 'language_switcher', 'title' => 'Storefront Language Switcher', 'pos' => 'header-prefs',
                'bclass' => LanguageSwitcherPluginBlock::class, 'access' => 'guest', 'sort' => 10],
            ['wkey' => 'ui_shop_accessibility_controls', 'mod_name' => 'view_templates',
                'wtype' => 'a11y_controls', 'title' => 'Storefront Accessibility Controls', 'pos' => 'header-prefs',
                'bclass' => AccessibilityControlsPluginBlock::class, 'access' => 'guest', 'sort' => 30],
            ['wkey' => 'ui_shop_b2b_controls', 'mod_name' => 'layout_widgets', 'wtype' => 'b2b_controls',
                'title' => 'Storefront B2B Net/Gross & Currencies', 'pos' => 'header-prefs',
                'bclass' => StorefrontB2bControlsPluginBlock::class, 'access' => 'guest', 'sort' => 20],
            ['wkey' => 'ui_shop_ai_copilot', 'mod_name' => 'layout_widgets', 'wtype' => 'ai_copilot_launcher',
                'title' => 'Storefront AI Copilot', 'pos' => 'status',
                'bclass' => AiCopilotLauncherPluginBlock::class, 'access' => 'authenticated', 'sort' => 25],
            ['wkey' => 'ui_shop_account_menu', 'mod_name' => 'layout_widgets', 'wtype' => 'account_menu',
                'title' => 'Storefront Customer Account Menu', 'pos' => 'status',
                'bclass' => StorefrontAccountMenuPluginBlock::class, 'access' => 'guest', 'sort' => 30],
            ['wkey' => 'ui_shop_cart_indicator', 'mod_name' => 'layout_widgets', 'wtype' => 'cart_indicator',
                'title' => 'Storefront Mini-Cart Indicator', 'pos' => 'status',
                'bclass' => CartIndicatorPluginBlock::class, 'access' => 'guest', 'sort' => 40],
        ];
    }
}
