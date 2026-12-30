<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\PostInstall;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Installer\Contract\PostInstallHookInterface;
use App\Core\Plugin\Application\Service\UnifiedPluginRegistry;
use App\Core\Tier\Domain\Model\{AppTier, TierCapability};
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Plugins\Commerce\{
    CartIndicator\Presentation\Block\CartIndicatorPluginBlock,
    CmsB2bControls\Presentation\Block\CmsB2bControlsPluginBlock,
};
use App\Plugins\Content\StoreIdentity\Presentation\Block\StoreIdentityWidgetBlock;
use App\Plugins\Shell\GlobalSearch\Presentation\Block\GlobalSearchPluginBlock;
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
        [$isWebShell, $isControlPlane, $caps] = $this->resolveTierCapabilities(
            $resolvedTier, $tierName, $prefix, $tierConfig
        );
        try {
            if (!SqlTableSchemaHelper::tableExists($pdo, $prefix . 'core_layout_widgets')) { return; }
            $moduleIds = $this->loadModuleIdMap($pdo, $prefix, $tierName);
            $activeModules = $moduleIds !== [] ? $moduleIds : $this->fallbackActiveModules($tierName, $isControlPlane);
            $definitions = $isWebShell ? $this->buildCmsPlugins($caps)
                : $this->buildWorkspacePlugins($isControlPlane, $activeModules);
            $this->upsertMissingPlugins($pdo, $prefix, $definitions, $moduleIds);
            $this->syncLegacyCorePluginClasses($pdo, $prefix, $definitions);
            if ($isWebShell) { $this->repairLegacyCmsBrandPlugin($pdo, $prefix); }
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

    /**
     * @param array<string, mixed> $tierConfig
     * @return array{0: bool, 1: bool, 2: list<string>}
     */
    private function resolveTierCapabilities(
        ?AppTier $tier, string $tierName, string $prefix, array $tierConfig = []
    ): array {
        $desc = TierRegistry::descriptor($tierName) ?? TierRegistry::findByPrefix($prefix) ?? $tier?->descriptor();
        $rawCaps = is_array($tierConfig['capabilities'] ?? null)
            ? array_values(array_filter($tierConfig['capabilities'], 'is_string'))
            : [];
        $caps = $desc !== null
            ? $desc->capabilities
            : TierCapability::expandCapabilities((string) ($tierConfig['preset'] ?? ''), $rawCaps);
        $isControlPlane = in_array('multi_tier_management', $caps, true) || in_array('control_plane', $caps, true);
        $isBackoffice = $isControlPlane || in_array('workspace', $caps, true);
        $hasWebCap = in_array(TierCapability::ContentPublishing->value, $caps, true)
            || in_array(TierCapability::CommerceStorefront->value, $caps, true)
            || in_array(TierCapability::SelfServicePortal->value, $caps, true)
            || ($desc?->exposesGuestPlane() ?? false);

        return [!$isBackoffice && $hasWebCap, $isControlPlane, $caps];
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
        $pdo->exec("UPDATE {$table} SET `position_code` = 'header-prefs' WHERE `widget_key` IN "
            . "('ui_shop_language_switcher', 'ui_shop_accessibility_controls', 'ui_shop_b2b_controls') "
            . "AND `position_code` = 'status'");
    }
    /** @param list<array<string, mixed>> $definitions */
    private function syncLegacyCorePluginClasses(PDO $pdo, string $prefix, array $definitions): void
    {
        $table = SqlIdentifierValidator::quote($prefix . 'core_layout_widgets');
        $rowsStmt = $pdo->query("SELECT `widget_key`, `widget_type`, `block_class` FROM {$table}");
        if ($rowsStmt === false) { return; }
        $byKey = [];
        foreach ($definitions as $def) {
            if (($def['bclass'] ?? '') !== '') { $byKey[(string) $def['wkey']] = $def; }
        }
        $registry = UnifiedPluginRegistry::forProject(TierRegistry::getRootDir());
        $updFull = $pdo->prepare(
            "UPDATE {$table} SET `block_class` = :bclass, `title` = :title WHERE `widget_key` = :k"
        );
        $updCls = $pdo->prepare("UPDATE {$table} SET `block_class` = :bclass WHERE `widget_key` = :k");
        if ($updFull === false || $updCls === false) { return; }
        foreach ($rowsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cls = (string) ($row['block_class'] ?? '');
            $isLegacy = str_starts_with($cls, 'App\\Modules\\') || str_starts_with($cls, 'App\\Core\\')
                || $cls === StoreIdentityWidgetBlock::class;
            if (!$isLegacy) { continue; }
            $wkey = (string) ($row['widget_key'] ?? '');
            if (isset($byKey[$wkey])) {
                $updFull->execute([
                    ':bclass' => $byKey[$wkey]['bclass'], ':title' => $byKey[$wkey]['title'], ':k' => $wkey,
                ]);
            } elseif (($manifest = $registry->findByKey((string) ($row['widget_type'] ?? ''))) !== null
                && $manifest->blockClass !== ''
            ) {
                $updCls->execute([':bclass' => $manifest->blockClass, ':k' => $wkey]);
            }
        }
    }
    /** @param list<array<string, mixed>> $definitions @param array<string, int> $moduleIds */
    private function upsertMissingPlugins(PDO $pdo, string $prefix, array $definitions, array $moduleIds): void
    {
        $table = SqlIdentifierValidator::quote($prefix . 'core_layout_widgets');
        $existingStmt = $pdo->query("SELECT `widget_key` FROM {$table}");
        $existingKeys = array_fill_keys(
            array_map('strval', $existingStmt !== false ? $existingStmt->fetchAll(PDO::FETCH_COLUMN) : []), true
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

    /** @param array<string, mixed> $def @param array<string, int> $moduleIds @return array<string, mixed> */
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
        $resolvedClass = $bclass !== ''
            ? $bclass
            : (UnifiedPluginRegistry::forProject(TierRegistry::getRootDir())->findByKey($wtype)->blockClass ?? '');

        return ['wkey' => $wkey, 'mod_name' => $modName, 'wtype' => $wtype, 'title' => $title,
            'pos' => $pos, 'bclass' => $resolvedClass, 'access' => $access, 'sort' => $sort, ...$spec];
    }
    /** @param array<string, int> $moduleIds @return list<array<string, mixed>> */
    private function buildWorkspacePlugins(bool $isControlPlane, array $moduleIds): array
    {
        [$g, $a, $top, $st] = [self::ACCESS_GUEST_ONLY, self::ACCESS_AUTH, self::POS_TOPBAR, self::POS_STATUS];
        $base = [
            ['ui_guest_language_switcher', 'system_languages', 'language_switcher', 'Guest Language', $top, [$g, 10]],
            ['ui_guest_accessibility_controls', 'view_templates', 'a11y_controls', 'Guest Contrast', $top, [$g, 20]],
            ['ui_guest_template_switcher', 'view_templates', 'template_switcher', 'Guest Template', $top, [$g, 30]],
            ['ui_guest_device_mode', 'view_templates', 'device_mode_switcher', 'Guest Device Mode', $top, [$g, 40]],
            ['ui_guest_tier_showcase', 'users', 'tier_showcase', 'Showcase',
                'login-showcase', [$g, 10, 'theme' => 'tabler']],
            ['ui_guest_auth_login_form', 'users', 'auth_login_form', 'Sign-In Form', 'login', [$g, 10]],
            ['ui_shell_brand_identity', 'view_templates', 'brand_identity', 'Brand Identity & Logo', 'brand', [$a, 10]],
            ['ui_shell_navigation_menu', 'system_menu', 'navigation_menu', 'Navigation Menu',
                'sidebar-left', [$a, 10, 'variant' => 'default']],
            ['ui_shell_global_search', 'system_modules', 'global_search', 'Global Search Bar', 'search', [$a, 10]],
            ['ui_shell_ai_copilot', 'integrations', 'ai_copilot_launcher', 'AI Copilot Assistant', 'search', [$a, 20]],
            ['ui_shell_breadcrumbs', 'view_templates', 'breadcrumbs', 'Workspace Breadcrumbs',
                'breadcrumbs', [$a, 10, 'chrome' => 'raw']],
            ['ui_shell_impersonation_switcher', 'impersonation', 'impersonation_switcher',
                'Impersonation', $st, [$a, 10]],
        ];
        if ($isControlPlane) {
            $base[] = ['ui_shell_tier_switcher', 'server_instances', 'tier_switcher',
                'Tier Switcher', 'sidebar-bottom', [$a, 10]];
        }
        $tail = [
            ['ui_shell_notification_banner', 'notifications', 'notification_banner',
                'Notifications Banner', 'below-top', [$a, 5]],
            ['ui_shell_task_queue', 'automation_queue', 'task_queue_button', 'Background Task Queue', $st, [$a, 55]],
            ['ui_shell_notifications_bell', 'notifications', 'notifications_bell', 'Notifications Bell', $st, [$a, 60]],
            ['ui_shell_logout_action', 'users', 'logout_action', 'Sign Out Action Button', $st, [$a, 80]],
            ['ui_shell_footer_status', 'about_licenses', 'system_footer_status', 'Footer Status', 'footer', [$a, 10]],
            ['ui_sidebar_collapse_toggle', 'view_templates', 'sidebar_collapse_toggle',
                'Sidebar Collapse', 'sidebar-bottom', [$a, 20]],
            ['ui_mobile_bottom_nav', 'system_menu', 'mobile_bottom_nav', 'Mobile Bottom Nav', 'mobile-nav', [$a, 10]],
            ['ui_shell_google_tag', 'layout_widgets', 'google_tag', 'Google Tag',
                'head-scripts', [$a, 1, 'ptype' => 'seo', 'chrome' => 'raw', 'active' => 0]],
        ];
        $mapSpec = static fn(array $r): array => self::def($r[0], $r[1], $r[2], $r[3], $r[4], '', $r[5]);

        return [
            ...array_map($mapSpec, $base),
            ...$this->buildModuleGatedWorkspacePlugins($moduleIds),
            ...array_map($mapSpec, $tail),
        ];
    }

    /** @param array<string, int> $moduleIds @return list<array<string, mixed>> */
    private function buildModuleGatedWorkspacePlugins(array $moduleIds): array
    {
        $gated = [];
        $a = self::ACCESS_AUTH;
        if (isset($moduleIds['webmail'])) { $gated[] = self::def('ui_shell_quick_webmail', 'webmail',
            'quick_webmail', 'Webmail Quick Action', self::POS_STATUS, '', [$a, 20]); }
        if (isset($moduleIds['comments'])) { $gated[] = self::def('ui_shell_quick_mentions', 'comments',
            'quick_mentions', 'Mentions (@) Quick Action', self::POS_STATUS, '', [$a, 30]); }
        if (isset($moduleIds['maps'])) {
            $gated[] = self::def('ui_shell_quick_maps', 'maps', 'quick_maps',
                'Maps Quick Action', self::POS_STATUS, '', [$a, 40]);
            $gated[] = self::def('ui_maps_tools_sidebar', 'maps', 'map_tools_sidebar',
                'Map Tools & Navigation', self::POS_SIDEBAR_RIGHT, '', [$a, 30, 'chrome' => 'raw']);
        }
        if (isset($moduleIds['calendar'])) {
            $gated[] = self::def('ui_shell_quick_calendar', 'calendar', 'quick_calendar',
                'Calendar Quick Action', self::POS_STATUS, '', [$a, 50]);
            $gated[] = self::def('ui_calendar_filter_sidebar', 'calendar', 'calendar_filter_sidebar',
                'Calendar Filters', self::POS_SIDEBAR_RIGHT, '', [$a, 10, 'chrome' => 'raw']);
        }
        if (isset($moduleIds['documents'])) { $gated[] = self::def('ui_documents_folder_tree', 'documents',
            'document_folders_tree', 'Document Folders', self::POS_SIDEBAR_RIGHT, '',
            [$a, isset($moduleIds['calendar']) ? 20 : 10, 'chrome' => 'raw']); }
        return $gated;
    }
    /** @param list<string> $caps @return list<array<string, mixed>> */
    private function buildCmsPlugins(array $caps = []): array
    {
        $hasGuest = $caps === [] || in_array(TierCapability::GuestAccess->value, $caps, true);
        $hasCommerce = $caps === [] || in_array(TierCapability::CommerceStorefront->value, $caps, true);
        $hasB2b = $caps === [] || $hasCommerce || in_array(TierCapability::B2bCommerce->value, $caps, true);
        $hasAccount = $caps === [] || !$hasGuest
            || in_array(TierCapability::SelfServicePortal->value, $caps, true)
            || in_array(TierCapability::PublicRegistration->value, $caps, true);
        $vis = $hasGuest ? self::ACCESS_GUEST : self::ACCESS_AUTH;
        $rows = [
            ['ui_shop_notification_banner', 'notifications', 'notification_banner', 'Notifications Bar',
                'announcement-bar', '', [$vis, 1]],
            ['ui_shop_brand_identity', 'view_templates', 'storefront_brand', 'Brand Logo', 'brand', '', [$vis, 10]],
            ['ui_shop_navigation_menu', 'system_menu', 'navigation_menu', 'Primary Menu',
                'menu', '', [$vis, 10, 'variant' => 'horizontal_navbar']],
            ['ui_shop_search_box', 'layout_widgets', 'search_box', 'Catalog Search',
                'search', GlobalSearchPluginBlock::class, [$vis, 10]],
            ['ui_shop_language_switcher', 'system_languages', 'language_switcher',
                'Language Switcher', 'header-prefs', '', [$vis, 10]],
            ['ui_shop_accessibility_controls', 'view_templates', 'a11y_controls',
                'Accessibility Controls', 'header-prefs', '', [$vis, 30]],
            ['ui_shop_template_switcher', 'view_templates', 'template_switcher',
                'Template Switcher', 'header-prefs', '', [$vis, 35]],
            ['ui_shop_ai_copilot', 'layout_widgets', 'ai_copilot_launcher',
                'AI Copilot', self::POS_STATUS, '', [self::ACCESS_AUTH, 25]],
            ['ui_shop_google_tag', 'layout_widgets', 'google_tag', 'Google Tag',
                'head-scripts', '', [$vis, 1, 'ptype' => 'seo', 'chrome' => 'raw', 'active' => 0]],
        ];
        if ($hasB2b) { $rows[] = ['ui_shop_b2b_controls', 'layout_widgets', 'b2b_controls',
            'B2B Controls', 'header-prefs', CmsB2bControlsPluginBlock::class, [$vis, 20]]; }
        if ($hasAccount) { $rows[] = ['ui_shop_account_menu', 'layout_widgets', 'account_menu',
            'Account Menu', self::POS_STATUS, '', [$vis, 30]]; }
        if ($hasCommerce) { $rows[] = ['ui_shop_cart_indicator', 'layout_widgets', 'cart_indicator',
            'Mini-Cart Indicator', self::POS_STATUS, CartIndicatorPluginBlock::class, [$vis, 40]]; }
        return array_map(
            static fn(array $r): array => self::def($r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6]), $rows
        );
    }
}
