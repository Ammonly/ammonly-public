<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Workspace\Start\Comments\Domain\Model\Comment;
use App\Modules\Workspace\Start\Comments\Domain\Model\CommentFilterScope;
use PDO;

/**
 * Builds parameterized, identifier-quoted SQL statements for comment stream queries and persistence.
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class CommentStreamQueryBuilder
{
    private string $safeCommentsTable;
    private string $safeUsersTable;

    public function __construct(
        private PDO $pdo,
        private string $tableComments,
        string $tableUsers,
        private CommentHierarchyQueryHelper $queryHelper,
    ) {
        $this->safeCommentsTable = SqlIdentifierValidator::quote($this->tableComments);
        $this->safeUsersTable = SqlIdentifierValidator::quote($tableUsers);
    }

    public function getSafeCommentsTable(): string
    {
        return $this->safeCommentsTable;
    }

    public function getSelectCommentsBase(): string
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->tableComments);
        $originCols = isset($cols['author_display_name'], $cols['author_origin_type'])
            ? 'c.author_display_name, c.author_origin_type, '
            : '';

        return 'SELECT c.id, c.parent_id, c.content, c.is_pinned, c.is_verified, '
            . 'c.target_module, c.target_record_id, c.related_party_ref, c.company_id, '
            . 'c.partner_id, c.contact_id, c.process_ref, c.project_id, c.contract_id, '
            . 'c.subprocess_ref, c.ticket_id, c.task_id, c.stage_id, c.owner, '
            . $originCols
            . 'c.created_at, c.updated_at, u.username, u.first_name, u.last_name '
            . 'FROM ' . $this->safeCommentsTable . ' c '
            . 'LEFT JOIN ' . $this->safeUsersTable . ' u ON u.id = c.owner';
    }

    public function buildStreamSelectSql(string $module, CommentFilterScope $scope): string
    {
        $whereSql = $this->queryHelper->buildHierarchyWhereClause($module);
        $scopeSql = $this->queryHelper->buildScopeCondition($scope);

        return $this->getSelectCommentsBase()
            . ' WHERE c.special_access = ' . SpecialAccess::AVAILABLE . ' AND (' . $whereSql . ') ' . $scopeSql
            . ' ORDER BY c.is_pinned DESC, c.created_at DESC, c.id DESC'
            . ' LIMIT :limit OFFSET :offset';
    }

    public function buildScopeSummaryRowsSql(string $module, ?CommentFilterScope $scope = null): string
    {
        $whereSql = $this->queryHelper->buildHierarchyWhereClause($module);
        $scopeSql = $scope !== null ? $this->queryHelper->buildScopeCondition($scope) : '';

        return 'SELECT c.id, c.target_module, c.target_record_id, c.owner, c.is_pinned, c.is_verified '
            . 'FROM ' . $this->safeCommentsTable . ' c '
            . 'WHERE c.special_access = ' . SpecialAccess::AVAILABLE . ' AND (' . $whereSql . ') ' . $scopeSql;
    }

    public function buildInsertSql(): string
    {
        return 'INSERT INTO ' . $this->safeCommentsTable . ' (parent_id, content, is_pinned, is_verified, '
            . 'target_module, target_record_id, related_party_ref, company_id, partner_id, contact_id, '
            . 'process_ref, project_id, contract_id, subprocess_ref, ticket_id, task_id, stage_id, owner, '
            . 'created_at, updated_at, special_access) VALUES (:parent_id, :content, :is_pinned, :is_verified, '
            . ':target_module, :target_record_id, :related_party_ref, :company_id, :partner_id, :contact_id, '
            . ':process_ref, :project_id, :contract_id, :subprocess_ref, :ticket_id, :task_id, :stage_id, :owner, '
            . ':created_at, :updated_at, 1)';
    }

    public function buildUpdateSql(): string
    {
        return 'UPDATE ' . $this->safeCommentsTable . ' SET '
            . 'parent_id = :parent_id, content = :content, is_pinned = :is_pinned, is_verified = :is_verified, '
            . 'target_module = :target_module, target_record_id = :target_record_id, '
            . 'related_party_ref = :related_party_ref, company_id = :company_id, partner_id = :partner_id, '
            . 'contact_id = :contact_id, process_ref = :process_ref, project_id = :project_id, '
            . 'contract_id = :contract_id, subprocess_ref = :subprocess_ref, ticket_id = :ticket_id, '
            . 'task_id = :task_id, stage_id = :stage_id, owner = :owner, updated_at = :updated_at '
            . 'WHERE id = :id AND special_access = ' . SpecialAccess::AVAILABLE;
    }

    /** @return array<string, mixed> */
    public function extractInsertParams(Comment $comment): array
    {
        return $this->extractSharedParams($comment) + [':created_at' => $comment->createdAt];
    }

    /** @return array<string, mixed> */
    public function extractUpdateParams(Comment $comment): array
    {
        return $this->extractSharedParams($comment) + [':id' => $comment->id];
    }

    /** @return array<string, mixed> */
    private function extractSharedParams(Comment $comment): array
    {
        return [
            ':parent_id'         => $comment->parentId,
            ':content'           => $comment->content,
            ':is_pinned'         => $comment->isPinned ? 1 : 0,
            ':is_verified'       => $comment->isVerified ? 1 : 0,
            ':target_module'     => $comment->targetModule,
            ':target_record_id'  => $comment->targetRecordId,
            ':related_party_ref' => $comment->relatedPartyRef,
            ':company_id'        => $comment->companyId,
            ':partner_id'        => $comment->partnerId,
            ':contact_id'        => $comment->contactId,
            ':process_ref'       => $comment->processRef,
            ':project_id'        => $comment->projectId,
            ':contract_id'       => $comment->contractId,
            ':subprocess_ref'    => $comment->subprocessRef,
            ':ticket_id'         => $comment->ticketId,
            ':task_id'           => $comment->taskId,
            ':stage_id'          => $comment->stageId,
            ':owner'             => $comment->owner,
            ':updated_at'        => $comment->updatedAt,
        ];
    }
}
