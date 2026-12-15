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
 * Reconciles CRM `#95 Newsletter` subscriber identity fields (`first_name`, `last_name`, `email`),
 * Contacts (`#38`) field validation rules, and the single default `all` system filter (`#286`)
 * across Panel (`p_`) and CRM (`c_`) catalog tables so upgraded instances match fresh installs 1:1.
 */
final readonly class MetadataCrmNewsletterCatalogReconciler
{
    private const string CANONICAL_ALL_FILTER_VISIBLE_FIELDS =
        '["first_name","last_name","email","newsletter_status",'
        . '"ip_address","created_at","campaign_public_name","source"]';

    /** @var list<string> */
    private const array RETIRED_NWL_95_FIELDS = [
        'categories', 'related_party_ref', 'subscribed_at', 'confirmed_at',
        'unsubscribed_at', 'category_states_json', 'company_id', 'partner_id',
    ];

    /** @var list<string> */
    private const array RETIRED_NWL_95_SYSTEM_FILTERS = [
        'subscribed', 'pending_confirmation', 'unsubscribed', 'confirmed', 'errors',
    ];

    /** @var array<int, array{0: string, 1: string}> */
    private const array NWL_95_SECTIONS = [
        10 => ['basic', 'Event & Links'], 20 => ['consent_system', 'Audit & System Information'],
    ];

    /** @var array<string, array{int, int, string}> */
    private const array NWL_95_FIELD_ATTRS = [
        'contact_id'        => [10, 0, ''],
        'first_name'        => [12, 0, ''],
        'last_name'         => [14, 0, ''],
        'email'             => [16, 0, ''],
        'newsletter_status' => [30, 0, 'subscribed'],
        'language_code'     => [70, 0, 'en'],
        'source'            => [80, 0, 'crm_manual'],
        'consent_version'   => [140, 1, '2026.1'],
    ];

    /** @var list<array{0: string, 1: string, 2: string, 3: int, 4: int, 5: string}> */
    private const array NWL_95_IDENTITY_FIELDS = [
        ['first_name', 'nwl.first_name', 'First Name', 1001, 12, '{"max_length":64}'],
        ['last_name', 'nwl.last_name', 'Last Name', 1001, 14, '{"max_length":64}'],
        ['email', 'nwl.email', 'Email', 1003, 16, '{"max_length":191}'],
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /** @param array<string, bool> $existingTables */
    public function repairTier(string $prefix, array $existingTables): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');

        return $this->reconcileSectionsAndFields($safePrefix, $existingTables)
            + $this->reconcileSystemFilters($safePrefix, $existingTables);
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileSectionsAndFields(string $prefix, array $existingTables): int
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
        $repairs += $this->seedAndAlignIdentityFields($prefix, $qFld, $fCols);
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
            $repairs += $this->alignValidationRules($qFld);
        }
        if (isset($fCols['is_global_search'])) {
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `is_global_search` = 1 WHERE `module_id` = 95 "
                . "AND `field_key` IN ("
                . "'first_name', 'last_name', 'email', 'campaign_public_name', 'source', 'event_uuid') "
                . 'AND COALESCE(`is_global_search`, 0) != 1'
            );
        }

        return $repairs;
    }

    /** @param array<string, mixed> $fCols */
    private function seedAndAlignIdentityFields(string $prefix, string $qFld, array $fCols): int
    {
        $isCrmOrPanel = $prefix === AppTier::crm()->prefix() || $prefix === AppTier::panel()->prefix();
        if (!$isCrmOrPanel) {
            return 0;
        }
        $repairs = 0;
        if (isset($fCols['column_expression'], $fCols['uitype_id'], $fCols['is_sortable'], $fCols['is_filterable'])) {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
            $secCol = isset($fCols['section_id']) ? ', `section_id`' : '';
            $secVal = isset($fCols['section_id']) ? ', 9501' : '';
            foreach (self::NWL_95_IDENTITY_FIELDS as [$fk, $colExpr, $lbl, $ui, $sort, $vr]) {
                $repairs += $this->execAffected(
                    "{$verb} {$qFld} (`module_id`, `field_key`, `column_expression`, `label`, `uitype_id`, "
                    . '`is_sortable`, `is_filterable`, `is_mandatory`, `is_unique`, `is_system`, `is_readonly`, '
                    . "`sort_order`{$secCol}, `validation_rules`, `special_access`, `created_by`, `owner`) "
                    . "VALUES (95, '{$fk}', '{$colExpr}', '{$lbl}', {$ui}, 1, 1, 0, 0, 0, 0, {$sort}{$secVal}, "
                    . "'{$vr}', 1, 1, 1)"
                );
                $repairs += $this->execAffected(
                    "UPDATE {$qFld} SET `column_expression` = '{$colExpr}', `label` = '{$lbl}', `uitype_id` = {$ui} "
                    . "WHERE `module_id` = 95 AND `field_key` = '{$fk}' "
                    . "AND (COALESCE(`column_expression`, '') != '{$colExpr}' OR COALESCE(`uitype_id`, 0) != {$ui})"
                );
            }
        }
        if (isset($fCols['is_unique'])) {
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `is_unique` = 0 WHERE `module_id` = 95 "
                . "AND `field_key` IN ('first_name', 'last_name', 'email') AND COALESCE(`is_unique`, 0) != 0"
            );
        }

        return $repairs;
    }

    private function alignValidationRules(string $qFld): int
    {
        $rules = [
            [95, 'consent_version', '{"max_length":32}'],
            [95, 'first_name', '{"max_length":64}'],
            [95, 'last_name', '{"max_length":64}'],
            [95, 'email', '{"max_length":191}'],
            [38, 'first_name', '{"max_length":64}'],
            [38, 'last_name', '{"max_length":64}'],
        ];
        $repairs = 0;
        foreach ($rules as [$modId, $fk, $vr]) {
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `validation_rules` = '{$vr}' WHERE `module_id` = {$modId} "
                . "AND `field_key` = '{$fk}' AND COALESCE(`validation_rules`, '') != '{$vr}'"
            );
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileSystemFilters(string $prefix, array $existingTables): int
    {
        $fltTable = $prefix . 'core_filter_records';
        if (!isset($existingTables[$fltTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fltTable);
        if (!isset($cols['module_id'], $cols['name'], $cols['is_system'], $cols['visible_fields'])) {
            return 0;
        }
        $qFlt = SqlIdentifierValidator::quote($fltTable);
        $retiredList = implode(
            ', ',
            array_map(static fn(string $n): string => "'{$n}'", self::RETIRED_NWL_95_SYSTEM_FILTERS)
        );
        $repairs = $this->execAffected(
            "DELETE FROM {$qFlt} WHERE `module_id` = 95 AND `is_system` = 1 AND `name` IN ({$retiredList})"
        );
        $vis = self::CANONICAL_ALL_FILTER_VISIBLE_FIELDS;
        $stmt = $this->pdo->prepare(
            "UPDATE {$qFlt} SET `label` = 'All Events', `visible_fields` = :vis, "
            . "`default_sort` = 'occurred_at', `default_order` = 'DESC', `is_default` = 1, `conditions` = NULL "
            . "WHERE `module_id` = 95 AND `is_system` = 1 AND `name` = 'all' "
            . "AND (COALESCE(`label`, '') != 'All Events' OR COALESCE(`visible_fields`, '') != :vis2 "
            . "OR COALESCE(`default_sort`, '') != 'occurred_at' OR `conditions` IS NOT NULL)"
        );
        $stmt->execute([':vis' => $vis, ':vis2' => $vis]);

        return $repairs + $stmt->rowCount();
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('[MetadataCrmNewsletterCatalogReconciler] SQL error: ' . $e->getMessage());
            return 0;
        }
    }
}
