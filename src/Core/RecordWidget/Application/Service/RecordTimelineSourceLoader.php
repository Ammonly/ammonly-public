<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\{CoOwnerSnapshotColumn, RecordSecurityRowReader};
use App\Core\Engine\Application\Service\RecordEmailAccessPolicy;
use App\Core\Engine\{
    Application\Security\PermissionGuard, Domain\Model\PermissionContext, Infrastructure\Schema\SqlTableSchemaHelper
};
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;

/** Loads security-scoped timeline entries strictly within the active tier with SQL-level CBAC enforcement. */
final readonly class RecordTimelineSourceLoader
{
    private const string SQL_FROM = 'FROM ';
    private const string MOD_COMMENTS = 'comments';
    private const string MOD_CALENDAR = 'calendar';
    private const string MOD_CHECKLIST = 'checklist';
    private const string MOD_EMAILS = 'emails';
    private const string MOD_DOCUMENTS = 'documents';
    private const string MOD_AUDIT = 'logs_audit_update';
    private RecordTimelineSecurityFilter $securityFilter;
    private RecordTimelineEntryFormatter $formatter;

    public function __construct(
        private ?PDO $pdo = null,
        ?RecordTimelineSecurityFilter $securityFilter = null,
        ?RecordTimelineEntryFormatter $formatter = null,
    ) {
        $this->securityFilter = $securityFilter ?? new RecordTimelineSecurityFilter();
        $this->formatter = $formatter ?? new RecordTimelineEntryFormatter();
    }

    /** @return list<array<string, mixed>> */
    public function loadCommentEntries(
        string $prefix, string $mod, int $recordId, PermissionContext $context, PermissionGuard $guard
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_COMMENTS)
            ? $this->findTierTable($prefix . 'mod_comments_records')
            : null;
        $cols = $this->getTableColumns($table);
        $params = [':mod' => $mod, ':rid' => $recordId];
        $hdSuffix = $table !== null
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix, $cols, self::MOD_COMMENTS, $context, $guard, $params
            )
            : null;
        if ($table === null || $hdSuffix === null) {
            return [];
        }

        $optCols = ['updated_at', 'is_locked', ...$this->securityColumnsExcept(['created_by', 'owner'])];
        $extra = $this->buildOptionalSelectList($cols, array_values(array_unique($optCols)), $table);
        $sql = 'SELECT `id`, `content`, `is_pinned`, `created_by`, `owner`, `created_at`' . $extra . ' '
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE `target_module` = :mod AND `target_record_id` = :rid AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY `is_pinned` DESC, `created_at` DESC LIMIT 80';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params), self::MOD_COMMENTS, $context, $guard
        );
        $canActEdit = $guard->canAction($context, 'edit', self::MOD_COMMENTS);

        return array_map(
            fn(array $r): array => $this->formatter->formatComment(
                $r + ['_can_edit_entry' => $this->canMutateRow($r, self::MOD_COMMENTS, $canActEdit, $context, $guard)]
            ),
            $rows
        );
    }

    /** @return list<array<string, mixed>> */
    public function loadCalendarEntries(
        string $prefix, string $mod, int $recordId, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_CALENDAR)
            ? $this->findTierTable($prefix . 'mod_calendar_records')
            : null;
        $cols = $this->getTableColumns($table);
        $params = [];
        $matchClause = $table !== null
            ? $this->buildEntityRelationMatchClause($prefix, $table, $cols, $mod, $recordId, '', $params)
            : '';
        $hdSuffix = ($table !== null && $matchClause !== '')
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix, $cols, self::MOD_CALENDAR, $context, $guard, $params
            )
            : null;
        if ($table === null || $matchClause === '' || $hdSuffix === null) {
            return [];
        }

        $optCols = [
            'end_date', 'is_all_day', 'priority', 'location', 'description', 'updated_at', 'created_by', 'is_locked',
            ...$this->securityColumnsExcept(['owner']),
        ];
        $extra = $this->buildOptionalSelectList($cols, array_values(array_unique($optCols)), $table);
        $sql = 'SELECT `id`, `subject`, `status`, `event_type`, `owner`, `start_date`, `created_at`'
             . $extra . ' ' . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE ({$matchClause}) AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY COALESCE(`start_date`, `created_at`) DESC LIMIT 60';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params), self::MOD_CALENDAR, $context, $guard
        );
        $canDesc = $guard->canField($context, self::MOD_CALENDAR, 'description', 'read');
        $canLoc = $guard->canField($context, self::MOD_CALENDAR, 'location', 'read');
        $canActEdit = $guard->canAction($context, 'edit', self::MOD_CALENDAR);

        return array_map(fn(array $r): array => $this->formatter->formatCalendar(
            array_diff_key($r, array_filter(['description' => !$canDesc, 'location' => !$canLoc]))
            + ['_can_edit_entry' => $this->canMutateRow($r, self::MOD_CALENDAR, $canActEdit, $context, $guard)]
        ), $rows);
    }

    /** @return list<array<string, mixed>> */
    public function loadChecklistEntries(
        string $prefix, string $mod, int $recordId, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_CHECKLIST)
            ? $this->findTierTable($prefix . 'rel_checklist_records')
            : null;
        $cols = $this->getTableColumns($table);
        $params = [':mod' => $mod, ':rid' => $recordId];
        $hdSuffix = $table !== null
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix, $cols, self::MOD_CHECKLIST, $context, $guard, $params
            )
            : null;
        if ($table === null || $hdSuffix === null) {
            return [];
        }

        $extra = $this->buildOptionalSelectList($cols, $this->securityColumnsExcept(), $table);
        $sql = 'SELECT `id`, `item_title_snapshot`, `is_completed`, `completion_note`, '
             . '`completed_by`, `completed_at`, `updated_at`' . $extra . ' '
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE `target_module` = :mod AND `target_record_id` = :rid AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY COALESCE(`completed_at`, `updated_at`) DESC LIMIT 50';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params), self::MOD_CHECKLIST, $context, $guard
        );

        return array_map($this->formatter->formatChecklist(...), $rows);
    }

    /** @return list<array<string, mixed>> */
    public function loadEmailEntries(
        string $prefix, string $mod, int $recordId, PermissionContext $context, PermissionGuard $guard
    ): array {
        $canView = $this->securityFilter->canViewModule($context, $guard, self::MOD_EMAILS)
            || $this->securityFilter->canViewModule($context, $guard, 'webmail');
        $table = $canView ? $this->findTierTable($prefix . 'mod_emails_records') : null;
        $cols = $this->getTableColumns($table);
        $fkCol = str_ends_with($mod, 'ies') ? (substr($mod, 0, -3) . 'y_id') : (rtrim($mod, 's') . '_id');
        $params = [];
        $matchClause = ($table !== null && isset($cols['subject'], $cols['from_email'], $cols['special_access']))
            ? $this->buildEntityRelationMatchClause($prefix, $table, $cols, $mod, $recordId, $fkCol, $params)
            : '';
        if ($table === null || $matchClause === '') {
            return [];
        }
        $scopedCtx = ($context->ownerScopeEnabled || $context->isSuperuser) ? $context : new PermissionContext(
            $context->actorUserId, $context->actorIp, false, true, $context->requestId, $context->actorStructureIds,
            $context->actorProfileId, $context->realUserId, $context->realUserName, $context->actorTierId,
            $context->actorCompanyId, $context->actorAccessId, $context->actorStructureId,
            $context->actorParentId, $context->actorEmail
        );
        $scopeSql = (new RecordEmailAccessPolicy($this->pdo, $prefix, $guard))
            ->appendEmailScope($table, $scopedCtx, $params);
        $dateCol = isset($cols['received_at']) ? 'received_at' : 'created_at';
        $extra = $this->buildOptionalSelectList(
            $cols,
            [
                'owner', 'created_by', 'created_at', 'from_name', 'to_email', 'cc', 'cc_email',
                'direction', 'message_id', 'attachments_count', 'has_attachments', 'body_text', 'body_html',
            ],
            $table
        );
        $sql = 'SELECT `id`, `subject`, `from_email`, ' . SqlIdentifierValidator::quote($dateCol) . ' AS `dt`'
             . $extra . ' ' . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE ({$matchClause}) AND `special_access` = 1{$scopeSql} "
             . 'ORDER BY `id` DESC LIMIT 60';
        $canBody = $guard->canField($context, self::MOD_EMAILS, 'body_html', 'read');
        $hideBody = $canBody ? [] : ['body_html' => true, 'body_text' => true];

        return array_map(
            fn(array $r): array => $this->formatter->formatEmail(array_diff_key($r, $hideBody)),
            $this->safeFetchAll($sql, $params)
        );
    }

    /** @return list<array<string, mixed>> */
    public function loadDocumentEntries(
        string $prefix, string $mod, int $recordId, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $table = $this->securityFilter->canViewModule($context, $guard, self::MOD_DOCUMENTS)
            ? $this->findTierTable($prefix . 'mod_documents_records')
            : null;
        $cols = $this->getTableColumns($table);
        $fkCol = str_ends_with($mod, 'ies') ? (substr($mod, 0, -3) . 'y_id') : (rtrim($mod, 's') . '_id');
        $params = [];
        $matchClause = ($table !== null && isset($cols['document_name'], $cols['special_access']))
            ? $this->buildEntityRelationMatchClause($prefix, $table, $cols, $mod, $recordId, $fkCol, $params)
            : '';
        $hdSuffix = ($table !== null && $matchClause !== '')
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix, $cols, self::MOD_DOCUMENTS, $context, $guard, $params
            )
            : null;
        if ($table === null || $matchClause === '' || $hdSuffix === null) {
            return [];
        }

        $optCols = [
            'document_type', 'document_status', 'current_version', 'extension', 'expiry_date', 'description',
            'created_by', 'owner', 'updated_at', ...$this->securityColumnsExcept(['created_by', 'owner']),
        ];
        $extra = $this->buildOptionalSelectList($cols, array_values(array_unique($optCols)), $table);
        $sql = 'SELECT `id`, `document_name`, `created_at`' . $extra . ' '
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE ({$matchClause}) AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY `id` DESC LIMIT 60';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params), self::MOD_DOCUMENTS, $context, $guard
        );
        $canDesc = $guard->canField($context, self::MOD_DOCUMENTS, 'description', 'read');
        $hideDesc = $canDesc ? [] : ['description' => true];
        $canActEdit = $guard->canAction($context, 'edit', self::MOD_DOCUMENTS);

        return array_map(
            fn(array $r): array => $this->formatter->formatDocument(
                array_diff_key($r, $hideDesc)
                + ['_can_edit_entry' => $this->canMutateRow($r, self::MOD_DOCUMENTS, $canActEdit, $context, $guard)]
            ),
            $rows
        );
    }

    /** @param array<string, mixed> $cols @param array<string, mixed> $params */
    private function buildEntityRelationMatchClause(
        string $prefix, string $table, array $cols, string $mod, int $recordId, string $fkCol, array &$params
    ): string {
        $clauses = [];
        if ($fkCol !== '' && isset($cols[$fkCol])) {
            $clauses[] = SqlIdentifierValidator::quote($fkCol) . ' = :fk_rid';
            $params[':fk_rid'] = $recordId;
        }
        $ref = $mod . ':' . $recordId;
        foreach (['related_party_ref', 'contact_ref', 'process_ref', 'subprocess_ref'] as $idx => $refCol) {
            if (isset($cols[$refCol])) {
                $clauses[] = SqlIdentifierValidator::quote($refCol) . ' = :ref_' . $idx;
                $params[':ref_' . $idx] = $ref;
            }
        }
        $relTable = $this->findTierTable($table . '_relations');
        $modTable = $this->findTierTable($prefix . 'core_module_records');
        if ($relTable !== null && $modTable !== null) {
            $modRows = $this->safeFetchAll(
                'SELECT `id` FROM ' . SqlIdentifierValidator::quote($modTable) . ' WHERE `name` = :m LIMIT 1',
                [':m' => $mod]
            );
            if (($modId = (int) ($modRows[0]['id'] ?? 0)) > 0) {
                $qRel = SqlIdentifierValidator::quote($relTable);
                $qTbl = SqlIdentifierValidator::quote($table);
                $clauses[] = "EXISTS (SELECT 1 FROM {$qRel} rel WHERE rel.`record_id` = {$qTbl}.`id`"
                    . ' AND rel.`target_module_id` = :rel_tmod AND rel.`target_record_id` = :rel_trid)';
                $params[':rel_tmod'] = $modId;
                $params[':rel_trid'] = $recordId;
            }
        }

        return implode(' OR ', $clauses);
    }

    /** @return list<array<string, mixed>> */
    public function loadAuditEntries(
        string $prefix, string $mod, int $recordId, PermissionContext $context, PermissionGuard $guard,
    ): array {
        $table = $this->findTierTable($prefix . 'logs_audit_update_records');
        $cols = $this->getTableColumns($table);
        $tierSlug = AppTier::tryFromPrefix($prefix)->value;
        $params = [':mod' => $mod, ':qmod' => $tierSlug . '.' . $mod, ':rid' => $recordId];
        $hdSuffix = ($table !== null && isset($cols['module_name'], $cols['record_id']))
            ? $this->securityFilter->buildHelpdeskCompanySuffix(
                $prefix, $cols, self::MOD_AUDIT, $context, $guard, $params
            ) : null;
        if ($table === null || $hdSuffix === null) {
            return [];
        }
        $fieldExpr = isset($cols['field_key']) ? '`field_key`' : 'NULL AS `field_key`';
        $actorExpr = isset($cols['actor_id']) ? '`actor_id`' : '0 AS `actor_id`';
        $extra = $this->buildOptionalSelectList($cols, $this->securityColumnsExcept(), $table);
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $profClause = $this->buildSqlProfileFieldClause($prefix, $table, $mod, $cols, $context, $params);
        $sql = "SELECT `id`, {$fieldExpr}, {$actorExpr}, `created_at`{$extra} "
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE (`module_name` = :mod OR `module_name` = :qmod) AND `record_id` = :rid"
             . "{$saClause}{$profClause}{$hdSuffix} ORDER BY `id` DESC LIMIT 60";
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params), self::MOD_AUDIT, $context, $guard
        );

        return array_map($this->formatter->formatAudit(...), array_values(array_filter(
            $rows,
            static fn(array $r): bool => trim((string) ($r['field_key'] ?? '')) === ''
                || $guard->canField($context, $mod, trim((string) ($r['field_key'] ?? '')), 'read')
        )));
    }

    /** @param array<string, mixed> $cols @param list<string> $optional */
    public function buildOptionalSelectList(array $cols, array $optional, ?string $table = null): string
    {
        $coOwners = $table !== null && $this->pdo !== null
            ? (new CoOwnerSnapshotColumn())->expressionForTable(
                $this->pdo, $table, SqlIdentifierValidator::quote($table)
            ) : null;
        $parts = [];
        foreach ($optional as $col) {
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $parts[] = $coOwners;
            } elseif (isset($cols[$col])) {
                $parts[] = SqlIdentifierValidator::quote($col);
            }
        }

        return $parts !== [] ? (', ' . implode(', ', $parts)) : '';
    }

    /** @return list<string> @param list<string> $exclude */
    private function securityColumnsExcept(array $exclude = []): array
    {
        return array_values(array_diff(RecordSecurityRowReader::SECURITY_COLUMNS, ['id', ...$exclude]));
    }

    /** @return array<string, mixed> */
    private function getTableColumns(?string $table): array
    {
        return ($table !== null && $this->pdo !== null)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table) : [];
    }

    /** @param array<string, mixed> $cols @param array<string, mixed> $params */
    private function buildSqlProfileFieldClause(
        string $prefix, string $table, string $mod, array $cols, PermissionContext $ctx, array &$params
    ): string {
        $pfTbl = $this->findTierTable($prefix . 'core_profile_fields');
        if (!isset($cols['field_key']) || $pfTbl === null || $ctx->isSuperuser || ($ctx->actorProfileId ?? 0) <= 0) {
            return '';
        }
        $params[':pf_id'] = (int) $ctx->actorProfileId;
        $params[':pf_mod'] = $mod;
        $qPf = SqlIdentifierValidator::quote($pfTbl);
        $qTbl = SqlIdentifierValidator::quote($table);

        return " AND (`field_key` IS NULL OR `field_key` = '' OR NOT EXISTS (SELECT 1 FROM {$qPf} pf "
            . "WHERE pf.`profile_id` = :pf_id AND pf.`module_name` = :pf_mod "
            . "AND pf.`field_key` = {$qTbl}.`field_key` AND pf.`permission` = 'hide'))";
    }

    private function findTierTable(string $tableName): ?string
    {
        return ($this->pdo !== null && SqlIdentifierValidator::isValid($tableName)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== []) ? $tableName : null;
    }

    /** @param array<string, mixed> $row */
    private function canMutateRow(
        array $row, string $mod, bool $canActEdit, PermissionContext $ctx, PermissionGuard $guard
    ): bool {
        return $canActEdit && (int) ($row['is_locked'] ?? 0) !== 1
            && $guard->canRecord($ctx, $row + ['module_name' => $mod], 'edit');
    }

    /** @param array<int|string, mixed> $params @return list<array<string, mixed>> */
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
