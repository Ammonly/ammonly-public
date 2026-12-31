<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\{CoOwnerSnapshotColumn, RecordSecurityRowReader};
use App\Core\Engine\Application\Service\RecordEmailAccessPolicy;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Domain\Repository\RecordTimelineQueryRepositoryInterface;
use App\Core\RecordWidget\Infrastructure\Repository\SqlRecordTimelineQueryRepository;
use PDO;

/** Loads security-scoped timeline entries strictly within the active tier with SQL-level CBAC enforcement. */
final readonly class RecordTimelineSourceLoader
{
    private const string SQL_FROM = 'FROM ';
    private const string MOD_COMMENTS = 'comments';
    private const string MOD_CALENDAR = 'calendar';
    private const string MOD_CHECKLIST = 'checklist';
    private const string MOD_EMAILS = 'emails';
    private const string MOD_DOCUMENTS = 'documents';
    private ?PDO $pdo;
    private ?RecordTimelineQueryRepositoryInterface $queryRepository;
    private RecordTimelineSecurityFilter $securityFilter;
    private RecordTimelineEntryFormatter $formatter;
    private RecordTimelineAuditLoader $auditLoader;
    private TimelinePicklistIconResolver $iconResolver;

    public function __construct(
        PDO|RecordTimelineQueryRepositoryInterface|null $pdo = null,
        ?RecordTimelineSecurityFilter $securityFilter = null,
        ?RecordTimelineEntryFormatter $formatter = null,
        ?RecordTimelineAuditLoader $auditLoader = null,
        ?RecordTimelineQueryRepositoryInterface $queryRepository = null,
        ?TimelinePicklistIconResolver $iconResolver = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->queryRepository = $queryRepository ?? (
            $pdo instanceof PDO ? new SqlRecordTimelineQueryRepository($pdo) : $pdo
        );
        $this->securityFilter = $securityFilter ?? new RecordTimelineSecurityFilter();
        $this->formatter = $formatter ?? new RecordTimelineEntryFormatter();
        $this->auditLoader = $auditLoader ?? new RecordTimelineAuditLoader(
            $this->pdo, $this->securityFilter, $this->formatter, queryRepository: $this->queryRepository
        );
        $this->iconResolver = $iconResolver ?? new TimelinePicklistIconResolver();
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
        $hdSuffix = $table !== null ? $this->securityFilter->buildHelpdeskCompanySuffix(
            $prefix, $cols, self::MOD_COMMENTS, $context, $guard, $params
        ) : null;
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
        $hideCols = $this->buildUnreadableColumnMask($context, $guard, self::MOD_COMMENTS, [
            'content' => ['content'], 'is_pinned' => ['is_pinned'],
        ]);

        return array_map(
            fn(array $r): array => $this->formatter->formatComment(
                array_diff_key($r, $hideCols)
                + ['_can_edit_entry' => $this->canMutateRow($r, self::MOD_COMMENTS, $canActEdit, $context, $guard)]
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
        $hidden = $this->buildUnreadableColumnMask($context, $guard, self::MOD_CALENDAR, [
            'description' => ['description'], 'location' => ['location'], 'event_type' => ['event_type'],
        ]);
        $iconMap = $this->iconResolver->resolveFieldIconMap(
            $this->pdo, $prefix, self::MOD_CALENDAR, 'event_type', $context, $guard
        );
        $canActEdit = $guard->canAction($context, 'edit', self::MOD_CALENDAR);

        return array_map(fn(array $r): array => $this->formatter->formatCalendar(
            array_diff_key($r, $hidden) + [
                '_can_edit_entry' => $this->canMutateRow($r, self::MOD_CALENDAR, $canActEdit, $context, $guard),
                '_type_icon'      => $iconMap[strtolower(trim((string) ($r['event_type'] ?? '')))] ?? '',
            ]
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
        $hdSuffix = $table !== null ? $this->securityFilter->buildHelpdeskCompanySuffix(
            $prefix, $cols, self::MOD_CHECKLIST, $context, $guard, $params
        ) : null;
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
        $hideCols = $this->buildUnreadableColumnMask($context, $guard, self::MOD_CHECKLIST, [
            'name' => ['item_title_snapshot'], 'completion_note' => ['completion_note'],
        ]);

        return array_map(
            fn(array $r): array => $this->formatter->formatChecklist(array_diff_key($r, $hideCols)),
            $rows
        );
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
        $scopedCtx = ($context->ownerScopeEnabled || PermissionGuard::hasSuperuserCapability($context))
            ? $context
            : new PermissionContext(
                $context->actorUserId, $context->actorIp, false, true, $context->requestId,
                $context->actorStructureIds, $context->actorProfileId, $context->realUserId,
                $context->realUserName, $context->actorTierId, $context->actorCompanyId,
                $context->actorAccessId, $context->actorStructureId, $context->actorParentId, $context->actorEmail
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
        $iconMap = $this->iconResolver->resolveFieldIconMap(
            $this->pdo, $prefix, self::MOD_EMAILS, 'direction', $context, $guard
        );
        $hideEmail = $this->buildUnreadableColumnMask($context, $guard, self::MOD_EMAILS, [
            'subject' => ['subject'], 'from_email' => ['from_email', 'from_name'],
            'to_email' => ['to_email'], 'cc' => ['cc', 'cc_email'],
            'direction' => ['direction'], 'body_html' => ['body_html', 'body_text'],
        ]);

        return array_map(
            fn(array $r): array => $this->formatter->formatEmail(
                array_diff_key($r, $hideEmail)
                + ['_type_icon' => $iconMap[strtolower(trim((string) ($r['direction'] ?? '')))] ?? '']
            ),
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
            'document_type', 'document_status', 'current_version', 'extension', 'link_url', 'expiry_date',
            'description', 'created_by', 'owner', 'updated_at',
            ...$this->securityColumnsExcept(['created_by', 'owner']),
        ];
        $extra = $this->buildOptionalSelectList($cols, array_values(array_unique($optCols)), $table);
        $sql = 'SELECT `id`, `document_name`, `created_at`' . $extra . ' '
             . self::SQL_FROM . SqlIdentifierValidator::quote($table)
             . " WHERE ({$matchClause}) AND `special_access` = 1{$hdSuffix} "
             . 'ORDER BY `id` DESC LIMIT 60';
        $rows = $this->securityFilter->filterAuthorizedRows(
            $this->safeFetchAll($sql, $params), self::MOD_DOCUMENTS, $context, $guard
        );
        $hideCols = $this->buildUnreadableColumnMask($context, $guard, self::MOD_DOCUMENTS, [
            'description' => ['description'], 'link_url' => ['link_url'], 'document_type' => ['document_type'],
        ]);
        $iconMap = $this->iconResolver->resolveFieldIconMap(
            $this->pdo, $prefix, self::MOD_DOCUMENTS, 'document_type', $context, $guard
        );
        $canActEdit = $guard->canAction($context, 'edit', self::MOD_DOCUMENTS);

        return array_map(
            fn(array $r): array => $this->formatter->formatDocument(
                array_diff_key($r, $hideCols) + [
                    '_can_edit_entry' => $this->canMutateRow($r, self::MOD_DOCUMENTS, $canActEdit, $context, $guard),
                    '_type_icon'      => $iconMap[strtolower(trim((string) ($r['document_type'] ?? '')))] ?? '',
                ]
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
        if ($relTable !== null && $modTable !== null && $this->queryRepository !== null) {
            $modId = $this->queryRepository->findModuleIdByName($modTable, $mod);
            if ($modId > 0) {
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
        return $this->auditLoader->loadEntries($prefix, $mod, $recordId, $context, $guard);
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

    private function findTierTable(string $tableName): ?string
    {
        return ($this->pdo !== null && SqlIdentifierValidator::isValid($tableName)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== []) ? $tableName : null;
    }

    /** @param array<string, list<string>> $fieldToColumns @return array<string, true> */
    private function buildUnreadableColumnMask(
        PermissionContext $ctx, PermissionGuard $guard, string $mod, array $fieldToColumns,
    ): array {
        $masked = [];
        foreach ($fieldToColumns as $fieldKey => $cols) {
            if (!$guard->canField($ctx, $mod, $fieldKey, 'read')) {
                foreach ($cols as $col) {
                    $masked[$col] = true;
                }
            }
        }
        return $masked;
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
        if ($this->queryRepository === null || trim($sql) === '') {
            return [];
        }

        return $this->queryRepository->fetchTimelineRows($sql, $params);
    }
}
