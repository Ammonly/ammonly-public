<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\{Model\AppTier, Service\TierRegistry};
use PDO;
use PDOException;

/**
 * Reconciles declarative Newsletter Event Ledger (`ADR-0041`), Campaigns (`#105`), Contacts (`#38`),
 * and per-tier operational log/queue catalog records across all 4 tiers and isolated workload nodes.
 */
final readonly class MetadataNewsletterAndOperationalReconciler
{
    private const string LEGACY_SHOP_NWL_PARAMS =
        '{"category_code":"shop_news","show_last_name":true,"source":"shop_plugin"}';
    private const string CANONICAL_SHOP_NWL_PARAMS =
        '{"campaign_names":"Store News","form_fields":"","source":"shop_plugin"}';
    private const string CANONICAL_NWL_STATUS_DESC =
        'Newsletter consent event status dictionary (subscribed, confirmed, unsubscribed, error)';
    private const string CANONICAL_CRM_NWL_DESC =
        'CRM marketing newsletter event ledger linked to Contacts and Campaigns';

    /** @var list<string> */
    private const array RETIRED_NWL_95_FIELDS = [
        'first_name', 'last_name', 'email', 'categories', 'related_party_ref',
        'subscribed_at', 'confirmed_at', 'unsubscribed_at', 'category_states_json',
        'company_id', 'partner_id',
    ];

    /** @var array<int, array{0: string, 1: string}> */
    private const array NWL_95_SECTIONS = [
        10 => ['basic', 'Event & Links'], 20 => ['consent_system', 'Audit & System Information'],
    ];
    /** @var array<string, array{int, int, string}> */
    private const array NWL_95_FIELD_ATTRS = [
        'contact_id' => [10, 0, ''], 'newsletter_status' => [30, 0, 'subscribed'],
        'language_code' => [70, 0, 'en'], 'source' => [80, 0, 'crm_manual'], 'consent_version' => [140, 1, 'v1'],
    ];
    /** @var array<int, array{0: string, 1: string, 2: string, 3: string}> */
    private const array WORKLOAD_OPERATIONAL_MODULES = [
        7   => ['automation_cron', 'crud', 'bi bi-clock-history', 'Scheduled cron task manager'],
        21  => ['mail_smtp', 'crud', 'bi bi-server', 'Outgoing SMTP mail servers configuration'],
        23  => ['mail_queue', 'crud', 'bi bi-envelope-paper', 'Outgoing email dispatch queue and audit'],
        53  => ['mail_servers', 'crud', 'bi bi-hdd-network', 'Mail servers and relay connections'],
        55  => ['user_password_resets', 'log', 'bi bi-shield-lock', 'Password reset token audit registry'],
        65  => ['workflows', 'crud', 'bi bi-diagram-3-fill', 'Automation workflow and trigger engine'],
        270 => ['account_lockouts', 'crud', 'bi bi-shield-slash',
            'User account security lockout registry and incident monitoring'],
    ];

    public function __construct(private PDO $pdo) {}

    /** @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection. */
    public function repairTier(string $prefix, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');

        return $this->reconcileNewsletterPicklists($safePrefix, $existingTables)
            + $this->reconcileNewsletterSectionsAndFields($safePrefix, $existingTables)
            + $this->reconcileOperationalAndContactsFields($safePrefix, $existingTables)
            + $this->reconcileShopAndWorkloadModules($safePrefix, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileNewsletterPicklists(string $prefix, array $existingTables): int
    {
        [$pkTable, $valTable] = [$prefix . 'core_picklist_records', $prefix . 'core_picklist_value_records'];
        if (!isset($existingTables[$pkTable], $existingTables[$valTable])) {
            return 0;
        }
        [$qPk, $qVal] = [SqlIdentifierValidator::quote($pkTable), SqlIdentifierValidator::quote($valTable)];
        $modId = $prefix === AppTier::shop()->prefix() ? 130 : 95;
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $ig = $driver === 'sqlite' ? 'OR IGNORE' : 'IGNORE';

        $repairs = $this->execAffected("DELETE FROM {$qVal} WHERE `picklist_id` = 221")
            + $this->execAffected("DELETE FROM {$qPk} WHERE `id` = 221 AND `name` = 'newsletter_category'")
            + $this->execAffected(
                "DELETE FROM {$qVal} WHERE `picklist_id` = 220 AND `value` IN ('pending_confirmation', 'bounced')"
            );

        $pkCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $pkTable);
        if (isset($pkCols['module_id'], $pkCols['description'])) {
            $stmt = $this->pdo->prepare("UPDATE {$qPk} SET `module_id` = :mid, `description` = :d WHERE `id` = 220");
            $stmt->execute([':mid' => $modId, ':d' => self::CANONICAL_NWL_STATUS_DESC]);
            $repairs += $stmt->rowCount();
        }
        $valCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $valTable);
        if (!isset($valCols['color'], $valCols['icon_class'], $valCols['is_default'], $valCols['sort_order'])) {
            return $repairs;
        }
        $repairs += $this->execAffected(
            "UPDATE {$ig} {$qVal} SET `id` = 22001 "
            . "WHERE `picklist_id` = 220 AND `value` = 'subscribed' AND `id` != 22001"
        ) + $this->execAffected(
            "UPDATE {$ig} {$qVal} SET `id` = 22003 "
            . "WHERE `picklist_id` = 220 AND `value` = 'unsubscribed' AND `id` != 22003"
        ) + $this->execAffected(
            "UPDATE {$qVal} SET `label` = 'Subscribed', `sort_order` = 10, `color` = 'azure', "
            . "`icon_class` = 'bi bi-envelope-plus', `is_default` = 1 "
            . "WHERE `picklist_id` = 220 AND `value` = 'subscribed'"
        ) + $this->execAffected(
            "UPDATE {$qVal} SET `label` = 'Cancelled', `sort_order` = 30, `color` = 'secondary', "
            . "`icon_class` = 'bi bi-slash-circle', `is_default` = 0 "
            . "WHERE `picklist_id` = 220 AND `value` = 'unsubscribed'"
        );

        return $repairs + $this->execAffected(
            "{$verb} {$qVal} (`id`, `picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, "
            . "`is_default`, `is_active`, `created_by`, `owner`) VALUES "
            . "(22002, 220, 'confirmed', 'Confirmed', 20, 'success', 'bi bi-check-circle', 0, 1, 1, 1), "
            . "(22004, 220, 'error', 'Error', 40, 'danger', 'bi bi-exclamation-octagon', 0, 1, 1, 1)"
        );
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileNewsletterSectionsAndFields(string $prefix, array $existingTables): int
    {
        $repairs = 0;
        $secTable = $prefix . 'core_section_records';
        $sCols = isset($existingTables[$secTable]) ? SqlTableSchemaHelper::getTableColumns($this->pdo, $secTable) : [];
        if (isset($sCols['module_id'], $sCols['name'], $sCols['label'])) {
            $qSec = SqlIdentifierValidator::quote($secTable);
            foreach (self::NWL_95_SECTIONS as [$name, $label]) {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$qSec} SET `label` = :l WHERE `module_id` = 95 AND `name` = :n AND `label` != :l2"
                );
                $stmt->execute([':l' => $label, ':n' => $name, ':l2' => $label]);
                $repairs += $stmt->rowCount();
            }
        }

        $fldTable = $prefix . 'core_field_records';
        if (!isset($existingTables[$fldTable])) {
            return $repairs;
        }
        $qFld = SqlIdentifierValidator::quote($fldTable);
        $retiredSql = implode(', ', array_map(static fn(string $k): string => "'{$k}'", self::RETIRED_NWL_95_FIELDS));
        $repairs += $this->execAffected(
            "DELETE FROM {$qFld} WHERE `module_id` = 95 AND `field_key` IN ({$retiredSql})"
        );

        $fCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable);
        if (!isset($fCols['sort_order'], $fCols['is_readonly'], $fCols['default_value'])) {
            return $repairs;
        }
        foreach (self::NWL_95_FIELD_ATTRS as $fieldKey => [$sortOrder, $isReadonly, $defVal]) {
            $defParam = $defVal === '' ? null : $defVal;
            $stmt = $this->pdo->prepare(
                "UPDATE {$qFld} SET `sort_order` = :s, `is_readonly` = :ro, `default_value` = :dv "
                . 'WHERE `module_id` = 95 AND `field_key` = :fk'
            );
            $stmt->execute([':s' => $sortOrder, ':ro' => $isReadonly, ':dv' => $defParam, ':fk' => $fieldKey]);
            $repairs += $stmt->rowCount();
        }
        if (isset($fCols['label'])) {
            $s1 = "UPDATE {$qFld} SET `label` = 'Status' WHERE `module_id` = 95 AND `field_key` = 'newsletter_status'";
            $s2 = "UPDATE {$qFld} SET `label` = 'Event Source' WHERE `module_id` = 95 AND `field_key` = 'source'";
            $repairs += $this->execAffected("{$s1} AND `label` != 'Status'")
                + $this->execAffected("{$s2} AND `label` != 'Event Source'");
        }
        if (isset($fCols['placeholder'])) {
            $ph = 'crm_manual, shop_plugin...';
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `placeholder` = '{$ph}' WHERE `module_id` = 95 AND `field_key` = 'source' "
                . "AND COALESCE(`placeholder`, '') != '{$ph}'"
            );
        }
        if (isset($fCols['validation_rules'])) {
            $vr = '{"max_length":32}';
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `validation_rules` = '{$vr}' WHERE `module_id` = 95 "
                . "AND `field_key` = 'consent_version' AND COALESCE(`validation_rules`, '') != '{$vr}'"
            );
        }
        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileOperationalAndContactsFields(string $prefix, array $existingTables): int
    {
        $fldTable = $prefix . 'core_field_records';
        if (!isset($existingTables[$fldTable])) {
            return 0;
        }
        [$qFld, $fCols, $repairs] = [
            SqlIdentifierValidator::quote($fldTable), SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable), 0,
        ];
        if (isset($fCols['relation_module'])) {
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `relation_module` = 'system_users' WHERE `module_id` IN (95, 105) "
                . "AND `field_key` IN ('owner', 'co_owners', 'created_by') "
                . "AND COALESCE(`relation_module`, '') != 'system_users'"
            );
        }
        if (isset($fCols['is_unique'], $fCols['validation_rules'])) {
            $vr = '{"max_length":191}';
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `is_unique` = 1, `validation_rules` = '{$vr}' WHERE `module_id` = 38 "
                . "AND `field_key` = 'email' AND (`is_unique` != 1 OR COALESCE(`validation_rules`, '') != '{$vr}')"
            );
        }
        if (isset($fCols['label'], $fCols['sort_order'], $fCols['is_system'])) {
            $w20 = "WHERE `module_id` = 20 AND `field_key` =";
            foreach ([
                "UPDATE {$qFld} SET `label` = 'Job Type' {$w20} 'job_type'",
                "UPDATE {$qFld} SET `is_system` = 1, `sort_order` = 20 {$w20} 'owner'",
                "UPDATE {$qFld} SET `sort_order` = 10 {$w20} 'created_at'",
                "UPDATE {$qFld} SET `label` = 'Special Access' {$w20} 'special_access'",
            ] as $qSql) {
                $repairs += $this->execAffected($qSql);
            }
        }
        return $repairs + $this->seedMissingShopNewsletterFields($prefix, $fldTable, $fCols);
    }

    /** @param array<string, mixed> $fCols */
    private function seedMissingShopNewsletterFields(string $prefix, string $fldTable, array $fCols): int
    {
        $isShop = $prefix === AppTier::shop()->prefix();
        $isPanel = $prefix === AppTier::panel()->prefix();
        if ((!$isShop && !$isPanel)
            || !isset($fCols['column_expression'], $fCols['uitype_id'], $fCols['sort_order'], $fCols['default_value'])
        ) {
            return 0;
        }
        $qFld = SqlIdentifierValidator::quote($fldTable);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
        $hasSec = isset($fCols['section_id']);
        $repairs = 0;

        if (isset($fCols['picklist_id'])) {
            $secCol1 = $hasSec ? ', `section_id`' : '';
            $secVal1 = $hasSec ? ', 130001' : '';
            $repairs += $this->execAffected(
                "{$verb} {$qFld} (`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, "
                . '`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `is_readonly`, '
                . "`sort_order`{$secCol1}, `picklist_id`, `default_value`, `special_access`, `created_by`, `owner`) "
                . "VALUES (130, 'requested_action', 'snwl.requested_action', 'Requested Action', 6001, "
                . "1, 1, 0, 0, 0, 1, 60{$secVal1}, 952, 'subscribe', 1, 1, 1)"
            );
        }
        if (!$isShop) {
            return $repairs;
        }
        $secCol2 = $hasSec ? ', `section_id`' : '';
        $secVal2 = $hasSec ? ', 130002' : '';

        return $repairs + $this->execAffected(
            "{$verb} {$qFld} (`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, "
            . '`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `is_readonly`, '
            . "`sort_order`{$secCol2}, `default_value`, `special_access`, `created_by`, `owner`) VALUES "
            . "(130, 'shared_with', 'snwl.shared_with', 'Shared With', 7009, "
            . "0, 1, 0, 0, 0, 0, 925{$secVal2}, NULL, 1, 1, 1), "
            . "(130, 'is_shared', 'snwl.is_shared', 'Shared', 5001, "
            . "1, 1, 0, 0, 1, 0, 955{$secVal2}, '1', 1, 1, 1)"
        );
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileShopAndWorkloadModules(string $prefix, array $existingTables): int
    {
        [$repairs, $modTable] = [0, $prefix . 'core_module_records'];
        [$isShop, $isPanel, $isCrm] = [
            $prefix === AppTier::shop()->prefix(),
            $prefix === AppTier::panel()->prefix(),
            $prefix === AppTier::crm()->prefix(),
        ];
        if (isset($existingTables[$modTable])) {
            [$mCols, $qMod] = [
                SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable), SqlIdentifierValidator::quote($modTable),
            ];
            $shopNwlTbl = AppTier::shop()->moduleTable('newsletter');
            if (($isShop || $isPanel)
                && isset($mCols['type'], $mCols['api_endpoint'], $mCols['table_name'], $mCols['version'])
            ) {
                $repairs += $this->execAffected(
                    "UPDATE {$qMod} SET `type` = 'crud', `version` = '2.0.0', "
                    . "`api_endpoint` = '/api/v1/engine/shop_newsletter/list', `table_name` = '{$shopNwlTbl}', "
                    . "`table_alias` = 'snwl', `has_list` = 0, `has_grid` = 0, `description` = 'Storefront newsletter "
                    . "consent event ledger scoped per user owner and DOI tokens' "
                    . "WHERE `id` = 130 AND `name` = 'shop_newsletter' AND `type` != 'crud'"
                );
            }
            if ($isCrm && isset($mCols['description'], $mCols['version'])) {
                $stmt = $this->pdo->prepare(
                    "UPDATE {$qMod} SET `description` = :d, `version` = '1.0.0' WHERE `id` = 95 "
                    . "AND `name` = 'newsletter' AND (COALESCE(`description`, '') != :d2 "
                    . "OR COALESCE(`version`, '') != '1.0.0')"
                );
                $stmt->execute([':d' => self::CANONICAL_CRM_NWL_DESC, ':d2' => self::CANONICAL_CRM_NWL_DESC]);
                $repairs += $stmt->rowCount();
            }
            if (!$isPanel && isset($mCols['type'], $mCols['icon_class'], $mCols['description'])) {
                $repairs += $this->reconcileWorkloadOperationalModules($prefix, $qMod, $mCols);
            }
        }
        $lwTable = $prefix . 'core_layout_widgets';
        $lwCols = ($isShop && isset($existingTables[$lwTable]))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $lwTable) : [];
        if (isset($lwCols['widget_key'], $lwCols['params_json'])) {
            $qLw = SqlIdentifierValidator::quote($lwTable);
            $stmt = $this->pdo->prepare(
                "UPDATE {$qLw} SET `params_json` = :np "
                . "WHERE `widget_key` = 'ui_shop_newsletter_widget' AND `params_json` = :op"
            );
            $stmt->execute([':np' => self::CANONICAL_SHOP_NWL_PARAMS, ':op' => self::LEGACY_SHOP_NWL_PARAMS]);
            $repairs += $stmt->rowCount();
        }
        return $repairs;
    }

    /** @param array<string, mixed> $mCols */
    private function reconcileWorkloadOperationalModules(string $prefix, string $qMod, array $mCols): int
    {
        $repairs = 0;
        $isShop = $prefix === AppTier::shop()->prefix();
        $isHelpdesk = $prefix === AppTier::helpdesk()->prefix();
        $stmt = $this->pdo->prepare(
            "UPDATE {$qMod} SET `type` = :t, `icon_class` = :ic, `description` = :d "
            . 'WHERE `id` = :id AND `name` = :n '
            . "AND (`type` != :t2 OR COALESCE(`icon_class`, '') != :ic2 OR COALESCE(`description`, '') != :d2)"
        );
        $ops = self::WORKLOAD_OPERATIONAL_MODULES;
        $ops[45] = $isHelpdesk
            ? ['logs_api', 'crud', 'bi bi-journal-code', 'API requests and responses execution logs']
            : ['logs_api', 'log', 'bi bi-activity', 'REST/HTMX API requests performance registry'];
        if ($isShop) {
            $ops[20] = ['automation_queue', 'crud', 'bi bi-stack', 'Background task processing queue monitor'];
        } else {
            $repairs += $this->execAffected(
                "UPDATE {$qMod} SET `description` = NULL "
                . "WHERE `id` = 20 AND `name` = 'automation_queue' AND `description` IS NOT NULL"
            );
        }
        foreach ($ops as $id => [$name, $type, $icon, $desc]) {
            $stmt->execute([
                ':t' => $type, ':ic' => $icon, ':d' => $desc, ':id' => $id, ':n' => $name,
                ':t2' => $type, ':ic2' => $icon, ':d2' => $desc,
            ]);
            $repairs += $stmt->rowCount();
        }
        if (isset($mCols['version'])) {
            $repairs += $this->execAffected(
                "UPDATE {$qMod} SET `version` = '1.1.0' "
                . "WHERE `id` = 270 AND `name` = 'account_lockouts' AND COALESCE(`version`, '') != '1.1.0'"
            );
        }
        if (isset($mCols['is_configuration'])) {
            $cfgResetNames = $isShop
                ? "'mail_reputation', 'mail_reputation_events', 'users'"
                : "'mail_reputation', 'mail_reputation_events'";
            $repairs += $this->execAffected(
                "UPDATE {$qMod} SET `is_configuration` = 0 "
                . "WHERE `name` IN ({$cfgResetNames}) AND `is_configuration` != 0"
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    public static function pruneLogModuleOwnershipFields(PDO $pdo, string $projectRoot, array $existingTables): void
    {
        $self = new self($pdo);
        foreach (TierRegistry::workloadPrefixes($projectRoot) as $pfx) {
            [$modTbl, $fldTbl] = [$pfx . 'core_module_records', $pfx . 'core_field_records'];
            if (isset($existingTables[$modTbl], $existingTables[$fldTbl])) {
                $self->execAffected(
                    "DELETE FROM `{$fldTbl}` WHERE `module_id` = 45 "
                    . "AND `field_key` IN ('owner', 'co_owners', 'shared_with', 'created_by', 'is_shared') "
                    . "AND EXISTS (SELECT 1 FROM `{$modTbl}` m WHERE m.`id` = 45 AND m.`type` = 'log')"
                );
            }
        }
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('[MetadataNewsletterAndOperationalReconciler] SQL error: ' . $e->getMessage());
            return 0;
        }
    }
}
