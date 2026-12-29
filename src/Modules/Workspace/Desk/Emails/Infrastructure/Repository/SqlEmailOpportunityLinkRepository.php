<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;

/**
 * SQL Repository managing CRM Sales Opportunity (`mod_opportunities_records`) candidate lookup
 * and `rel_opportunities_emails_records` M:M pivot bindings for Webmail associations.
 *
 * @package App\Modules\Workspace\Desk\Emails\Infrastructure\Repository
 */
final readonly class SqlEmailOpportunityLinkRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * Searches active CRM opportunities by number or subject.
     *
     * @param array<string, mixed> $securityParams
     * @return list<array{id: int, name: string, subtext: string, type: string}>
     */
    public function searchOpportunities(
        string $query,
        int $limit,
        string $securitySql = '',
        array $securityParams = [],
    ): array {
        $table = $this->tablePrefix . 'mod_opportunities_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($cols === []) {
            return [];
        }
        $term = SqlParameterSanitizer::likeContains($query);
        $params = [':q1' => $term, ':q2' => $term] + $securityParams;
        $accessPrefix = isset($cols['special_access']) ? '`r`.`special_access` = 1 AND ' : '';

        $sql = "SELECT `r`.`id`, `r`.`opportunity_number`, `r`.`subject` FROM `{$table}` `r` "
            . "WHERE {$accessPrefix}(`r`.`opportunity_number` LIKE :q1 OR `r`.`subject` LIKE :q2)"
            . "{$securitySql} LIMIT {$limit}";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
        } catch (Exception $e) {
            error_log('[SqlEmailOpportunityLinkRepository] Opportunity search skipped: ' . $e->getMessage());
            return [];
        }

        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $no = !empty($row['opportunity_number']) ? (string) $row['opportunity_number'] . ' ' : '';
            $results[] = [
                'id'      => (int) $row['id'],
                'name'    => $no . (string) ($row['subject'] ?? ''),
                'subtext' => 'Sales opportunity',
                'type'    => 'opportunity',
            ];
        }

        return $results;
    }

    /**
     * Finds the linked opportunity ID from `rel_opportunities_emails_records` if the pivot table exists.
     */
    public function findLinkedOpportunityId(int $emailId): ?int
    {
        $pivotTable = $this->tablePrefix . 'rel_opportunities_emails_records';
        if ($emailId <= 0 || !$this->hasPivotTable($pivotTable)) {
            return null;
        }

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `opportunity_id` FROM `{$pivotTable}` WHERE `email_id` = :eid LIMIT 1"
            );
            $stmt->execute([':eid' => $emailId]);
            $id = $stmt->fetchColumn();
            return ($id !== false && (int) $id > 0) ? (int) $id : null;
        } catch (Exception $e) {
            error_log('[SqlEmailOpportunityLinkRepository] Lookup skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Replaces any existing opportunity link for `$emailId` with `$opportunityId`.
     */
    public function linkOpportunity(int $emailId, int $opportunityId): void
    {
        $pivotTable = $this->tablePrefix . 'rel_opportunities_emails_records';
        if ($emailId <= 0 || $opportunityId <= 0 || !$this->hasPivotTable($pivotTable)) {
            return;
        }

        try {
            $delStmt = $this->pdo->prepare("DELETE FROM `{$pivotTable}` WHERE `email_id` = :eid");
            $delStmt->execute([':eid' => $emailId]);

            $insStmt = $this->pdo->prepare(
                "INSERT INTO `{$pivotTable}` (`opportunity_id`, `email_id`) VALUES (:oid, :eid)"
            );
            $insStmt->execute([':oid' => $opportunityId, ':eid' => $emailId]);
        } catch (Exception $e) {
            error_log('[SqlEmailOpportunityLinkRepository] Failed to link opportunity: ' . $e->getMessage());
        }
    }

    /**
     * Removes any opportunity pivot link for `$emailId`.
     */
    public function unlinkOpportunity(int $emailId): void
    {
        $pivotTable = $this->tablePrefix . 'rel_opportunities_emails_records';
        if ($emailId <= 0 || !$this->hasPivotTable($pivotTable)) {
            return;
        }

        try {
            $stmt = $this->pdo->prepare("DELETE FROM `{$pivotTable}` WHERE `email_id` = :eid");
            $stmt->execute([':eid' => $emailId]);
        } catch (Exception $e) {
            error_log('[SqlEmailOpportunityLinkRepository] Failed to unlink opportunity: ' . $e->getMessage());
        }
    }

    private function hasPivotTable(string $pivotTable): bool
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $pivotTable);
        return isset($cols['opportunity_id'], $cols['email_id']);
    }
}
