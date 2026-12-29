<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\{
    Analytics\Presentation\Block\GoogleTagPluginBlock, Assistant\Presentation\Block\AiCopilotLauncherPluginBlock,
    Database\Security\SqlIdentifierValidator, Engine\Infrastructure\Schema\SqlTableSchemaHelper,
    Installer\Contract\PostInstallHookInterface,
    Search\Presentation\Block\GlobalSearchPluginBlock,
    Tier\Domain\Model\AppTier, Tier\Domain\Service\TierRegistry, Tier\Presentation\Block\TierSwitcherPluginBlock,
    Translation\Presentation\Block\LanguageSwitcherPluginBlock,
};
use App\Modules\Cms\Start\Settings\Presentation\Block\{
    CartIndicatorPluginBlock, CmsAccountMenuPluginBlock, CmsB2bControlsPluginBlock,
    CmsBrandPluginBlock, StoreIdentityWidgetBlock,
};
use App\Modules\Panel\Automation\Queue\Presentation\Block\TaskQueuePluginBlock;
use App\Modules\Panel\Server\About\Presentation\Block\SystemFooterStatusPluginBlock;
use App\Modules\Panel\Start\Notifications\Presentation\Block\{
    NotificationBannerPluginBlock, NotificationsBellPluginBlock,
};
use App\Modules\Panel\System\Menu\Presentation\Block\{MobileBottomNavPluginBlock, NavigationMenuBlock};
use App\Modules\Panel\System\ViewTemplates\Presentation\Block\{
    AccessibilityControlsPluginBlock, BrandIdentityPluginBlock, DeviceModeSwitcherPluginBlock,
    GuestTemplateSwitcherPluginBlock, SidebarCollapseTogglePluginBlock, WorkspaceBreadcrumbsPluginBlock,
};
use App\Modules\Workspace\Desk\Calendar\Presentation\Block\{
    CalendarFilterSidebarPluginBlock, CalendarQuickActionPluginBlock,
};
use App\Modules\Workspace\Desk\Documents\Presentation\Block\DocumentFoldersTreePluginBlock;
use App\Modules\Workspace\Desk\Maps\Presentation\Block\{MapsQuickActionPluginBlock, MapToolsSidebarPluginBlock};
use App\Modules\Workspace\Desk\Webmail\Presentation\Block\WebmailQuickActionPluginBlock;
use App\Modules\Workspace\Start\Comments\Presentation\Block\MentionsQuickActionPluginBlock;
use App\Modules\Workspace\Start\Users\Presentation\Block\{
    AuthLoginFormPluginBlock, ImpersonationSwitcherPluginBlock, LogoutActionPluginBlock, TierShowcasePluginBlock,
};
use PDO;
use PDOException;

