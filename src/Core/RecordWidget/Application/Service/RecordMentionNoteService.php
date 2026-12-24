<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Handles quick timeline note creation, `@username` mention extraction, autocomplete,
 * and automatic notification dispatch strictly within the active tier (`{$prefix}mod_*_records`)
 * enforcing authenticated `PermissionContext`, `SecurityFilterClauseBuilder`, and Helpdesk `company_id` isolation.
 *
 * @package App\Core\RecordWidget\Application\Service
 */
final readonly class RecordMentionNoteService
{
    private const string COL_COMPANY_ID = 'company_id';

    private string $defaultPrefix;
    private RecordMentionUserScopeQuery $userScopeQuery;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $defaultPrefix = null,
        private ?PermissionGuard $guard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $this->defaultPrefix = TierPrefixResolver::explicitOrActive($defaultPrefix);
        $this->userScopeQuery = new RecordMentionUserScopeQuery($pdo, $securityFilterBuilder);
    }

    public function withGuard(PermissionGuard $guard): self
    {
        return new self($this->pdo, $this->defaultPrefix, $guard);
    }

    /**
     * Extracts normalized unique `@username` tokens from note content.
     *
     * @return list<string>
     */
    public function extractMentionedUsernames(string $content): array
    {
        if (preg_match_all('/(?:^|\s)@([a-zA-Z0-9._-]{2,64})\b/', $content, $matches) < 1) {
            return [];
        }

        return array_values(array_unique(array_map('strtolower', $matches[1])));
    }

    /**
     * Searches active users in the active tier for `@mention` autocomplete suggestions.
     * Fails closed when `$context` is null or unauthenticated, and enforces Helpdesk `company_id` isolation.
     *
     * @return list<array{id: int, username: string, display_name: string}>
     */
    public function autocompleteUsers(
        string $query,
        int $limit = 8,
        ?string $tablePrefix = null,
        ?PermissionContext $context = null,
        ?PermissionGuard $guard = null,
    ): array {
        if ($this->pdo === null || $context === null || !$context->isAuthenticated()) {
            return [];
        }

        return $this->userScopeQuery->autocompleteUsers(
            $this->resolveActivePrefix($tablePrefix),
            $query,
            $limit,
            $context,
            $guard ?? $this->guard
        );
    }

    /**
     * Persists a quick note with explicit authenticated `PermissionContext` and dispatches scoped `@mention` alerts.
     *
     * @return array{comment_id: int, notified_user_ids: list<int>}
     */
    public function addMentionNote(
        string $targetModule,
        int $recordId,
        string $content,
        PermissionContext $context,
        ?string $targetUrl = null,
        bool $isPinned = false,
        ?string $tablePrefix = null,
    ): array {
        return $this->postNoteWithMentions(
            $targetModule,
            $recordId,
            $content,
            $context,
            $targetUrl,
            $isPinned,
            $tablePrefix
        );
    }

    /**
     * Persists a quick note on `(targetModule, recordId)` and notifies `@mentioned` users in the active tier.
     * Fails closed whenever `$actor` is not an authenticated `PermissionContext`.
     *
     * @return array{comment_id: int, notified_user_ids: list<int>}
     */
    public function postNoteWithMentions(
        string $targetModule,
        int $recordId,
        string $content,
        int|PermissionContext $actor,
        ?string $targetUrl = null,
        bool $isPinned = false,
        ?string $tablePrefix = null,
    ): array {
        $clean = trim($content);
        $mod = strtolower(trim($targetModule));
        if (
            $this->pdo === null
            || $clean === ''
            || $mod === ''
            || $recordId <= 0
            || !($actor instanceof PermissionContext)
            || !$actor->isAuthenticated()
        ) {
            return ['comment_id' => 0, 'notified_user_ids' => []];
        }

        $prefix = $this->resolveActivePrefix($tablePrefix);
        $companyId = $this->resolveCommentCompanyId($prefix, $mod, $recordId, $actor);
        if ($companyId === false) {
            return ['comment_id' => 0, 'notified_user_ids' => []];
        }

        $actorUserId = $actor->getAuditActorUserId() > 0 ? $actor->getAuditActorUserId() : $actor->actorUserId;
        $commentId = $this->insertCommentRow($prefix, $mod, $recordId, $clean, $actorUserId, $isPinned, $companyId);
        if ($commentId > 0) {
            (new CommentRecordMentionSyncService($this->pdo, $this->guard))->syncForComment($prefix, [
                'comment_id'       => $commentId,
                'source_module'    => $mod,
                'source_record_id' => $recordId,
                'content'          => $clean,
            ], $actor);
        }
        if ($commentId > 0 && $actorUserId > 0) {
            (new RecordTimelineReadStateService($this->pdo, $prefix))
                ->markRead($mod, $recordId, $actorUserId, $prefix);
        }
        $usernames = $this->extractMentionedUsernames($clean);
        $notified = $usernames !== []
            ? $this->dispatchMentionNotifications($prefix, $usernames, $actor, $mod, $recordId, $clean, $targetUrl)
            : [];

        return ['comment_id' => $commentId, 'notified_user_ids' => $notified];
    }

    /**
     * Resolves `company_id` for inserted comment rows. Returns `false` when a Helpdesk actor lacks company isolation.
     */
    private function resolveCommentCompanyId(
        string $prefix,
        string $mod,
        int $recordId,
        PermissionContext $context,
    ): int|null|false {
        $actorCompany = ($context->actorCompanyId !== null && $context->actorCompanyId > 0)
            ? $context->actorCompanyId
            : null;
        $isHelpdesk = $prefix === AppTier::helpdesk()->prefix()
            || TierAccessPolicy::hasCompanyIsolationForContext($context);
        if (!$isHelpdesk || $actorCompany !== null) {
            return $actorCompany;
        }
        if ($this->guard === null || !$this->guard->canView($context, 'all_companies', $mod)) {
            return false;
        }

        return $this->fetchParentCompanyId($prefix, $mod, $recordId);
    }

    private function fetchParentCompanyId(string $prefix, string $mod, int $recordId): ?int
    {
        $table = $this->resolveTierTable($prefix . 'mod_' . $mod . '_records');
        if ($table === null || $this->pdo === null) {
            return null;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($cols[self::COL_COMPANY_ID])) {
            return null;
        }
        $row = SqlTableSchemaHelper::fetchRecordById($this->pdo, $table, $recordId);
        $cid = is_array($row) ? (int) ($row[self::COL_COMPANY_ID] ?? 0) : 0;

        return $cid > 0 ? $cid : null;
    }

    private function insertCommentRow(
        string $prefix,
        string $mod,
        int $recordId,
        string $content,
        int $actorUserId,
        bool $isPinned,
        ?int $companyId,
    ): int {
        $cmmTable = $this->resolveTierTable($prefix . 'mod_comments_records');
        if ($cmmTable === null || $this->pdo === null) {
            return 0;
        }

        $now = gmdate('Y-m-d H:i:s');
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $cmmTable);
        $data = [
            'content'            => $content,
            'is_pinned'          => $isPinned ? 1 : 0,
            'target_module'      => $mod,
            'target_record_id'   => $recordId,
            self::COL_COMPANY_ID => $companyId,
            'is_active'          => 1,
            'owner'              => $actorUserId,
            'created_by'         => $actorUserId,
            'created_at'         => $now,
            'special_access'     => 1,
        ];

        return $this->insertSchemaAwareRow($cmmTable, $cols, $data, 'insertCommentRow');
    }

    /**
     * @param list<string> $usernames
     * @return list<int>
     */
    private function dispatchMentionNotifications(
        string $prefix,
        array $usernames,
        PermissionContext $context,
        string $mod,
        int $recordId,
        string $content,
        ?string $targetUrl,
    ): array {
        $ntfTable = $this->resolveTierTable($prefix . 'mod_notifications_records');
        if ($ntfTable === null || $this->pdo === null) {
            return [];
        }

        $actorUserId = $context->getAuditActorUserId() > 0 ? $context->getAuditActorUserId() : $context->actorUserId;
        $url = $this->sanitizeTargetUrl($targetUrl, "/{$mod}/{$recordId}");
        $now = gmdate('Y-m-d H:i:s');
        $ntfCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $ntfTable);
        $userIds = $this->userScopeQuery->findMentionableUserIds($prefix, $usernames, $context, $this->guard);
        $notified = [];

        foreach ($userIds as $uid) {
            if ($uid === $actorUserId) {
                continue;
            }
            $row = [
                'title'              => sprintf('Mention in %s #%d', $mod, $recordId),
                'type'               => 'mention',
                'message'            => mb_substr($content, 0, 240),
                'target_url'         => $url,
                'is_read'            => 0,
                self::COL_COMPANY_ID => $context->actorCompanyId,
                'owner'              => $uid,
                'created_by'         => $actorUserId,
                'created_at'         => $now,
                'special_access'     => 1,
            ];
            $this->insertSchemaAwareRow($ntfTable, $ntfCols, $row, 'dispatchMentionNotifications');
            $notified[] = $uid;
        }

        return $notified;
    }

    /**
     * @param array<string, mixed> $cols
     * @param array<string, mixed> $data
     */
    private function insertSchemaAwareRow(string $table, array $cols, array $data, string $context): int
    {
        $insertCols = array_values(array_filter(array_keys($data), static fn(string $c): bool => isset($cols[$c])));
        if ($insertCols === [] || $this->pdo === null) {
            return 0;
        }
        $colSql = implode(
            ', ',
            array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $insertCols)
        );
        $phSql = implode(', ', array_map(static fn(string $c): string => ':' . $c, $insertCols));
        $params = [];
        foreach ($insertCols as $c) {
            $params[':' . $c] = $data[$c];
        }

        try {
            $insSql = 'INSERT INTO ' . SqlIdentifierValidator::quote($table) . " ({$colSql}) VALUES ({$phSql})";
            $stmt = $this->pdo->prepare($insSql);
            $stmt->execute($params);

            return (int) $this->pdo->lastInsertId();
        } catch (PDOException $e) {
            error_log("[RecordMentionNoteService::{$context}] " . $e->getMessage());

            return 0;
        }
    }

    private function sanitizeTargetUrl(?string $targetUrl, string $fallbackUrl): string
    {
        if ($targetUrl === null || trim($targetUrl) === '') {
            return $fallbackUrl;
        }
        $normalized = SafeRedirectPathNormalizer::normalize($targetUrl, $fallbackUrl);

        return preg_match('#^/(?![/\\\\])#', $normalized) === 1 ? $normalized : $fallbackUrl;
    }

    private function resolveTierTable(string $tableName): ?string
    {
        if ($this->pdo === null || !SqlIdentifierValidator::isValid($tableName)) {
            return null;
        }

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName) !== [] ? $tableName : null;
    }

    private function resolveActivePrefix(?string $tablePrefix): string
    {
        $candidate = $tablePrefix !== null ? trim($tablePrefix) : '';

        return TierRegistry::isValidPrefix($candidate) ? $candidate : $this->defaultPrefix;
    }
}
