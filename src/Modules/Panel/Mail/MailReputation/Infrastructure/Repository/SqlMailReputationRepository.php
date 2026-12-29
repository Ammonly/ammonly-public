<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Mail\MailReputation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\MailReputationTarget;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\ReputationOverrideMode;
use App\Modules\Panel\Mail\MailReputation\Domain\Model\ReputationStatus;
use App\Modules\Panel\Mail\MailReputation\Domain\Repository\MailReputationRepositoryInterface;
use Exception;
use PDO;
use PDOStatement;

/**
 * MariaDB repository for `#58 mail_reputation` and `#59 mail_reputation_events` across `p_`, `h_`, `c_`, `s_`
 * with `tenant_scope_id` (`company_id`) multi-tenant isolation on Helpdesk (`h_`) and `p_` control-plane lookup.
 */
final readonly class SqlMailReputationRepository implements MailReputationRepositoryInterface
{
    private const string SQL_TS_FORMAT = 'Y-m-d H:i:s';
    private const array NEGATIVE_EVENT_TYPES = [
        'rbl_hit', 'cert_pl_hit', 'url_threat', 'ip_abuse', 'spf_dmarc_fail', 'homograph_bidi',
    ];
    private const string TARGET_SELECT_COLS =
        '`id`, `target_type`, `target_value`, `user_trusted`, `computed_status`, '
        . '`admin_override`, `effective_status`, `override_approved_at`, `override_approved_by`, '
        . '`override_reason`, `related_target_id`, `incidents_window_count`, `last_incident_at`, '
        . '`last_incident_summary`';

    private string $tablePrefix;
    private int $tenantScopeId;
    private ?int $companyId;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
        ?int $companyId = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->companyId = ($companyId !== null && $companyId > 0) ? $companyId : null;
        $this->tenantScopeId = $this->companyId ?? 0;
    }

    public function findTarget(string $targetType, string $targetValue): ?MailReputationTarget
    {
        $table = SqlIdentifierValidator::quote($this->reputationTable());
        $sql = 'SELECT ' . self::TARGET_SELECT_COLS . " FROM {$table} "
            . 'WHERE `tenant_scope_id` = :scope AND `target_type` = :type '
            . 'AND `target_value` = :val AND `special_access` = 1 LIMIT 1';

        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            return null;
        }
        $stmt->execute([
            ':scope' => $this->tenantScopeId,
            ':type'  => $targetType,
            ':val'   => $targetValue,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? MailReputationTarget::fromRow($row) : null;
    }

    public function findGlobalOverrideTarget(string $targetType, string $targetValue): ?MailReputationTarget
    {
        if ($this->tablePrefix === AppTier::panel()->prefix() && $this->tenantScopeId === 0) {
            $local = $this->findTarget($targetType, $targetValue);
            return ($local !== null && $local->adminOverride !== ReputationOverrideMode::None) ? $local : null;
        }

        $target = null;
        try {
            $panelTable = SqlIdentifierValidator::quote(AppTier::panel()->moduleTable('mail_reputation'));
            $sql = 'SELECT ' . self::TARGET_SELECT_COLS . " FROM {$panelTable} "
                . 'WHERE `tenant_scope_id` = 0 AND `target_type` = :type AND `target_value` = :val '
                . "AND `special_access` = 1 AND `admin_override` <> 'none' LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            if ($stmt instanceof PDOStatement && $stmt->execute([':type' => $targetType, ':val' => $targetValue])) {
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $target = is_array($row) ? MailReputationTarget::fromRow($row) : null;
            }
        } catch (Exception $e) {
            error_log('[SqlMailReputationRepository] Global override lookup skipped: ' . $e->getMessage());
        }

        return $target;
    }

    public function upsertTarget(
        string $targetType,
        string $targetValue,
        bool $userTrusted,
        ReputationStatus $computedStatus,
        ReputationOverrideMode $adminOverride,
        ReputationStatus $effectiveStatus,
        array $meta = [],
    ): int {
        $table = SqlIdentifierValidator::quote($this->reputationTable());
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $conflictSql = $isSqlite ? $this->sqliteConflictClause() : $this->mysqlDuplicateKeyClause();
        $sql = "INSERT INTO {$table} "
            . '(`name`, `company_id`, `tenant_scope_id`, `target_type`, `target_value`, `user_trusted`, '
            . '`computed_status`, `admin_override`, `effective_status`, `related_target_id`, '
            . '`incidents_window_count`, `last_incident_at`, `last_incident_summary`, `override_approved_at`, '
            . '`override_approved_by`, `override_reason`, `created_by`, `owner`, `special_access`) VALUES '
            . '(:name, :cid, :scope, :type, :val, :ut, :cs, :ao, :es, :rel, :cnt, :lia, :lis, '
            . ':oaa, :oab, :or_txt, :uid, :owner, 1) ' . $conflictSql;

        $stmt = $this->pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $safeActor = max(1, (int) ($meta['actorUserId'] ?? 1));
            $stmt->execute([
                ':name'   => strtoupper($targetType) . ': ' . $targetValue,
                ':cid'    => $this->companyId,
                ':scope'  => $this->tenantScopeId,
                ':type'   => $targetType,
                ':val'    => $targetValue,
                ':ut'     => $userTrusted ? 1 : 0,
                ':cs'     => $computedStatus->value,
                ':ao'     => $adminOverride->value,
                ':es'     => $effectiveStatus->value,
                ':rel'    => $meta['relatedTargetId'] ?? null,
                ':cnt'    => max(0, (int) ($meta['incidentsWindowCount'] ?? 0)),
                ':lia'    => $meta['lastIncidentAt'] ?? null,
                ':lis'    => $meta['lastIncidentSummary'] ?? null,
                ':oaa'    => $meta['overrideApprovedAt'] ?? null,
                ':oab'    => $meta['overrideApprovedBy'] ?? null,
                ':or_txt' => $meta['overrideReason'] ?? null,
                ':uid'    => $safeActor,
                ':owner'  => $safeActor,
            ]);
        }

        $found = $this->findTarget($targetType, $targetValue);
        return $found !== null ? $found->id : (int) $this->pdo->lastInsertId();
    }

    public function appendEvent(
        int $reputationId,
        string $eventType,
        string $severity,
        string $summary,
        int $actorUserId = 1,
        array $context = [],
    ): int {
        $table = SqlIdentifierValidator::quote($this->eventsTable());
        $sql = "INSERT INTO {$table} "
            . '(`reputation_id`, `company_id`, `event_type`, `severity`, `summary`, `actor_user_id`, '
            . '`mailbox_id`, `source_email`, `message_uid`, `details_json`, `occurred_at`, '
            . '`created_by`, `owner`, `special_access`) VALUES '
            . '(:rid, :cid, :etype, :sev, :sum, :actor, :mbox, :email, :muid, :json, :occ, :uid, :owner, 1)';

        $stmt = $this->pdo->prepare($sql);
        if ($stmt instanceof PDOStatement) {
            $safeActor = max(1, $actorUserId);
            $details = is_array($context['details'] ?? null) ? $context['details'] : [];
            $stmt->execute([
                ':rid'   => $reputationId,
                ':cid'   => $this->companyId,
                ':etype' => $eventType,
                ':sev'   => $severity,
                ':sum'   => $summary,
                ':actor' => $safeActor,
                ':mbox'  => $context['mailboxId'] ?? null,
                ':email' => $context['sourceEmail'] ?? null,
                ':muid'  => $context['messageUid'] ?? null,
                ':json'  => $details !== [] ? json_encode($details, JSON_UNESCAPED_SLASHES) : null,
                ':occ'   => $context['occurredAt'] ?? date(self::SQL_TS_FORMAT),
                ':uid'   => $safeActor,
                ':owner' => $safeActor,
            ]);
        }

        return (int) $this->pdo->lastInsertId();
    }

    public function getNegativeIncidentStats(int $reputationId, int $lookbackDays): array
    {
        $table = SqlIdentifierValidator::quote($this->eventsTable());
        $cutoff = date(self::SQL_TS_FORMAT, time() - (max(1, $lookbackDays) * 86400));
        $outerKeys = [];
        $innerKeys = [];
        $params = [':rid' => $reputationId, ':cutoff' => $cutoff, ':rid2' => $reputationId, ':cutoff2' => $cutoff];
        foreach (self::NEGATIVE_EVENT_TYPES as $idx => $type) {
            $outerKeys[] = ':t' . $idx;
            $innerKeys[] = ':u' . $idx;
            $params[':t' . $idx] = $type;
            $params[':u' . $idx] = $type;
        }

        $outerIn = implode(', ', $outerKeys);
        $innerIn = implode(', ', $innerKeys);
        $sql = 'SELECT COUNT(`id`) AS `cnt`, MAX(`occurred_at`) AS `latest_at`, '
            . "(SELECT e2.`summary` FROM {$table} e2 WHERE e2.`reputation_id` = :rid2 "
            . 'AND e2.`special_access` = 1 AND e2.`occurred_at` >= :cutoff2 '
            . "AND e2.`event_type` IN ({$innerIn}) ORDER BY e2.`occurred_at` DESC, e2.`id` DESC LIMIT 1) "
            . "AS `latest_summary` FROM {$table} "
            . 'WHERE `reputation_id` = :rid AND `special_access` = 1 AND `occurred_at` >= :cutoff '
            . "AND `event_type` IN ({$outerIn})";

        $stmt = $this->pdo->prepare($sql);
        if (!$stmt instanceof PDOStatement) {
            return ['count' => 0, 'latestAt' => null, 'latestSummary' => null];
        }
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $count = is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
        if ($count === 0) {
            return ['count' => 0, 'latestAt' => null, 'latestSummary' => null];
        }

        return [
            'count'         => $count,
            'latestAt'      => isset($row['latest_at']) ? (string) $row['latest_at'] : null,
            'latestSummary' => isset($row['latest_summary']) ? (string) $row['latest_summary'] : null,
        ];
    }

    private function sqliteConflictClause(): string
    {
        return 'ON CONFLICT(`tenant_scope_id`, `target_type`, `target_value`) DO UPDATE SET '
            . '`user_trusted` = excluded.`user_trusted`, `computed_status` = excluded.`computed_status`, '
            . '`admin_override` = excluded.`admin_override`, `effective_status` = excluded.`effective_status`, '
            . '`related_target_id` = COALESCE(excluded.`related_target_id`, `related_target_id`), '
            . '`incidents_window_count` = excluded.`incidents_window_count`, '
            . '`last_incident_at` = excluded.`last_incident_at`, '
            . '`last_incident_summary` = excluded.`last_incident_summary`, '
            . '`override_approved_at` = excluded.`override_approved_at`, '
            . '`override_approved_by` = excluded.`override_approved_by`, '
            . '`override_reason` = excluded.`override_reason`, `special_access` = 1';
    }

    private function mysqlDuplicateKeyClause(): string
    {
        return 'ON DUPLICATE KEY UPDATE '
            . '`user_trusted` = VALUES(`user_trusted`), `computed_status` = VALUES(`computed_status`), '
            . '`admin_override` = VALUES(`admin_override`), `effective_status` = VALUES(`effective_status`), '
            . '`related_target_id` = COALESCE(VALUES(`related_target_id`), `related_target_id`), '
            . '`incidents_window_count` = VALUES(`incidents_window_count`), '
            . '`last_incident_at` = VALUES(`last_incident_at`), '
            . '`last_incident_summary` = VALUES(`last_incident_summary`), '
            . '`override_approved_at` = VALUES(`override_approved_at`), '
            . '`override_approved_by` = VALUES(`override_approved_by`), '
            . '`override_reason` = VALUES(`override_reason`), `special_access` = 1';
    }

    private function reputationTable(): string
    {
        return $this->tablePrefix . 'mod_mail_reputation_records';
    }

    private function eventsTable(): string
    {
        return $this->tablePrefix . 'logs_mail_reputation_records';
    }
}
