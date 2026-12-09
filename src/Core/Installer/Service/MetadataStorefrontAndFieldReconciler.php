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

    public function __construct(private PDO $pdo) {}

    /** @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection. */
    public function repairTier(string $prefix, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');

        return $this->pruneRetiredShopCouponsModule($safePrefix, $existingTables)
            + $this->alignRelationsGridArchetypeFields($safePrefix, $existingTables)
            + $this->alignWorkloadActionSharedDefaults($safePrefix, $existingTables)
            + $this->reconcileStorefrontCartViewTemplates($safePrefix, $existingTables);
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

        return $this->execAffected(
            "UPDATE {$qAct} SET `is_shared` = 1 "
            . "WHERE `id` IN (74, 75) AND `name` IN ('add_widget', 'manage') AND `is_shared` = 0"
        );
    }

    /** @param array<string, bool> $existingTables */
    private function pruneRetiredShopCouponsModule(string $prefix, array $existingTables): int
    {
        $modTable = $prefix . 'core_module_records';
        if (!isset($existingTables[$modTable])) {
            return 0;
        }
        $qMod = SqlIdentifierValidator::quote($modTable);

        return $this->execAffected("DELETE FROM {$qMod} WHERE `id` = 133 AND `name` = 'shop_coupons'");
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
