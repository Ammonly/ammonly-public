<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/**
 * Loads security-scoped timeline entries from `comments`, `calendar`, `checklist`, and `webmail_messages`
 * strictly within the active tier, enforcing `canView()`, `canRecord()`, and Helpdesk `company_id` isolation.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordTimelineSourceLoader
{
    private const string SQL_FROM = 'FROM ';
    private const string MOD_COMMENTS = 'comments';
    private const string MOD_CALENDAR = 'calendar';
    private const string MOD_CHECKLIST = 'checklist';
    private const string MOD_WEBMAIL = 'webmail_messages';
    private const string MOD_AUDIT = 'logs_audit_update';
    private const array PREFIX_TIER_SLUG = [
        'p_' => 'panel',
        'h_' => 'helpdesk',
        'c_' => 'crm',
        's_' => 'shop',
    ];

    private RecordTimelineSecurityFilter $securityFilter;

    public function __construct(
        private ?PDO $pdo = null,
        ?RecordTimelineSecurityFilter $securityFilter = null,
    ) {
        $this->securityFilter = $securityFilter ?? new RecordTimelineSecurityFilter();
    }

    /** @return list<array<string, mixed>> */
    public function loadCommentEntries(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_COMMENTS)
            ? $this->findTierTable($prefix . 'mod_comments_records')
            : null;
        $cols = $this->getTableColumns($table);
        $params = [':mod' => $mod, ':rid' => $recordId];
        $hdSuffix = $table !== null
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix,
                $cols,
                self::MOD_COMMENTS,
                $context,
                $guard,
                $params
            )
            : null;
        if ($table === null || $hdSuffix === null) {
            return [];
        }

        $extra = $this->buildOptionalSelectList($cols, ['co_owners', 'shared_with', 'company_id', 'special_access']);
        $sql = 'SELECT `id`, `content`, `is_pinned`, `created_by`, `owner`, `created_at`' . $extra . ' '
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE `target_module` = :mod AND `target_record_id` = :rid AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY `is_pinned` DESC, `created_at` DESC LIMIT 40';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params),
            self::MOD_COMMENTS,
            $context,
            $guard
        );

        return array_map(static function (array $r): array {
            $pin = ((int) ($r['is_pinned'] ?? 0) === 1);

            return [
                'id'          => 'comment:' . (int) ($r['id'] ?? 0),
                'type'        => 'comment',
                'icon'        => $pin ? 'bi-pin-angle-fill' : 'bi-chat-left-text',
                'badge_color' => $pin ? 'warning' : 'primary',
                'title'       => $pin ? 'Pinned Note' : 'Note',
                'summary'     => (string) ($r['content'] ?? ''),
                'is_pinned'   => $pin,
                'author_id'   => (int) ($r['created_by'] ?? $r['owner'] ?? 0),
                'occurred_at' => (string) ($r['created_at'] ?? ''),
            ];
        }, $rows);
    }

    /** @return list<array<string, mixed>> */
    public function loadCalendarEntries(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_CALENDAR)
            ? $this->findTierTable($prefix . 'mod_calendar_records')
            : null;
        $cols = $this->getTableColumns($table);
        $ref = $mod . ':' . $recordId;
        $params = [':r1' => $ref, ':r2' => $ref];
        $hdSuffix = ($table !== null && isset($cols['process_ref']))
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix,
                $cols,
                self::MOD_CALENDAR,
                $context,
                $guard,
                $params
            )
            : null;
        if ($table === null || !isset($cols['process_ref']) || $hdSuffix === null) {
            return [];
        }

        $extra = $this->buildOptionalSelectList(
            $cols,
            ['co_owners', 'shared_with', 'company_id', 'created_by', 'special_access']
        );
        $sql = 'SELECT `id`, `subject`, `status`, `event_type`, `owner`, `start_date`, `created_at`'
             . $extra . ' ' . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE (`process_ref` = :r1 OR `related_party_ref` = :r2) AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY COALESCE(`start_date`, `created_at`) DESC LIMIT 30';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params),
            self::MOD_CALENDAR,
            $context,
            $guard
        );

        return array_map(static function (array $r): array {
            $done = ((string) ($r['status'] ?? '') === 'completed');
            $summaryText = ((string) ($r['event_type'] ?? 'task')) . ' · ' . ((string) ($r['status'] ?? 'open'));

            return [
                'id'          => 'calendar:' . (int) ($r['id'] ?? 0),
                'type'        => 'calendar',
                'icon'        => $done ? 'bi-check2-circle' : 'bi-calendar-event',
                'badge_color' => $done ? 'success' : 'info',
                'title'       => (string) ($r['subject'] ?? 'Activity'),
                'summary'     => trim($summaryText),
                'is_pinned'   => false,
                'author_id'   => (int) ($r['owner'] ?? 0),
                'occurred_at' => (string) ($r['start_date'] ?? $r['created_at'] ?? ''),
            ];
        }, $rows);
    }

    /** @return list<array<string, mixed>> */
    public function loadChecklistEntries(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_CHECKLIST)
            ? $this->findTierTable($prefix . 'rel_checklist_records')
            : null;
        $cols = $this->getTableColumns($table);
        $params = [':mod' => $mod, ':rid' => $recordId];
        $hdSuffix = $table !== null
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix,
                $cols,
                self::MOD_CHECKLIST,
                $context,
                $guard,
                $params
            )
            : null;
        if ($table === null || $hdSuffix === null) {
            return [];
        }

        $extra = $this->buildOptionalSelectList($cols, RecordTimelineSecurityFilter::OPTIONAL_SECURITY_COLUMNS);
        $sql = 'SELECT `id`, `item_title_snapshot`, `is_completed`, `completion_note`, '
             . '`completed_by`, `completed_at`, `updated_at`' . $extra . ' '
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE `target_module` = :mod AND `target_record_id` = :rid AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY COALESCE(`completed_at`, `updated_at`) DESC LIMIT 25';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params),
            self::MOD_CHECKLIST,
            $context,
            $guard
        );

        return array_map(static function (array $r): array {
            $done = ((int) ($r['is_completed'] ?? 0) === 1);

            return [
                'id'          => 'checklist:' . (int) ($r['id'] ?? 0),
                'type'        => 'checklist',
                'icon'        => $done ? 'bi-check2-square' : 'bi-arrow-counterclockwise',
                'badge_color' => $done ? 'teal' : 'secondary',
                'title'       => (string) ($r['item_title_snapshot'] ?? 'Checklist Step'),
                'summary'     => (string) ($r['completion_note'] ?? ($done ? 'Step completed' : 'Step reopened')),
                'is_pinned'   => false,
                'author_id'   => (int) ($r['completed_by'] ?? 0),
                'occurred_at' => (string) ($r['completed_at'] ?? $r['updated_at'] ?? ''),
            ];
        }, $rows);
    }

    /** @return list<array<string, mixed>> */
    public function loadEmailEntries(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_WEBMAIL)
            ? $this->findTierTable($prefix . 'mod_webmail_messages_records')
            : null;
        $cols = $this->getTableColumns($table);
        $fkCol = str_ends_with($mod, 'ies') ? (substr($mod, 0, -3) . 'y_id') : (rtrim($mod, 's') . '_id');
        $hasSchema = $table !== null && isset($cols[$fkCol], $cols['subject'], $cols['special_access']);
        $params = [':rid' => $recordId];
        $hdSuffix = $hasSchema
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix,
                $cols,
                self::MOD_WEBMAIL,
                $context,
                $guard,
                $params
            )
            : null;
        if (!$hasSchema || $hdSuffix === null) {
            return [];
        }

        $dateCol = isset($cols['sent_at']) ? 'sent_at' : 'created_at';
        $extra = $this->buildOptionalSelectList($cols, RecordTimelineSecurityFilter::OPTIONAL_SECURITY_COLUMNS);
        $sql = 'SELECT `id`, `subject`, `from_address`, ' . SqlIdentifierValidator::quote($dateCol) . ' AS `dt`'
             . $extra . ' ' . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . ' WHERE ' . SqlIdentifierValidator::quote($fkCol) . " = :rid AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY `id` DESC LIMIT 20';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params),
            self::MOD_WEBMAIL,
            $context,
            $guard
        );

        return array_map(static fn(array $r): array => [
            'id' => 'email:' . (int) ($r['id'] ?? 0), 'type' => 'email', 'icon' => 'bi-envelope-paper',
            'badge_color' => 'azure', 'title' => (string) ($r['subject'] ?? 'Email Message'),
            'summary' => (string) ($r['from_address'] ?? ''), 'is_pinned' => false,
            'author_id' => (int) ($r['owner'] ?? 0), 'occurred_at' => (string) ($r['dt'] ?? ''),
        ], $rows);
    }

    /** @return list<array<string, mixed>> */
    public function loadAuditEntries(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
        PermissionGuard $guard,
    ): array {
        $table = $this->findTierTable($prefix . 'logs_audit_update_records');
        $cols = $this->getTableColumns($table);
        $tierObj = AppTier::tryFromPrefix($prefix);
        $tierSlug = $tierObj !== null ? $tierObj->value : (self::PREFIX_TIER_SLUG[$prefix] ?? 'panel');
        $qualifiedMod = $tierSlug . '.' . $mod;
        $params = [':mod' => $mod, ':qmod' => $qualifiedMod, ':rid' => $recordId];
        $hdSuffix = ($table !== null && isset($cols['module_name'], $cols['record_id']))
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix,
                $cols,
                self::MOD_AUDIT,
                $context,
                $guard,
                $params
            )
            : null;
        if ($table === null || $hdSuffix === null) {
            return [];
        }

        $fieldExpr = isset($cols['field_key']) ? '`field_key`' : 'NULL AS `field_key`';
        $actorExpr = isset($cols['actor_id']) ? '`actor_id`' : '0 AS `actor_id`';
        $extra = $this->buildOptionalSelectList($cols, RecordTimelineSecurityFilter::OPTIONAL_SECURITY_COLUMNS);
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $sql = "SELECT `id`, {$fieldExpr}, {$actorExpr}, `created_at`{$extra} "
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE (`module_name` = :mod OR `module_name` = :qmod) AND `record_id` = :rid{$saClause}{$hdSuffix} "
             . 'ORDER BY `id` DESC LIMIT 20';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params),
            self::MOD_AUDIT,
            $context,
            $guard
        );
        $filtered = array_values(array_filter(
            $rows,
            static fn(array $r): bool => trim((string) ($r['field_key'] ?? '')) === ''
                || $guard->canField($context, $mod, trim((string) ($r['field_key'] ?? '')), 'read')
        ));

        return array_map(static fn(array $r): array => [
            'id' => 'audit:' . (int) ($r['id'] ?? 0), 'type' => 'audit', 'icon' => 'bi-clock-history',
            'badge_color' => 'secondary', 'title' => 'Field Updated',
            'summary' => isset($r['field_key']) && (string) $r['field_key'] !== ''
                ? ('Changed: ' . (string) $r['field_key']) : 'Record updated',
            'is_pinned' => false, 'author_id' => (int) ($r['actor_id'] ?? 0),
            'occurred_at' => (string) ($r['created_at'] ?? ''),
        ], $filtered);
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $optional
     */
    public function buildOptionalSelectList(array $cols, array $optional): string
    {
        $parts = [];
        foreach ($optional as $col) {
            if (isset($cols[$col])) {
                $parts[] = SqlIdentifierValidator::quote($col);
            }
        }

        return $parts !== [] ? (', ' . implode(', ', $parts)) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function getTableColumns(?string $table): array
    {
        return ($table !== null && $this->pdo !== null)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
    }

    private function findTierTable(string $tableName): ?string
    {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($tableName)) {
            return null;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== [] ? $tableName : null;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function safeFetchAll(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo?->prepare($sql);
            $stmt?->execute($params);

            return $stmt !== null ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[RecordTimelineSourceLoader] ' . $e->getMessage());

            return [];
        }
    }
}
