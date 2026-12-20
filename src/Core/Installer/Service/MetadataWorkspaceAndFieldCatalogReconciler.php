<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Reconciles retired `#33` record-widget physical core tables/grants, 3-column 360° / Bento Tabler view templates,
 * and declarative polymorphic/tax field metadata (`#84 calendar`, `#67 emails`, `#39 companies`) on upgrades.
 */
final readonly class MetadataWorkspaceAndFieldCatalogReconciler
{
    /** @var list<string> Retired internal core tables ordered child-first for FK-safe drops. */
    private const array RETIRED_CORE_TABLE_SUFFIXES = [
        'core_relation_record_widget_records',
        'core_record_widget_records',
        'core_relations_records',
    ];

    private const string DETAIL_LAYOUT_OLD =
        '{"zones":["breadcrumbs","record_header","record_sections","extension_tabs","record_widgets"]}';
    private const string DETAIL_LAYOUT_NEW =
        '{"zones":["breadcrumbs","left_profile","center_stream","right_relations"]}';
    private const string DETAIL_NAME_NEW = 'Universal 360° Zoned Record Detail';
    private const string DETAIL_DESC_NEW =
        'Universal 3-column and 2-column zoned 360° record detail workspace with dynamic '
        . 'relation blocks, communication stream, and inline field quick-edit.';
    private const string DETAIL_HTML_NEW =
        '<div class="row g-3"><div class="col-lg-3">{{ zone.left_profile }}</div>'
        . '<div class="col-lg-6">{{ zone.center_stream }}</div>'
        . '<div class="col-lg-3">{{ zone.right_relations }}</div></div>';

    private const string DASH_LAYOUT_OLD = '{"zones":["breadcrumbs","dashboard_tabs","dashboard_widgets"]}';
    private const string DASH_LAYOUT_NEW =
        '{"zones":["breadcrumbs","dashboard_kpi_ribbon","dashboard_tabs","dashboard_bento"]}';
    private const string DASH_NAME_NEW = 'Zoned Bento Analytics Dashboard';
    private const string DASH_DESC_NEW =
        'Zoned Bento CSS Grid analytics dashboard supporting KPI ribbons, charts, lists, and maps.';
    private const string DASH_HTML_NEW =
        '<div class="tpl-zone tpl-zone--dashboard-header">{{ zone.breadcrumbs }}</div>'
        . '<div class="tpl-zone tpl-zone--bento">{{ zone.dashboard_widgets }}</div>';

    /** @var array<string, string> */
    private const array CALENDAR_POLYMORPHIC_TARGETS = [
        'related_party_ref' => '["companies","partners","suppliers"]',
        'process_ref'       => '["opportunities","contracts","projects","campaigns"]',
        'subprocess_ref'    => '["tickets","quotes","orders","invoices","project_stages","project_tasks"]',
    ];

    /** @var array<string, string> */
    private const array EMAIL_LEGACY_FK_LABELS = [
        'contact_id' => 'Contact (FK)',
        'company_id' => 'Company (FK)',
        'ticket_id'  => 'Ticket (FK)',
    ];

    public function __construct(private PDO $pdo, private ?string $projectRoot = null) {}

    /** @param array<string, bool> $existingTables Lower-cased live tables visible to the active connection. */
    public function repairTier(string $prefix, array $existingTables, ?array &$preservedTables = null): int
    {
        $safePrefix = SqlIdentifierValidator::assertIdentifier($prefix, 'table_prefix');

        return $this->dropRetiredCoreWidgetTables($safePrefix, $existingTables, $preservedTables)
            + $this->reconcileWorkspaceViewTemplates($safePrefix, $existingTables)
            + $this->reconcilePolymorphicAndTaxFields($safePrefix, $existingTables);
    }

    /**
     * @param array<string, bool> $existingTables
     * @param list<string>|null   $preservedTables
     */
    private function dropRetiredCoreWidgetTables(
        string $prefix,
        array $existingTables,
        ?array &$preservedTables = null
    ): int
    {
        if ($this->pdo->inTransaction()) {
            return 0;
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $dbName = $driver === 'mysql' ? $this->resolveCurrentMysqlDatabase() : null;
        $tierUsers = $dbName !== null ? $this->resolveTierDatabaseUsers($prefix) : [];
        $dropped = 0;
        $revokedAny = false;

        $suffixes = self::RETIRED_CORE_TABLE_SUFFIXES;
        foreach ($suffixes as $idx => $suffix) {
            $table = $prefix . $suffix;
            if (!isset($existingTables[$table])) {
                continue;
            }
            if (!$this->isTableSafeToDrop($table)) {
                $this->recordPreservedTail($prefix, array_slice($suffixes, $idx), $existingTables, $preservedTables);
                break;
            }
            $outcome = $this->dropVerifiedEmptyRetiredTable($table, $dbName, $tierUsers);
            $dropped += $outcome[0];
            $revokedAny = $revokedAny || $outcome[1];
        }
        if ($revokedAny) {
            $this->execQuietly('FLUSH PRIVILEGES');
        }

        return $dropped;
    }

    /**
     * @param list<string>        $remainingSuffixes
     * @param array<string, bool> $existingTables
     * @param list<string>|null   $preservedTables
     */
    private function recordPreservedTail(
        string $prefix,
        array $remainingSuffixes,
        array $existingTables,
        ?array &$preservedTables,
    ): void {
        if ($preservedTables === null) {
            return;
        }
        foreach ($remainingSuffixes as $remSuffix) {
            $remTable = $prefix . $remSuffix;
            if (isset($existingTables[$remTable])) {
                $preservedTables[] = $remTable;
            }
        }
    }

    /**
     * @param list<string> $tierUsers
     * @return array{0: int, 1: bool}
     */
    private function dropVerifiedEmptyRetiredTable(
        string $table,
        ?string $dbName,
        array $tierUsers,
    ): array {
        $revoked = $dbName !== null && $this->revokeTableGrants($dbName, $table, $tierUsers);
        $qTable = SqlIdentifierValidator::quote($table);
        try {
            $this->pdo->exec("DROP TABLE IF EXISTS {$qTable}");

            return [1, $revoked];
        } catch (PDOException $e) {
            error_log('[MetadataWorkspaceAndFieldCatalogReconciler] Drop skipped: ' . $e->getMessage());

            return [0, $revoked];
        }
    }

    /** Returns true only when the retired table is verified empty; logs operator warning otherwise. */
    private function isTableSafeToDrop(string $table): bool
    {
        $qTable = SqlIdentifierValidator::quote($table);
        $safe = false;
        try {
            $probe = $this->pdo->query("SELECT 1 FROM {$qTable} LIMIT 1");
            if ($probe === false) {
                error_log(
                    "[MetadataWorkspaceAndFieldCatalogReconciler] Preserved {$table}: "
                    . 'unable to inspect row presence.'
                );
            } elseif ($probe->fetchColumn() !== false) {
                $countStmt = $this->pdo->query("SELECT COUNT(*) FROM {$qTable}");
                $rows = $countStmt !== false ? (int) $countStmt->fetchColumn() : -1;
                $label = $rows >= 0 ? (string) $rows : 'unknown';
                error_log(
                    "[MetadataWorkspaceAndFieldCatalogReconciler] WARNING: Preserved non-empty retired #33 table "
                    . "`{$table}` ({$label} row(s)); operator review or backup export required before removal."
                );
            } else {
                $safe = true;
            }
        } catch (PDOException $e) {
            error_log(
                "[MetadataWorkspaceAndFieldCatalogReconciler] Preserved {$table}: "
                . 'row check failed (' . $e->getMessage() . ').'
            );
        }

        return $safe;
    }

    /** @return list<string> */
    private function resolveTierDatabaseUsers(string $prefix): array
    {
        $desc = TierRegistry::findByPrefix($prefix, $this->projectRoot);
        $defaultUser = $desc !== null ? 'usr_' . $desc->name : '';
        $users = ($defaultUser !== '' && SqlIdentifierValidator::isValid($defaultUser)) ? [$defaultUser] : [];
        $resolver = new TierDatabaseCredentialConfigResolver($this->projectRoot);
        foreach ($resolver->resolveTierConfigs([], $resolver->loadExistingDatabaseConfig()) as $cfg) {
            if (in_array($prefix, $cfg['prefixes'], true) && SqlIdentifierValidator::isValid($cfg['user'])) {
                $users[] = $cfg['user'];
            }
        }

        return array_values(array_unique($users));
    }

    /** @param list<string> $users */
    private function revokeTableGrants(string $dbName, string $tableName, array $users): bool
    {
        [$qDb, $qTbl] = [SqlIdentifierValidator::quote($dbName), SqlIdentifierValidator::quote($tableName)];
        $privs = TierDatabasePrivilegeProvisioner::CONTROL_PLANE_PRIVILEGES;
        $revoked = false;
        foreach ($users as $user) {
            foreach (['%', 'localhost', '127.0.0.1'] as $host) {
                try {
                    $this->pdo->exec("REVOKE {$privs} ON {$qDb}.{$qTbl} FROM '{$user}'@'{$host}'");
                    $revoked = true;
                } catch (PDOException $e) {
                    if (!str_contains($e->getMessage(), '1141') && !str_contains($e->getMessage(), 'no such grant')) {
                        error_log('[MetadataWorkspaceAndFieldCatalogReconciler] Revoke notice: ' . $e->getMessage());
                    }
                }
            }
        }

        return $revoked;
    }

    private function resolveCurrentMysqlDatabase(): ?string
    {
        try {
            $stmt = $this->pdo->query('SELECT DATABASE()');
            $raw = $stmt !== false ? $stmt->fetchColumn() : false;
            $name = is_string($raw) ? trim($raw) : '';

            return $name !== '' && SqlIdentifierValidator::isValid($name) ? $name : null;
        } catch (PDOException $e) {
            error_log('[MetadataWorkspaceAndFieldCatalogReconciler] Database lookup skipped: ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, bool> $existingTables */
    private function reconcileWorkspaceViewTemplates(string $prefix, array $existingTables): int
    {
        $tplTable = $prefix . 'core_view_template_records';
        $desc = TierRegistry::findByPrefix($prefix, $this->projectRoot);
        $isShop = $prefix === AppTier::shop()->prefix() || ($desc !== null && $desc->hasCapability('storefront'));
        if ($isShop || !isset($existingTables[$tplTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tplTable);
        if (!isset($cols['code'], $cols['name'], $cols['layout_mode'], $cols['widgets_enabled'],
            $cols['wysiwyg_html'], $cols['layout_json'], $cols['description'])
        ) {
            return 0;
        }
        $qTpl = SqlIdentifierValidator::quote($tplTable);
        $repairs = 0;
        try {
            $s1 = $this->pdo->prepare(
                "UPDATE {$qTpl} SET `name` = :n, `layout_mode` = 'full_width', `widgets_enabled` = 0, "
                . '`wysiwyg_html` = :html, `layout_json` = :lj_new, `description` = :d '
                . "WHERE `code` = 'universal_record_detail' AND `layout_json` = :lj_old"
            );
            $s1->execute([
                ':n' => self::DETAIL_NAME_NEW, ':html' => self::DETAIL_HTML_NEW, ':lj_new' => self::DETAIL_LAYOUT_NEW,
                ':d' => self::DETAIL_DESC_NEW, ':lj_old' => self::DETAIL_LAYOUT_OLD,
            ]);
            $repairs += $s1->rowCount();

            $s2 = $this->pdo->prepare(
                "UPDATE {$qTpl} SET `name` = :n, `wysiwyg_html` = :html, `layout_json` = :lj_new, `description` = :d "
                . "WHERE `code` = 'universal_dashboard_grid' AND `layout_json` = :lj_old"
            );
            $s2->execute([
                ':n' => self::DASH_NAME_NEW, ':html' => self::DASH_HTML_NEW, ':lj_new' => self::DASH_LAYOUT_NEW,
                ':d' => self::DASH_DESC_NEW, ':lj_old' => self::DASH_LAYOUT_OLD,
            ]);
            $repairs += $s2->rowCount();
        } catch (PDOException $e) {
            error_log('[MetadataWorkspaceAndFieldCatalogReconciler] View template error: ' . $e->getMessage());
        }

        return $repairs;
    }

    /** @param array<string, bool> $existingTables */
    private function reconcilePolymorphicAndTaxFields(string $prefix, array $existingTables): int
    {
        $fldTable = $prefix . 'core_field_records';
        if (!isset($existingTables[$fldTable])) {
            return 0;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $fldTable);
        if (!isset($cols['module_id'], $cols['field_key'])) {
            return 0;
        }
        $qFld = SqlIdentifierValidator::quote($fldTable);
        $repairs = $this->execAffected(
            "DELETE FROM {$qFld} WHERE `module_id` = 84 AND `field_key` = 'organizations'"
        );

        if (isset($cols['hidden_views'], $cols['relation_module'])) {
            $calStmt = $this->pdo->prepare(
                "UPDATE {$qFld} SET `hidden_views` = 'create,edit,detail', `relation_module` = :rm "
                . 'WHERE `module_id` = 84 AND `field_key` = :fk AND `hidden_views` IS NULL'
            );
            foreach (self::CALENDAR_POLYMORPHIC_TARGETS as $fk => $rm) {
                $calStmt->execute([':rm' => $rm, ':fk' => $fk]);
                $repairs += $calStmt->rowCount();
            }
        }
        if (isset($cols['hidden_views'], $cols['label'])) {
            $emlStmt = $this->pdo->prepare(
                "UPDATE {$qFld} SET `label` = :lbl, `hidden_views` = 'list,create,edit,detail' "
                . 'WHERE `module_id` = 67 AND `field_key` = :fk AND `hidden_views` IS NULL'
            );
            foreach (self::EMAIL_LEGACY_FK_LABELS as $fk => $lbl) {
                $emlStmt->execute([':lbl' => $lbl, ':fk' => $fk]);
                $repairs += $emlStmt->rowCount();
            }
        }
        if (isset($cols['validation_rules'], $cols['placeholder'])) {
            $repairs += $this->execAffected(
                "UPDATE {$qFld} SET `validation_rules` = '{\"format\":\"tax_id\"}', `placeholder` = 'PL5261040828' "
                . "WHERE `module_id` = 39 AND `field_key` = 'tax_identifier' AND `validation_rules` IS NULL"
            );
        }

        return $repairs;
    }

    private function execAffected(string $sql): int
    {
        try {
            return (int) ($this->pdo->exec($sql) ?: 0);
        } catch (PDOException $e) {
            error_log('[MetadataWorkspaceAndFieldCatalogReconciler] SQL error: ' . $e->getMessage());

            return 0;
        }
    }

    private function execQuietly(string $sql): void
    {
        try {
            $this->pdo->exec($sql);
        } catch (PDOException $e) {
            error_log('[MetadataWorkspaceAndFieldCatalogReconciler] Flush notice: ' . $e->getMessage());
        }
    }
}
