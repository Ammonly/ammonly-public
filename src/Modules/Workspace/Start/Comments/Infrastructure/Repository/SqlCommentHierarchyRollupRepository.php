<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Start\Comments\Domain\Repository\CommentHierarchyRollupRepositoryInterface;
use PDO;

/**
 * SQL repository resolving upward parent hierarchy foreign keys for active records (`special_access = 1`).
 *
 * @package App\Modules\Workspace\Start\Comments\Infrastructure\Repository
 */
final readonly class SqlCommentHierarchyRollupRepository implements CommentHierarchyRollupRepositoryInterface
{
    private const string WHERE_ID_CLAUSE = ' WHERE id = :id';

    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = ($tablePrefix !== null && $tablePrefix !== '')
            ? $tablePrefix
            : (new TierPrefixResolver(pdo: $this->pdo))->resolvePrefix('comments');
        SqlIdentifierValidator::assertIdentifier($resolvedPrefix . 'mod_comments_records', 'table');
        $this->tablePrefix = $resolvedPrefix;
    }

    /** {@inheritdoc} */
    public function findContactOrganization(int $contactId): ?string
    {
        $table = $this->tablePrefix . 'mod_contacts_records';
        $safeTable = SqlIdentifierValidator::quote($table);
        $accessSql = $this->specialAccessClause($table);
        $stmt = $this->pdo->prepare(
            'SELECT organizations FROM ' . $safeTable . self::WHERE_ID_CLAUSE . $accessSql
        );
        $stmt->execute([':id' => $contactId]);
        $val = $stmt->fetchColumn();

        return is_string($val) && $val !== '' ? $val : null;
    }

    /** {@inheritdoc} */
    public function findContactBridgeCompanyId(int $contactId): ?int
    {
        $table = $this->tablePrefix . 'rel_companies_contacts_records';
        $safeTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare('SELECT company_id FROM ' . $safeTable . ' WHERE contact_id = :id LIMIT 1');
        $stmt->execute([':id' => $contactId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && $val !== null && (int) $val > 0) ? (int) $val : null;
    }

    /** {@inheritdoc} */
    public function findContactBridgePartnerId(int $contactId): ?int
    {
        $table = $this->tablePrefix . 'rel_partners_contacts_records';
        $safeTable = SqlIdentifierValidator::quote($table);
        $stmt = $this->pdo->prepare('SELECT partner_id FROM ' . $safeTable . ' WHERE contact_id = :id LIMIT 1');
        $stmt->execute([':id' => $contactId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && $val !== null && (int) $val > 0) ? (int) $val : null;
    }

    /** {@inheritdoc} */
    public function findProjectHierarchyRow(int $projectId): ?array
    {
        return $this->fetchSingleRow('mod_projects_records', 'company_id, contract_id, relation_ref', $projectId);
    }

    /** {@inheritdoc} */
    public function findContractHierarchyRow(int $contractId): ?array
    {
        $table = $this->tablePrefix . 'mod_contracts_records';
        $cols = SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'partner_id')
            ? 'company_id, partner_id, contact_id'
            : 'company_id, contact_id';

        return $this->fetchSingleRow('mod_contracts_records', $cols, $contractId);
    }

    /** {@inheritdoc} */
    public function findTicketHierarchyRow(int $ticketId): ?array
    {
        return $this->fetchSingleRow('mod_tickets_records', 'company_id, contract_id', $ticketId);
    }

    /** {@inheritdoc} */
    public function findTaskHierarchyRow(int $taskId): ?array
    {
        return $this->fetchSingleRow('mod_project_tasks_records', 'stage_id, project_id', $taskId);
    }

    /** {@inheritdoc} */
    public function findStageProjectId(int $stageId): ?int
    {
        $table = $this->tablePrefix . 'mod_project_stages_records';
        $safeTable = SqlIdentifierValidator::quote($table);
        $accessSql = $this->specialAccessClause($table);
        $stmt = $this->pdo->prepare(
            'SELECT project_id FROM ' . $safeTable . self::WHERE_ID_CLAUSE . $accessSql
        );
        $stmt->execute([':id' => $stageId]);
        $val = $stmt->fetchColumn();

        return ($val !== false && $val !== null && (int) $val > 0) ? (int) $val : null;
    }

    /** @return array<string, mixed>|null */
    private function fetchSingleRow(string $tableSuffix, string $columnsSql, int $id): ?array
    {
        $table = $this->tablePrefix . $tableSuffix;
        $safeTable = SqlIdentifierValidator::quote($table);
        $accessSql = $this->specialAccessClause($table);
        $stmt = $this->pdo->prepare(
            'SELECT ' . $columnsSql . ' FROM ' . $safeTable . self::WHERE_ID_CLAUSE . $accessSql
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function specialAccessClause(string $table): string
    {
        return SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'special_access')
            ? ' AND special_access = ' . SpecialAccess::AVAILABLE
            : '';
    }
}