/** Seeds baseline atomic UI shell plugins (`{prefix}core_layout_widgets`) across all registered tiers. */
final readonly class TierUiPluginsBaselineSeeder implements PostInstallHookInterface
{
    private const string ACCESS_AUTH = 'authenticated';
    private const string ACCESS_GUEST_ONLY = 'guest_only';
    private const string ACCESS_GUEST = 'guest';
    private const string POS_STATUS = 'status';
    private const string POS_SIDEBAR_RIGHT = 'sidebar-right';
    private const string POS_TOPBAR = 'topbar';
    private const array GATED_MODULE_WIDGETS = [
        'webmail' => ['ui_shell_quick_webmail'], 'comments' => ['ui_shell_quick_mentions'],
        'maps' => ['ui_shell_quick_maps', 'ui_maps_tools_sidebar'],
        'calendar' => ['ui_shell_quick_calendar', 'ui_calendar_filter_sidebar'],
        'documents' => ['ui_documents_folder_tree'],
    ];

    /** {@inheritdoc} */
    public function execute(PDO $pdo, string $prefix, array $tierConfig, array $options): void
    {
        unset($options);
        if (!SqlIdentifierValidator::isValid(rtrim($prefix, '_'))) { return; }
        $tierName = strtolower(trim((string) ($tierConfig['name'] ?? '')));
        $resolvedTier = $tierName !== '' ? AppTier::tryFromProfile($tierName) : AppTier::tryFromPrefix($prefix);
        if ($tierName === '') { $tierName = $resolvedTier !== null ? $resolvedTier->value : 'panel'; }
        [$isCms, $isControlPlane] = $this->resolveTierCapabilities($resolvedTier, $tierName, $prefix);
        try {
            if (!SqlTableSchemaHelper::tableExists($pdo, $prefix . 'core_layout_widgets')) { return; }
            $moduleIds = $this->loadModuleIdMap($pdo, $prefix, $tierName);
            $activeModules = $moduleIds !== [] ? $moduleIds : $this->fallbackActiveModules($tierName, $isControlPlane);
            $definitions = $isCms ? $this->buildCmsPlugins()
                : $this->buildWorkspacePlugins($isControlPlane, $activeModules);
            $this->upsertMissingPlugins($pdo, $prefix, $definitions, $moduleIds);
            if ($isCms) { $this->repairLegacyCmsBrandPlugin($pdo, $prefix); }
            elseif ($moduleIds !== []) { $this->pruneInactiveModuleShellPlugins($pdo, $prefix, $moduleIds); }
        } catch (PDOException $e) {
            error_log('[TierUiPluginsBaselineSeeder] Skipped for ' . $prefix . ': ' . $e->getMessage());
        }
    }

    /** @return array<string, int> */
    private function fallbackActiveModules(string $tierName, bool $isControlPlane): array
    {
        if ($isControlPlane) { return []; }
        $descMods = TierRegistry::descriptor($tierName)->modules ?? [];
        return $descMods !== [] ? array_fill_keys($descMods, 1)
            : ['documents' => 1, 'webmail' => 1, 'comments' => 1, 'maps' => 1, 'calendar' => 1];
    }

    /** @param array<string, int> $moduleIds */
    private function pruneInactiveModuleShellPlugins(PDO $pdo, string $prefix, array $moduleIds): void
    {
        $obsoleteKeys = [];
        foreach (self::GATED_MODULE_WIDGETS as $modName => $keys) {
            if (!isset($moduleIds[$modName])) { array_push($obsoleteKeys, ...$keys); }
        }
        if ($obsoleteKeys === []) { return; }
        $table = SqlIdentifierValidator::quote($prefix . 'core_layout_widgets');
        $inSql = implode(', ', array_map(static fn(string $k): string => "'{$k}'", $obsoleteKeys));
        $pdo->exec("DELETE FROM {$table} WHERE `widget_key` IN ({$inSql})");
    }

    /** @return array{0: bool, 1: bool} */
    private function resolveTierCapabilities(?AppTier $tier, string $tierName, string $prefix): array
    {
        $desc = TierRegistry::descriptor($tierName) ?? TierRegistry::findByPrefix($prefix);
        if ($desc !== null) {
            return [$desc->exposesGuestPlane(),
                $desc->hasCapability('multi_tier_management') || $desc->hasCapability('control_plane')];
        }
        return $tier !== null ? [$tier->descriptor()->exposesGuestPlane(), $tier->supportsMultiTierManagement()]
            : [false, false];
    }

    /** @return array<string, int> */
    private function loadModuleIdMap(PDO $pdo, string $prefix, string $tierName): array
    {
        $modulesTable = SqlIdentifierValidator::quote($prefix . 'core_module_records');
        $desc = TierRegistry::descriptor($tierName);
        $targetTierId = AppTier::tryFromProfile($tierName)?->tierId() ?? ($desc->id ?? 1);
        $checkDesc = $desc !== null && !$desc->hasCapability('control_plane') && $desc->modules !== [];
        $map = [];
        foreach ($this->fetchModuleCatalogRows($pdo, $modulesTable) as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            if ($name === '' || $id <= 0 || !self::isModuleCatalogRowEligible($row, $targetTierId)) { continue; }
            if (!$checkDesc || $name === 'users' || $desc->allowsOperationalModule($name)) { $map[$name] ??= $id; }
        }
        return $map;
    }

    /** @param array<string, mixed> $row */
    private static function isModuleCatalogRowEligible(array $row, int $targetTierId): bool
    {
        $active = ($row['special_access'] ?? null) !== null ? (int) $row['special_access'] === 1
            : (($row['is_active'] ?? null) === null || (int) $row['is_active'] !== 0);
        return $active && (($row['tier_id'] ?? null) === null || (int) $row['tier_id'] === $targetTierId);
    }

    /** @return list<array<string, mixed>> */
    private function fetchModuleCatalogRows(PDO $pdo, string $modulesTable): array
    {
        $errMsg = '';
        $queries = ['`name`, `id`, `tier_id`, `special_access`', '`name`, `id`, `tier_id`, `is_active`',
            '`name`, `id`, `tier_id`', '`name`, `id`'];
        foreach ($queries as $cols) {
            try {
                $stmt = $pdo->query("SELECT {$cols} FROM {$modulesTable} ORDER BY `id` ASC");
                return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            } catch (PDOException $e) { $errMsg = $e->getMessage(); }
        }
        error_log('[TierUiPluginsBaselineSeeder] Module catalog lookup skipped: ' . $errMsg);
        return [];
    }

    private function repairLegacyCmsBrandPlugin(PDO $pdo, string $prefix): void
    {
        $table = SqlIdentifierValidator::quote($prefix . 'core_layout_widgets');
        $stmt = $pdo->prepare("UPDATE {$table} SET `block_class` = :newClass, `widget_type` = 'storefront_brand' "
            . "WHERE `widget_key` = 'ui_shop_brand_identity' AND `block_class` = :oldClass");
        $stmt->execute([':newClass' => CmsBrandPluginBlock::class,
            ':oldClass' => StoreIdentityWidgetBlock::class]);
        $pdo->exec("UPDATE {$table} SET `position_code` = 'header-prefs' WHERE `widget_key` IN "
            . "('ui_shop_language_switcher', 'ui_shop_accessibility_controls', 'ui_shop_b2b_controls') "
            . "AND `position_code` = 'status'");
    }

    /**
     * @param list<array<string, mixed>> $definitions
     * @param array<string, int>         $moduleIds
     */
    private function upsertMissingPlugins(PDO $pdo, string $prefix, array $definitions, array $moduleIds): void
    {
        $table = SqlIdentifierValidator::quote($prefix . 'core_layout_widgets');
        $existingStmt = $pdo->query("SELECT `widget_key` FROM {$table}");
        $existingKeys = array_fill_keys(
            array_map('strval', $existingStmt !== false ? $existingStmt->fetchAll(PDO::FETCH_COLUMN) : []),
            true
        );
        $this->backfillMissingOwnerModuleIds($pdo, $table, $definitions, $moduleIds, $existingKeys);
        $missing = array_values(array_filter(
            $definitions, static fn(array $def): bool => !isset($existingKeys[(string) $def['wkey']])
        ));
        if ($missing === [] || ($insert = $this->preparePluginInsertStatement($pdo, $prefix, $table)) === null) {
            return;
        }
        $hasActive = SqlTableSchemaHelper::hasColumn($pdo, $prefix . 'core_layout_widgets', 'is_active');
        $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            foreach ($missing as $def) {
                $insert->execute(self::buildPluginInsertParams($def, $moduleIds, $hasActive));
            }
            if ($startedTx && $pdo->inTransaction()) { $pdo->commit(); }
        } catch (PDOException $e) {
            if ($startedTx && $pdo->inTransaction()) { $pdo->rollBack(); }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $def
     * @param array<string, int>   $moduleIds
     * @return array<string, mixed>
     */
    private static function buildPluginInsertParams(array $def, array $moduleIds, bool $hasActive): array
    {
        $modName = is_string($def['mod_name'] ?? null) ? $def['mod_name'] : '';
        $isActive = (int) ($def['active'] ?? 1);
        $params = [
            ':wkey' => $def['wkey'], ':mod_id' => $modName !== '' ? ($moduleIds[$modName] ?? null) : null,
            ':ptype' => $def['ptype'] ?? 'ui_shell', ':wtype' => $def['wtype'], ':title' => $def['title'],
            ':pos' => $def['pos'], ':theme' => $def['theme'] ?? '*',
            ':variant' => $def['variant'] ?? 'default', ':chrome' => $def['chrome'] ?? 'inherited',
            ':bclass' => $def['bclass'], ':access' => $def['access'], ':sort' => $def['sort'],
            ':special_access' => $isActive,
        ];
        if ($hasActive) { $params[':active'] = $isActive; }

        return $params;
    }

    /** @param list<array<string, mixed>> $definitions @param array<string, int> $moduleIds */
    private function backfillMissingOwnerModuleIds(
        PDO $pdo, string $table, array $definitions, array $moduleIds, array $existingKeys,
    ): void {
        $usersMid = $moduleIds['users'] ?? null;
        if ($usersMid === null || $existingKeys === []
            || ($stmt = $pdo->prepare("UPDATE {$table} SET `owner_module_id` = :mid "
                . 'WHERE `widget_key` = :wkey AND `owner_module_id` IS NULL')) === false
        ) {
            return;
        }
        foreach ($definitions as $def) {
            if (($def['mod_name'] ?? '') === 'users' && isset($existingKeys[(string) $def['wkey']])) {
                $stmt->execute([':mid' => $usersMid, ':wkey' => $def['wkey']]);
            }
        }
    }

    private function preparePluginInsertStatement(PDO $pdo, string $prefix, string $table): ?\PDOStatement
    {
        $rawTable = $prefix . 'core_layout_widgets';
        $hasShared = SqlTableSchemaHelper::hasColumn($pdo, $rawTable, 'is_shared');
        $hasActive = SqlTableSchemaHelper::hasColumn($pdo, $rawTable, 'is_active');
        [$shCol, $shVal] = [$hasShared ? ', `is_shared`' : '', $hasShared ? ', 0' : ''];
        [$acCol, $acVal] = [$hasActive ? ', `is_active`' : '', $hasActive ? ', :active' : ''];
        $stmt = $pdo->prepare("INSERT INTO {$table} (`widget_key`, `owner_module_id`, `plugin_type`, `widget_type`, "
            . '`title`, `show_title`, `module_tag`, `heading_tag`, `position_code`, `theme_name`, `display_variant`, '
            . '`chrome`, `block_class`, `language_code`, `view_access`, `menu_assignment`, `sort_order`, '
            . "`special_access`, `owner`, `created_by`{$acCol}{$shCol}) VALUES (:wkey, :mod_id, :ptype, :wtype, "
            . ":title, 0, 'div', 'h3', :pos, :theme, :variant, :chrome, :bclass, '*', :access, 'all', :sort, "
            . ":special_access, 1, 1{$acVal}{$shVal})");

        return $stmt !== false ? $stmt : null;
    }

    /** @param array<int|string, mixed> $spec @return array<string, mixed> */
    private static function def(
        string $wkey, string $modName, string $wtype, string $title, string $pos, string $bclass, array $spec,
    ): array {
        $access = (string) ($spec[0] ?? self::ACCESS_AUTH);
        $sort = (int) ($spec[1] ?? 10);
        unset($spec[0], $spec[1]);

        return ['wkey' => $wkey, 'mod_name' => $modName, 'wtype' => $wtype, 'title' => $title,
            'pos' => $pos, 'bclass' => $bclass, 'access' => $access, 'sort' => $sort, ...$spec];
    }

    /** @param array<string, int> $moduleIds @return list<array<string, mixed>> */
    private function buildWorkspacePlugins(bool $isControlPlane, array $moduleIds): array
    {
        [$g, $a, $top, $st] = [self::ACCESS_GUEST_ONLY, self::ACCESS_AUTH, self::POS_TOPBAR, self::POS_STATUS];
        $plugins = [
            self::def('ui_guest_language_switcher', 'system_languages', 'language_switcher',
                'Guest Language Switcher', $top, LanguageSwitcherPluginBlock::class, [$g, 10]),
            self::def('ui_guest_accessibility_controls', 'view_templates', 'a11y_controls',
                'Guest Font & Contrast Controls', $top, AccessibilityControlsPluginBlock::class, [$g, 20]),
            self::def('ui_guest_template_switcher', 'view_templates', 'template_switcher',
                'Guest Shell Template Switcher', $top, GuestTemplateSwitcherPluginBlock::class, [$g, 30]),
            self::def('ui_guest_device_mode', 'view_templates', 'device_mode_switcher',
                'Guest Device Mode Selector', $top, DeviceModeSwitcherPluginBlock::class, [$g, 40]),
            self::def('ui_guest_tier_showcase', 'users', 'tier_showcase', 'Login Workspace Showcase',
                'login-showcase', TierShowcasePluginBlock::class, [$g, 10, 'theme' => 'tabler']),
            self::def('ui_guest_auth_login_form', 'users', 'auth_login_form',
                'Authentication Sign-In Form', 'login', AuthLoginFormPluginBlock::class, [$g, 10]),
            self::def('ui_shell_brand_identity', 'view_templates', 'brand_identity',
                'Application Brand Identity & Logo', 'brand', BrandIdentityPluginBlock::class, [$a, 10]),
            self::def('ui_shell_navigation_menu', 'system_menu', 'navigation_menu', 'Primary Navigation Menu',
                'sidebar-left', NavigationMenuBlock::class, [$a, 10, 'variant' => 'default']),
            self::def('ui_shell_global_search', 'system_modules', 'global_search',
                'Global Search Bar', 'search', GlobalSearchPluginBlock::class, [$a, 10]),
            self::def('ui_shell_ai_copilot', 'integrations', 'ai_copilot_launcher',
                'AI Copilot Assistant', 'search', AiCopilotLauncherPluginBlock::class, [$a, 20]),
            self::def('ui_shell_breadcrumbs', 'view_templates', 'breadcrumbs',
                'Workspace Breadcrumbs & View Switcher', 'breadcrumbs', WorkspaceBreadcrumbsPluginBlock::class,
                [$a, 10, 'chrome' => 'raw']),
            self::def('ui_shell_impersonation_switcher', 'impersonation', 'impersonation_switcher',
                'User Impersonation Switcher', $st, ImpersonationSwitcherPluginBlock::class, [$a, 10]),
        ];
        if ($isControlPlane) {
            $plugins[] = self::def('ui_shell_tier_switcher', 'server_instances', 'tier_switcher',
                'Global Tier Context Switcher', 'sidebar-bottom', TierSwitcherPluginBlock::class, [$a, 10]);
        }
        return array_merge($plugins, $this->buildModuleGatedWorkspacePlugins($moduleIds), [
            self::def('ui_shell_notification_banner', 'notifications', 'notification_banner',
                'Active Scheduled Notifications Banner', 'below-top', NotificationBannerPluginBlock::class, [$a, 5]),
            self::def('ui_shell_task_queue', 'automation_queue', 'task_queue_button',
                'Background Task Queue', $st, TaskQueuePluginBlock::class, [$a, 55]),
            self::def('ui_shell_notifications_bell', 'notifications', 'notifications_bell',
                'Notifications Bell', $st, NotificationsBellPluginBlock::class, [$a, 60]),
            self::def('ui_shell_logout_action', 'users', 'logout_action',
                'Sign Out Action Button', $st, LogoutActionPluginBlock::class, [$a, 80]),
            self::def('ui_shell_footer_status', 'about_licenses', 'system_footer_status',
                'System Footer Status & Version', 'footer', SystemFooterStatusPluginBlock::class, [$a, 10]),
            self::def('ui_sidebar_collapse_toggle', 'view_templates', 'sidebar_collapse_toggle',
                'Sidebar Collapse Toggle Button', 'sidebar-bottom', SidebarCollapseTogglePluginBlock::class, [$a, 20]),
            self::def('ui_mobile_bottom_nav', 'system_menu', 'mobile_bottom_nav',
                'Mobile Bottom Navigation Dock', 'mobile-nav', MobileBottomNavPluginBlock::class, [$a, 10]),
            self::def('ui_shell_google_tag', 'layout_widgets', 'google_tag', 'Google Tag / Tag Manager',
                'head-scripts', GoogleTagPluginBlock::class, [$a, 1, 'ptype' => 'seo', 'chrome' => 'raw',
                    'active' => 0]),
        ]);
    }

    /** @param array<string, int> $moduleIds @return list<array<string, mixed>> */
    private function buildModuleGatedWorkspacePlugins(array $moduleIds): array
    {
        [$a, $gated] = [self::ACCESS_AUTH, []];
        if (isset($moduleIds['webmail'])) {
            $gated[] = self::def('ui_shell_quick_webmail', 'webmail', 'quick_webmail',
                'Webmail Quick Action', self::POS_STATUS, WebmailQuickActionPluginBlock::class, [$a, 20]);
        }
        if (isset($moduleIds['comments'])) {
            $gated[] = self::def('ui_shell_quick_mentions', 'comments', 'quick_mentions',
                'Mentions (@) Quick Action', self::POS_STATUS, MentionsQuickActionPluginBlock::class, [$a, 30]);
        }
        if (isset($moduleIds['maps'])) {
            $gated[] = self::def('ui_shell_quick_maps', 'maps', 'quick_maps',
                'Maps Quick Action', self::POS_STATUS, MapsQuickActionPluginBlock::class, [$a, 40]);
            $gated[] = self::def('ui_maps_tools_sidebar', 'maps', 'map_tools_sidebar', 'Map Tools & Navigation',
                self::POS_SIDEBAR_RIGHT, MapToolsSidebarPluginBlock::class, [$a, 30, 'chrome' => 'raw']);
        }
        if (isset($moduleIds['calendar'])) {
            $gated[] = self::def('ui_shell_quick_calendar', 'calendar', 'quick_calendar',
                'Calendar Quick Action', self::POS_STATUS, CalendarQuickActionPluginBlock::class, [$a, 50]);
            $gated[] = self::def('ui_calendar_filter_sidebar', 'calendar', 'calendar_filter_sidebar',
                'Calendar Filters', self::POS_SIDEBAR_RIGHT, CalendarFilterSidebarPluginBlock::class,
                [$a, 10, 'chrome' => 'raw']);
        }
        if (isset($moduleIds['documents'])) {
            $sort = isset($moduleIds['calendar']) ? 20 : 10;
            $gated[] = self::def('ui_documents_folder_tree', 'documents', 'document_folders_tree', 'Document Folders',
                self::POS_SIDEBAR_RIGHT, DocumentFoldersTreePluginBlock::class, [$a, $sort, 'chrome' => 'raw']);
        }

        return $gated;
    }

    /** @return list<array<string, mixed>> */
    private function buildCmsPlugins(): array
    {
        [$g, $nb] = [self::ACCESS_GUEST, NotificationBannerPluginBlock::class];
        [$b2b, $ac] = [CmsB2bControlsPluginBlock::class, AiCopilotLauncherPluginBlock::class];
        $am = CmsAccountMenuPluginBlock::class;
        return [
            self::def('ui_shop_notification_banner', 'notifications', 'notification_banner',
                'CMS Scheduled Notifications Bar', 'announcement-bar', $nb, [$g, 1]),
            self::def('ui_shop_brand_identity', 'view_templates', 'storefront_brand',
                'CMS Brand Logo', 'brand', CmsBrandPluginBlock::class, [$g, 10]),
            self::def('ui_shop_navigation_menu', 'system_menu', 'navigation_menu', 'CMS Primary Menu',
                'menu', NavigationMenuBlock::class, [$g, 10, 'variant' => 'horizontal_navbar']),
            self::def('ui_shop_search_box', 'layout_widgets', 'search_box',
                'CMS Catalog Search', 'search', GlobalSearchPluginBlock::class, [$g, 10]),
            self::def('ui_shop_language_switcher', 'system_languages', 'language_switcher',
                'CMS Language Switcher', 'header-prefs', LanguageSwitcherPluginBlock::class, [$g, 10]),
            self::def('ui_shop_accessibility_controls', 'view_templates', 'a11y_controls',
                'CMS Accessibility Controls', 'header-prefs', AccessibilityControlsPluginBlock::class, [$g, 30]),
            self::def('ui_shop_template_switcher', 'view_templates', 'template_switcher',
                'CMS Template Switcher', 'header-prefs', GuestTemplateSwitcherPluginBlock::class, [$g, 35]),
            self::def('ui_shop_b2b_controls', 'layout_widgets', 'b2b_controls',
                'CMS B2B Net/Gross & Currencies', 'header-prefs', $b2b, [$g, 20]),
            self::def('ui_shop_ai_copilot', 'layout_widgets', 'ai_copilot_launcher',
                'CMS AI Copilot', self::POS_STATUS, $ac, [self::ACCESS_AUTH, 25]),
            self::def('ui_shop_account_menu', 'layout_widgets', 'account_menu',
                'CMS Customer Account Menu', self::POS_STATUS, $am, [$g, 30]),
            self::def('ui_shop_cart_indicator', 'layout_widgets', 'cart_indicator',
                'CMS Mini-Cart Indicator', self::POS_STATUS, CartIndicatorPluginBlock::class, [$g, 40]),
            self::def('ui_shop_google_tag', 'layout_widgets', 'google_tag', 'Google Tag / Tag Manager',
                'head-scripts', GoogleTagPluginBlock::class, [$g, 1, 'ptype' => 'seo', 'chrome' => 'raw',
                    'active' => 0]),
        ];
    }
}
