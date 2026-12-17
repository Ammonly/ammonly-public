<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Reconciles retired storefront catalog records (`shop_coupons` #133, legacy `show_coupon_box` cart style defaults)
 * and explicitly declared archetype ownership/sharing fields (`system_relations_grid` #30) on upgraded instances.
 */
final readonly class MetadataStorefrontAndFieldReconciler
{
    private const string CART_VIEW_DESC_OLD =
        'Standard 2-column shopping cart with progress stepper, free shipping bar, coupon box, and cross-sell zone.';
    private const string CART_VIEW_DESC_NEW =
        'Standard 2-column shopping cart with progress stepper, free shipping bar, and cross-sell zone.';
    private const string CART_VIEW_STYLE_OLD =
        '{"container_size":"container-xl","sub_layout":"standard","show_breadcrumbs":true,'
        . '"show_stepper":true,"show_free_shipping_bar":true,"show_coupon_box":true,"show_trust_badges":true}';
    private const string CART_VIEW_STYLE_NEW =
        '{"container_size":"container-xl","sub_layout":"standard","show_breadcrumbs":true,'
        . '"show_stepper":true,"show_free_shipping_bar":true,"show_trust_badges":true}';
    private const string CART_B2B_STYLE_OLD =
        '{"container_size":"container-xl","sub_layout":"b2b_quick_order","show_breadcrumbs":true,'
        . '"show_stepper":true,"show_free_shipping_bar":true,"show_coupon_box":true,"show_trust_badges":true}';
    private const string CART_B2B_STYLE_NEW =
        '{"container_size":"container-xl","sub_layout":"b2b_quick_order","show_breadcrumbs":true,'
        . '"show_stepper":true,"show_free_shipping_bar":true,"show_trust_badges":true}';

    /** @var array<string, array{0: int, 1: int}> */
    private const array CRM_HELPER_MODULE_ID_ALIGNMENT = [
        'pricing_lookup' => [2114, 2110],
        'inventory'      => [2115, 2111],
        'dav'            => [2116, 2112],
    ];

    public function __construct(private PDO $pdo) {}

    /** @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection. */
    public function repairTier(string $prefix, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');

        return $this->pruneRetiredShopCouponsModule($safePrefix, $existingTables)
            + $this->reconcilePanelAboutRequirementsModule($safePrefix, $existingTables)
            + $this->reconcileEngineModuleApiEndpoints($safePrefix, $existingTables)
            + $this->reconcileMultiValueViewAccessFields($safePrefix, $existingTables)
            + $this->reconcileMenuTargetTypePicklist1281($safePrefix, $existingTables)
            + $this->reconcileCrmHelperModuleIds($safePrefix, $existingTables)
            + $this->reconcileStorefrontMenuRecords($safePrefix, $existingTables)
            + $this->alignRelationsGridArchetypeFields($safePrefix, $existingTables)
            + $this->alignWorkloadActionSharedDefaults($safePrefix, $existingTables)
            + $this->reconcileStorefrontCartViewTemplates($safePrefix, $existingTables)
            + (new MetadataNewsletterAndOperationalReconciler($this->pdo))->repairTier($safePrefix, $existingTables)
            + (new MetadataWorkspaceAndFieldCatalogReconciler($this->pdo))->repairTier($safePrefix, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function reconcilePanelAboutRequirementsModule(string $prefix, array $existingTables): int
    {
        $modTable = $prefix . 'core_module_records';
        if ($prefix !== AppTier::panel()->prefix() || !isset($existingTables[$modTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
        if (!isset($cols['system_key'], $cols['allowed_hosts'])) {
            return 0;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ig = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
        $qMod = SqlIdentifierValidator::quote($modTable);
        $repairs = $this->execAffected(
            "UPDATE {$ig} {$qMod} SET `id` = 1221, `system_key` = 'panel.requirements', `allowed_hosts` = '[1]' "
            . "WHERE `id` = 2113 AND `name` = 'about_requirements'"
        );
        $repairs += $this->execAffected(
            "UPDATE {$qMod} SET `system_key` = 'panel.requirements', `allowed_hosts` = '[1]' "
            . "WHERE `id` = 1221 AND `name` = 'about_requirements' "
            . "AND (`system_key` != 'panel.requirements' OR COALESCE(`allowed_hosts`, '') != '[1]')"
        );
        $fldTable = $prefix . 'core_field_records';
        if (isset($existingTables[$fldTable])) {
            $qFld = SqlIdentifierValidator::quote($fldTable);
            $repairs += $this->execAffected("DELETE FROM {$qFld} WHERE `module_id` IN (1221, 2113)");
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileEngineModuleApiEndpoints(string $prefix, array $existingTables): int
    {
        $modTable = $prefix . 'core_module_records';
        if (!isset($existingTables[$modTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
        if (!isset($cols['api_endpoint'])) {
            return 0;
        }
        $qMod = SqlIdentifierValidator::quote($modTable);

        return $this->execAffected(
            "UPDATE {$qMod} SET `api_endpoint` = REPLACE(`api_endpoint`, '/htmx/engine/', '/api/v1/engine/') "
            . "WHERE `api_endpoint` LIKE '/htmx/engine/%'"
        );
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileMultiValueViewAccessFields(string $prefix, array $existingTables): int
    {
        $fldTable = $prefix . 'core_field_records';
        if (!isset($existingTables[$fldTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable);
        if (!isset($cols['module_id'], $cols['field_key'], $cols['uitype_id'])) {
            return 0;
        }
        $qFld = SqlIdentifierValidator::quote($fldTable);

        return $this->execAffected(
            "UPDATE {$qFld} SET `uitype_id` = 6015 "
            . "WHERE `module_id` IN (2, 94, 122, 128, 1081) AND `field_key` = 'view_access' AND `uitype_id` = 6001"
        );
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileMenuTargetTypePicklist1281(string $prefix, array $existingTables): int
    {
        $valTable = $prefix . 'core_picklist_value_records';
        if (!isset($existingTables[$valTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $valTable);
        if (!isset($cols['picklist_id'], $cols['value'], $cols['label'], $cols['sort_order'], $cols['is_default'])) {
            return 0;
        }
        $qVal = SqlIdentifierValidator::quote($valTable);

        return $this->execAffected(
            "UPDATE {$qVal} "
            . "SET `label` = CASE WHEN `label` = 'Module View (CRUD / Tree)' "
            . "THEN 'Module View (Legacy Alias)' ELSE `label` END, "
            . "`sort_order` = CASE WHEN `sort_order` = 1 THEN 2 ELSE `sort_order` END, "
            . "`is_default` = 0 "
            . "WHERE `picklist_id` = 1281 AND `value` = 'module_view' "
            . "AND (`is_default` = 1 OR `label` = 'Module View (CRUD / Tree)' OR `sort_order` = 1)"
        );
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileCrmHelperModuleIds(string $prefix, array $existingTables): int
    {
        $modTable = $prefix . 'core_module_records';
        if ($prefix !== AppTier::crm()->prefix() || !isset($existingTables[$modTable])) {
            return 0;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ignoreKw = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
        $qMod = SqlIdentifierValidator::quote($modTable);
        $repairs = 0;
        foreach (self::CRM_HELPER_MODULE_ID_ALIGNMENT as $modName => [$oldId, $newId]) {
            $moved = $this->execAffected(
                "UPDATE {$ignoreKw} {$qMod} SET `id` = {$newId} WHERE `id` = {$oldId} AND `name` = '{$modName}'"
            );
            if ($moved === 0) {
                continue;
            }
            $repairs += $moved;
            foreach ([
                'core_field_records', 'core_section_records', 'core_filter_records',
                'core_prefix_records', 'core_access_modules',
            ] as $sfx) {
                $child = $prefix . $sfx;
                if (isset($existingTables[$child])) {
                    $qChild = SqlIdentifierValidator::quote($child);
                    $repairs += $this->execAffected(
                        "UPDATE {$ignoreKw} {$qChild} SET `module_id` = {$newId} WHERE `module_id` = {$oldId}"
                    );
                    $this->execAffected("DELETE FROM {$qChild} WHERE `module_id` = {$oldId}");
                }
            }
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileStorefrontMenuRecords(string $prefix, array $existingTables): int
    {
        $menuTable = $prefix . 'core_menu_records';
        $isShopOrPanel = $prefix === AppTier::shop()->prefix() || $prefix === AppTier::panel()->prefix();
        if (!$isShopOrPanel || !isset($existingTables[$menuTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $menuTable);
        if (!isset($cols['label'], $cols['route_url'], $cols['icon_class'], $cols['sort_order'], $cols['parent_id'])) {
            return 0;
        }
        $qMenu = SqlIdentifierValidator::quote($menuTable);
        $tierFilter = isset($cols['target_tier_id']) ? '`target_tier_id` = 4 AND ' : '';
        $viewAccSet = isset($cols['view_access']) ? "`view_access` = 'public', " : '';
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ig = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';
        $repairs = $this->execAffected(
            "UPDATE {$qMenu} SET `label` = 'my_orders_nav', `route_url` = '/shop/account/orders', "
            . "`icon_class` = 'bi bi-box-seam', `sort_order` = 2 "
            . "WHERE {$tierFilter}`id` = 4210 AND `label` = 'Orders'"
        ) + $this->execAffected(
            "UPDATE {$qMenu} SET {$viewAccSet}`label` = 'nav_cart', `sort_order` = 8 "
            . "WHERE {$tierFilter}`id` = 4220 AND `label` = 'Carts'"
        );
        foreach ([4671 => [4831, 'Dashboard'], 4672 => [4832, 'System'], 4673 => [4833, 'Notifications']] as $o => $m) {
            $repairs += $this->execAffected(
                "UPDATE {$ig} {$qMenu} SET `id` = {$m[0]} WHERE {$tierFilter}`id` = {$o} AND `label` = '{$m[1]}'"
            );
            $repairs += $this->execAffected(
                "DELETE FROM {$qMenu} WHERE {$tierFilter}`id` = {$o} AND `label` = '{$m[1]}'"
            );
        }

        return $repairs + $this->execAffected(
            "UPDATE {$qMenu} SET `parent_id` = 4832 WHERE {$tierFilter}`id` = 4833 AND `parent_id` = 4672"
        );
    }

    /** @param array<string, bool> $existingTables */
    private function alignWorkloadActionSharedDefaults(string $prefix, array $existingTables): int
    {
        $actTable = $prefix . 'core_action_records';
        $isSharedDefaultTier = $prefix === AppTier::helpdesk()->prefix() || $prefix === AppTier::shop()->prefix();
        if (!$isSharedDefaultTier || !isset($existingTables[$actTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $actTable);
        if (!isset($cols['is_shared'])) {
            return 0;
        }
        $qAct = SqlIdentifierValidator::quote($actTable);

        $repairs = $this->execAffected(
            "UPDATE {$qAct} SET `is_shared` = 1 "
            . "WHERE `id` IN (74, 75) AND `name` IN ('add_widget', 'manage') AND `is_shared` = 0"
        );
        if (isset($cols['module_id'])) {
            $repairs += $this->execAffected(
                "UPDATE {$qAct} SET `is_shared` = 0 "
                . "WHERE `module_id` = 115 AND `name` IN ('change_level', 'clear_logs', 'download_logs') "
                . 'AND `is_shared` = 1'
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function pruneRetiredShopCouponsModule(string $prefix, array $existingTables): int
    {
        $repairs = 0;
        $modTable = $prefix . 'core_module_records';
        if (isset($existingTables[$modTable])) {
            $qMod = SqlIdentifierValidator::quote($modTable);
            $repairs += $this->execAffected(
                "DELETE FROM {$qMod} WHERE (`id` = 133 AND `name` = 'shop_coupons') "
                . "OR (`id` = 33 AND `name` = 'system_widgets_record')"
            );
        }
        foreach (['core_section_records', 'core_field_records', 'core_filter_records'] as $sfx) {
            if (isset($existingTables[$prefix . $sfx])) {
                $qSub = SqlIdentifierValidator::quote($prefix . $sfx);
                $repairs += $this->execAffected("DELETE FROM {$qSub} WHERE `module_id` = 33");
            }
        }
        if (isset($existingTables[$prefix . 'core_menu_records'])) {
            $qMenu = SqlIdentifierValidator::quote($prefix . 'core_menu_records');
            $repairs += $this->execAffected(
                "DELETE FROM {$qMenu} WHERE `id` = 620 AND `route_url` = '/system/widgets-record'"
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function alignRelationsGridArchetypeFields(string $prefix, array $existingTables): int
    {
        $fieldsTable = $prefix . 'core_field_records';
        if (!isset($existingTables[$fieldsTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fieldsTable);
        if (!isset($cols['is_system'], $cols['sort_order'], $cols['label'])) {
            return 0;
        }
        $qF = SqlIdentifierValidator::quote($fieldsTable);
        $repairs = $this->execAffected(
            "UPDATE {$qF} SET `is_system` = 0, `label` = 'Shared Placement', `sort_order` = 150 "
            . "WHERE `module_id` = 30 AND `field_key` = 'is_shared' AND `is_system` = 1 AND `label` = 'Shared'"
        );
        if (isset($cols['is_mandatory'], $cols['relation_module'])) {
            $usersMod = $prefix === AppTier::panel()->prefix()
                ? 'system_users'
                : AppTier::fromPrefix($prefix)->usersModuleName();
            $repairs += $this->execAffected(
                "UPDATE {$qF} SET `is_system` = 0, `is_mandatory` = 0, `relation_module` = '{$usersMod}', "
                . "`sort_order` = 940 WHERE `module_id` = 30 AND `field_key` = 'owner' AND `is_system` = 1"
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileStorefrontCartViewTemplates(string $prefix, array $existingTables): int
    {
        $tplTable = $prefix . 'core_view_template_records';
        if ($prefix !== AppTier::shop()->prefix() || !isset($existingTables[$tplTable])) {
            return 0;
        }
        $qTpl = SqlIdentifierValidator::quote($tplTable);
        $repairs = 0;
        try {
            $s1 = $this->pdo->prepare(
                "UPDATE {$qTpl} SET `description` = :d_new, `style_config_json` = :s_new "
                . "WHERE `code` = 'shop_cart_view' AND `description` = :d_old AND `style_config_json` = :s_old"
            );
            $s1->execute([
                ':d_new' => self::CART_VIEW_DESC_NEW, ':s_new' => self::CART_VIEW_STYLE_NEW,
                ':d_old' => self::CART_VIEW_DESC_OLD, ':s_old' => self::CART_VIEW_STYLE_OLD,
            ]);
            $repairs += $s1->rowCount();

            $s2 = $this->pdo->prepare(
                "UPDATE {$qTpl} SET `style_config_json` = :s_new "
                . "WHERE `code` = 'shop_cart_b2b' AND `style_config_json` = :s_old"
            );
            $s2->execute([':s_new' => self::CART_B2B_STYLE_NEW, ':s_old' => self::CART_B2B_STYLE_OLD]);
            $repairs += $s2->rowCount();

            $s3 = $this->pdo->prepare(
                "UPDATE {$qTpl} SET `is_active` = 0 "
                . "WHERE `code` IN ('shop_theme_atelier_editorial', 'shop_theme_pulse_bento') "
                . 'AND `is_default` = 0 AND `is_active` = 1'
            );
            $s3->execute();
            $repairs += $s3->rowCount();
        } catch (PDOException $e) {
            error_log('MetadataStorefrontAndFieldReconciler template error: ' . $e->getMessage());
        }

        return $repairs;
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('MetadataStorefrontAndFieldReconciler SQL error: ' . $e->getMessage());

            return 0;
        }
    }
}
