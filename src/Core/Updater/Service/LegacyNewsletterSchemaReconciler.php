<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;

/**
 * Reconciles physical DDL transitions introduced by the append-only Newsletter Event Ledger
 * and Campaigns architecture (`ADR-0041`) during `v{A} -> v{B}` in-place upgrades:
 * - Backfills legacy `c_mod_newsletter_records` subscriber columns into `raw_contact_payload_json`
 *   before dropping obsolete columns, indexes, and foreign keys, and adds `fk_c_newsletter_campaign`.
 * - Migrates legacy `s_mod_newsletter_subscriptions` / `s_mod_newsletter_consent_logs` rows into
 *   `s_mod_newsletter_records`, drops obsolete token columns/FKs on `s_mod_newsletter_tokens`,
 *   drops retired Shop newsletter tables, and revokes their `usr_shop` DML grants.
 * - Drops redundant `idx_contacts_email` on `c_mod_contacts_records` when `uk_contacts_email` is present.
 */
final readonly class LegacyNewsletterSchemaReconciler
{
    private const string LOG_PREFIX = '[LegacyNewsletterSchemaReconciler] ';

    /** @var list<string> */
    private const array CRM_LEGACY_COLUMNS = [
        'categories', 'related_party_ref', 'company_id', 'partner_id',
        'category_states_json', 'subscribed_at', 'confirmed_at', 'unsubscribed_at',
    ];
    /** @var list<string> */
    private const array CRM_LEGACY_INDEXES = [
        'uk_c_newsletter_email', 'idx_c_newsletter_company', 'idx_c_newsletter_contact',
        'idx_c_newsletter_created_by', 'idx_c_newsletter_owner_access', 'idx_c_newsletter_partner',
        'idx_c_newsletter_related_party', 'idx_c_newsletter_status_access_created',
    ];
    public function __construct(private PDO $pdo, private SchemaDriverIntrospector $introspector) {}

    /**
     * @param array<string, bool> $liveTables
     */
    public function reconcile(array $liveTables, string $driver): int
    {
        if ($driver === 'sqlite' || $liveTables === []) {
            return 0;
        }
        $changes = $this->reconcileCrmContactsRedundantEmailIndex($liveTables, $driver)
            + $this->reconcileCrmNewsletterTable($liveTables, $driver)
            + $this->reconcileShopNewsletterTables($liveTables, $driver);

        if ($changes > 0) {
            $this->introspector->resetCache();
            SqlTableSchemaHelper::resetCache();
        }

        return $changes;
    }

    /** @param array<string, bool> $liveTables */
    private function reconcileCrmContactsRedundantEmailIndex(array $liveTables, string $driver): int
    {
        $contactsTable = AppTier::crm()->moduleTable('contacts');
        if (!isset($liveTables[$contactsTable])) {
            return 0;
        }
        $indexes = $this->introspector->fetchLiveIndexes($contactsTable, $driver);
        if (!isset($indexes['uk_contacts_email'], $indexes['idx_contacts_email'])) {
            return 0;
        }
        $qTbl = SqlIdentifierValidator::quote($contactsTable);

        return $this->execSafe("ALTER TABLE {$qTbl} DROP INDEX `idx_contacts_email`") ? 1 : 0;
    }

    /** @param array<string, bool> $liveTables */
    private function reconcileCrmNewsletterTable(array $liveTables, string $driver): int
    {
        $nwlTable = AppTier::crm()->moduleTable('newsletter');
        if (!isset($liveTables[$nwlTable])) {
            return 0;
        }
        $qTbl = SqlIdentifierValidator::quote($nwlTable);
        $ddl = $this->fetchCreateTableDdl($nwlTable);
        $changes = $this->dropNamedForeignKeys($qTbl, $ddl, ['fk_c_newsletter_company', 'fk_c_newsletter_partner']);

        $liveCols = $this->introspector->fetchLiveColumns($nwlTable, $driver);
        $backfillOk = $this->backfillCrmNewsletterSubscriberIdentity($qTbl, $liveCols, $liveTables)
            && $this->backfillCrmNewsletterLegacyConsentAndPayload($qTbl, $liveCols);

        $changes += $this->dropNamedIndexes($nwlTable, $qTbl, $driver, self::CRM_LEGACY_INDEXES);
        if ($backfillOk) {
            $changes += $this->dropNamedColumns($qTbl, $liveCols, self::CRM_LEGACY_COLUMNS);
        } else {
            error_log(self::LOG_PREFIX . 'Preserving CRM legacy newsletter columns because backfill failed.');
        }

        $campaignsTable = AppTier::crm()->moduleTable('campaigns');
        $refreshedDdl = $changes > 0 ? $this->fetchCreateTableDdl($nwlTable) : $ddl;
        if (isset($liveTables[$campaignsTable]) && !str_contains($refreshedDdl, '`fk_c_newsletter_campaign`')) {
            $qCamp = SqlIdentifierValidator::quote($campaignsTable);
            $changes += $this->execSafe(
                "ALTER TABLE {$qTbl} ADD CONSTRAINT `fk_c_newsletter_campaign` "
                . "FOREIGN KEY (`campaign_id`) REFERENCES {$qCamp} (`id`) ON DELETE SET NULL"
            ) ? 1 : 0;
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $liveCols
     * @param array<string, bool>  $liveTables
     */
    private function backfillCrmNewsletterSubscriberIdentity(string $qTbl, array $liveCols, array $liveTables): bool
    {
        if (!isset($liveCols['email'], $liveCols['first_name'], $liveCols['last_name'])) {
            return true;
        }
        $ok = true;
        if (isset($liveCols['raw_contact_payload_json'])) {
            $ok = $this->execSafe(
                "UPDATE {$qTbl} SET `raw_contact_payload_json` = JSON_OBJECT("
                . "'email', `email`, 'first_name', COALESCE(`first_name`, ''), 'last_name', `last_name`"
                . ') WHERE `raw_contact_payload_json` IS NULL AND `email` IS NOT NULL AND `email` != \'\''
            );
            $rawEmailExpr = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`raw_contact_payload_json`, '$.email')), 'null')";
            $rawFirstExpr = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`raw_contact_payload_json`, '$.first_name')), 'null')";
            $rawLastExpr = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(`raw_contact_payload_json`, '$.last_name')), 'null')";
            $ok = $this->execSafe(
                "UPDATE {$qTbl} SET "
                . "`email` = NULLIF(LOWER(TRIM(COALESCE({$rawEmailExpr}, ''))), ''), "
                . "`first_name` = SUBSTRING(TRIM(COALESCE(NULLIF(`first_name`, ''), {$rawFirstExpr}, '')), 1, 64), "
                . "`last_name` = NULLIF(SUBSTRING(TRIM(COALESCE(`last_name`, {$rawLastExpr}, '')), 1, 64), '') "
                . "WHERE (`email` IS NULL OR `email` = '') AND `raw_contact_payload_json` IS NOT NULL"
            ) && $ok;
        }
        $contactsTable = AppTier::crm()->moduleTable('contacts');
        if (isset($liveTables[$contactsTable], $liveCols['contact_id'])) {
            $qCnt = SqlIdentifierValidator::quote($contactsTable);
            $ok = $this->execSafe(
                "UPDATE {$qTbl} nwl INNER JOIN {$qCnt} cnt ON cnt.`id` = nwl.`contact_id` SET "
                . "nwl.`email` = COALESCE(NULLIF(nwl.`email`, ''), NULLIF(LOWER(TRIM(cnt.`email`)), '')), "
                . "nwl.`first_name` = SUBSTRING(COALESCE(NULLIF(nwl.`first_name`, ''), cnt.`first_name`, ''), 1, 64), "
                . "nwl.`last_name` = COALESCE("
                . "NULLIF(nwl.`last_name`, ''), NULLIF(SUBSTRING(cnt.`last_name`, 1, 64), '')) "
                . "WHERE nwl.`contact_id` IS NOT NULL AND (nwl.`email` IS NULL OR nwl.`email` = '')"
            ) && $ok;
        }

        return $ok;
    }

    /** @param array<string, mixed> $liveCols */
    private function backfillCrmNewsletterLegacyConsentAndPayload(string $qTbl, array $liveCols): bool
    {
        $tsCols = array_values(array_intersect(
            ['confirmed_at', 'subscribed_at', 'unsubscribed_at'],
            array_keys($liveCols)
        ));
        $ok = true;
        if ($tsCols !== [] && isset($liveCols['occurred_at'])) {
            $quotedTs = array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $tsCols);
            $expr = 'COALESCE(' . implode(', ', $quotedTs) . ', `occurred_at`)';
            $ok = $this->execSafe("UPDATE {$qTbl} SET `occurred_at` = {$expr}");
        }
        if (isset($liveCols['raw_contact_payload_json'])) {
            $pairs = [];
            foreach (self::CRM_LEGACY_COLUMNS as $col) {
                if (isset($liveCols[$col])) {
                    $pairs[] = "'$.legacy_{$col}', " . SqlIdentifierValidator::quote($col);
                }
            }
            if ($pairs !== []) {
                $ok = $this->execSafe(
                    "UPDATE {$qTbl} SET `raw_contact_payload_json` = "
                    . 'JSON_SET(COALESCE(`raw_contact_payload_json`, JSON_OBJECT()), ' . implode(', ', $pairs) . ')'
                ) && $ok;
            }
        }

        return $ok;
    }

    /** @param list<string> $fkNames */
    private function dropNamedForeignKeys(string $qTbl, string $ddl, array $fkNames): int
    {
        $dropped = 0;
        foreach ($fkNames as $fk) {
            if (str_contains($ddl, "`{$fk}`") && $this->execSafe("ALTER TABLE {$qTbl} DROP FOREIGN KEY `{$fk}`")) {
                $dropped++;
            }
        }
        return $dropped;
    }
    /** @param list<string> $indexNames */
    private function dropNamedIndexes(string $tableName, string $qTbl, string $driver, array $indexNames): int
    {
        $liveIndexes = $this->introspector->fetchLiveIndexes($tableName, $driver);
        $dropped = 0;
        foreach ($indexNames as $idxName) {
            if (isset($liveIndexes[$idxName]) && $this->execSafe("ALTER TABLE {$qTbl} DROP INDEX `{$idxName}`")) {
                $dropped++;
            }
        }
        return $dropped;
    }
    /** @param array<string, mixed> $liveCols @param list<string> $columnNames */
    private function dropNamedColumns(string $qTbl, array $liveCols, array $columnNames): int
    {
        $clauses = [];
        foreach ($columnNames as $col) {
            if (isset($liveCols[$col])) { $clauses[] = 'DROP COLUMN ' . SqlIdentifierValidator::quote($col); }
        }
        return ($clauses !== [] && $this->execSafe("ALTER TABLE {$qTbl} " . implode(', ', $clauses)))
            ? count($clauses) : 0;
    }

    /** @param array<string, bool> $liveTables */
    private function reconcileShopNewsletterTables(array $liveTables, string $driver): int
    {
        $shopTier = AppTier::shop();
        $tokensTable = $shopTier->moduleSubTable('newsletter_tokens');
        $recordsTable = $shopTier->moduleTable('newsletter');
        $subsTable = $shopTier->moduleSubTable('newsletter_subscriptions');
        $logsTable = $shopTier->moduleSubTable('newsletter_consent_logs');
        $changes = 0;

        $subsSafeToDrop = false;
        $logsSafeToDrop = false;
        if (isset($liveTables[$recordsTable])) {
            if (isset($liveTables[$subsTable])) {
                $subsSafeToDrop = $this->backfillShopSubscriptionsToLedger($subsTable, $recordsTable);
            }
            if (isset($liveTables[$logsTable])) {
                $logsSafeToDrop = $this->backfillShopConsentLogsToLedger($logsTable, $recordsTable, $driver);
            }
        }
        if (isset($liveTables[$tokensTable])) {
            $changes += $this->reconcileShopNewsletterTokensTable($tokensTable, $driver);
        }
        foreach ([$logsTable => $logsSafeToDrop, $subsTable => $subsSafeToDrop] as $retiredTable => $safe) {
            if (!isset($liveTables[$retiredTable])) {
                continue;
            }
            if (!$safe && !$this->isTableEmpty($retiredTable)) {
                error_log(self::LOG_PREFIX . "Keeping {$retiredTable}: backfill incomplete or unverified.");
                continue;
            }
            if ($this->execSafe('DROP TABLE ' . SqlIdentifierValidator::quote($retiredTable))) {
                $this->revokeShopTableGrants($retiredTable);
                $changes++;
            }
        }

        return $changes;
    }

    private function backfillShopSubscriptionsToLedger(string $subsTable, string $recordsTable): bool
    {
        [$qSubs, $qRec] = [SqlIdentifierValidator::quote($subsTable), SqlIdentifierValidator::quote($recordsTable)];
        $ok = $this->execSafe(
            "INSERT IGNORE INTO {$qRec} ("
            . '`event_uuid`, `campaign_public_name`, `email`, `first_name`, `last_name`, '
            . '`newsletter_status`, `requested_action`, `occurred_at`, `source`, `language_code`, '
            . '`special_access`, `created_by`, `owner`'
            . ') SELECT UUID(), \'Store News\', s.`email`, COALESCE(s.`first_name`, \'\'), s.`last_name`, '
            . "CASE WHEN s.`status` = 'unsubscribed' THEN 'unsubscribed' "
            . "WHEN s.`status` IN ('subscribed', 'active', 'confirmed') THEN 'confirmed' ELSE 'subscribed' END, "
            . "CASE WHEN s.`status` = 'unsubscribed' THEN 'unsubscribe' ELSE 'subscribe' END, "
            . "COALESCE(s.`created_at`, CURRENT_TIMESTAMP(6)), 'shop_legacy_migration', 'en', 1, 1, 1 "
            . "FROM {$qSubs} s WHERE NOT EXISTS (SELECT 1 FROM {$qRec} r WHERE r.`email` = s.`email`)"
        );

        return $ok && $this->countUnmigratedByEmail($subsTable, $recordsTable) === 0;
    }

    private function backfillShopConsentLogsToLedger(string $logsTable, string $recordsTable, string $driver): bool
    {
        $cols = $this->introspector->fetchLiveColumns($logsTable, $driver);
        if (!isset($cols['email'])) {
            return $this->isTableEmpty($logsTable);
        }
        [$qLogs, $qRec] = [SqlIdentifierValidator::quote($logsTable), SqlIdentifierValidator::quote($recordsTable)];
        $verExpr = isset($cols['consent_version']) ? 'l.`consent_version`' : 'NULL';
        $ipExpr = isset($cols['ip_address']) ? 'l.`ip_address`' : 'NULL';
        $uaExpr = isset($cols['user_agent']) ? 'l.`user_agent`' : 'NULL';
        $occExpr = match (true) {
            isset($cols['occurred_at']) => 'COALESCE(l.`occurred_at`, CURRENT_TIMESTAMP(6))',
            isset($cols['created_at'])  => 'COALESCE(l.`created_at`, CURRENT_TIMESTAMP(6))',
            default                     => 'CURRENT_TIMESTAMP(6)',
        };
        $actionExpr = isset($cols['action']) ? "COALESCE(l.`action`, 'consent')" : "'consent'";
        $ok = $this->execSafe(
            "INSERT IGNORE INTO {$qRec} ("
            . '`event_uuid`, `campaign_public_name`, `email`, `first_name`, `newsletter_status`, '
            . '`requested_action`, `occurred_at`, `ip_address`, `user_agent`, `source`, '
            . '`language_code`, `consent_version`, `special_access`, `created_by`, `owner`'
            . ") SELECT UUID(), 'Store News', l.`email`, '', 'confirmed', {$actionExpr}, {$occExpr}, "
            . "{$ipExpr}, {$uaExpr}, 'shop_legacy_consent_log', 'en', {$verExpr}, 1, 1, 1 "
            . "FROM {$qLogs} l WHERE NOT EXISTS ("
            . "SELECT 1 FROM {$qRec} r WHERE r.`email` = l.`email` "
            . "AND r.`source` = 'shop_legacy_consent_log' AND r.`occurred_at` = {$occExpr})"
        );

        return $ok && $this->countUnmigratedByEmail($logsTable, $recordsTable) === 0;
    }

    private function countUnmigratedByEmail(string $srcTable, string $recordsTable): ?int
    {
        try {
            $qSrc = SqlIdentifierValidator::quote($srcTable);
            $qRec = SqlIdentifierValidator::quote($recordsTable);
            $stmt = $this->pdo->query(
                "SELECT COUNT(*) FROM {$qSrc} s WHERE NOT EXISTS (SELECT 1 FROM {$qRec} r WHERE r.`email` = s.`email`)"
            );
            return $stmt !== false ? (int) $stmt->fetchColumn() : null;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
            return null;
        }
    }
    private function isTableEmpty(string $tableName): bool
    {
        try {
            $stmt = $this->pdo->query('SELECT COUNT(*) FROM ' . SqlIdentifierValidator::quote($tableName));
            return $stmt !== false && (int) $stmt->fetchColumn() === 0;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
            return false;
        }
    }
    private function reconcileShopNewsletterTokensTable(string $tokensTable, string $driver): int
    {
        $qTok = SqlIdentifierValidator::quote($tokensTable);
        $ddl = $this->fetchCreateTableDdl($tokensTable);
        $changes = (str_contains($ddl, '`fk_s_newsletter_token_sub`')
            && $this->execSafe("ALTER TABLE {$qTok} DROP FOREIGN KEY `fk_s_newsletter_token_sub`")) ? 1 : 0;
        $liveIndexes = $this->introspector->fetchLiveIndexes($tokensTable, $driver);
        foreach (['idx_s_newsletter_token_exp', 'idx_s_newsletter_token_sub'] as $idxName) {
            if (isset($liveIndexes[$idxName]) && $this->execSafe("ALTER TABLE {$qTok} DROP INDEX `{$idxName}`")) {
                $changes++;
            }
        }
        $liveCols = $this->introspector->fetchLiveColumns($tokensTable, $driver);
        return $changes + $this->dropNamedColumns($qTok, $liveCols, ['subscription_id', 'categories_json']);
    }
    private function fetchCreateTableDdl(string $tableName): string
    {
        try {
            $stmt = $this->pdo->query('SHOW CREATE TABLE ' . SqlIdentifierValidator::quote($tableName));
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_NUM) : false;
            return is_array($row) && isset($row[1]) && is_string($row[1]) ? $row[1] : '';
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
            return '';
        }
    }
    private function revokeShopTableGrants(string $tableName): void
    {
        $qTbl = SqlIdentifierValidator::quote($tableName);
        foreach (['localhost', '127.0.0.1', '%'] as $host) {
            $this->execSafe("REVOKE SELECT, INSERT, UPDATE, DELETE ON {$qTbl} FROM 'usr_shop'@'{$host}'");
        }
    }
    private function execSafe(string $sql): bool
    {
        try { $this->pdo->exec($sql); return true; } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
            return false;
        }
    }
}
