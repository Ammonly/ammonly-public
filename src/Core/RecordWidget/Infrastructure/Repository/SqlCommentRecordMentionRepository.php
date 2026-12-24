<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;
use PDOException;

/**
 * SQL repository resolving `#record` mention targets across active tier tables and persisting
 * reverse mention links in `{prefix}mod_comments_records_mentions`.
 */
final readonly class SqlCommentRecordMentionRepository
{
    private const array MATCH_COLUMNS = [
        'name', 'subject', 'title', 'project_name', 'stage_name', 'task_name',
        'invoice_number', 'quote_number', 'order_number', 'contract_no', 'contract_number',
        'ticket_no', 'opportunity_number', 'document_name', 'product_name', 'service_name',
    ];

    public function __construct(private PDO $pdo)
    {
    }

    /** @return list<array<string, mixed>> */
    public function fetchModuleCatalogRows(string $modTable): array
    {
        if (!SqlTableSchemaHelper::tableExists($this->pdo, $modTable)) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $modTable);
        $sel = ['`name`'];
        foreach (['table_name', 'type', 'is_active', 'special_access'] as $c) {
            if (isset($cols[$c])) {
                $sel[] = SqlIdentifierValidator::quote($c);
            }
        }
        $sql = 'SELECT ' . implode(', ', $sel) . ' FROM ' . SqlIdentifierValidator::quote($modTable);

        try {
            $stmt = $this->pdo->query($sql);

            return $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            error_log('[SqlCommentRecordMentionRepository::fetchModuleCatalogRows] ' . $e->getMessage());

            return [];
        }
    }

    public function findMatchingRecordIdInTable(string $table, string $exact, string $spaced): int
    {
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $clauses = $this->buildTitleMatchClauses($cols);
        if ($clauses === []) {
            return 0;
        }

        $saSql = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $sql = 'SELECT `id` FROM ' . SqlIdentifierValidator::quote($table)
            . ' WHERE (' . implode(' OR ', $clauses) . ')' . $saSql . ' ORDER BY `id` DESC LIMIT 1';
        $foundId = 0;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':t_exact' => $exact, ':t_spaced' => $spaced]);
            $val = $stmt->fetchColumn();
            $foundId = ($val !== false && $val !== null) ? (int) $val : 0;
        } catch (PDOException $e) {
            error_log('[SqlCommentRecordMentionRepository::findMatchingRecordIdInTable] ' . $e->getMessage());
        }

        return $foundId;
    }

    /** @param list<array{target_module: string, target_record_id: int, token: string}> $targets */
    public function replaceMentionRows(string $mentionsTable, int $commentId, array $targets): void
    {
        $qTable = SqlIdentifierValidator::quote($mentionsTable);
        try {
            $this->pdo->prepare("DELETE FROM {$qTable} WHERE `comment_id` = :cid")->execute([':cid' => $commentId]);
            if ($targets === []) {
                return;
            }
            $ins = $this->pdo->prepare(
                "INSERT INTO {$qTable} (`comment_id`, `target_module`, `target_record_id`, `mention_token`) "
                . 'VALUES (:cid, :tmod, :trid, :tok)'
            );
            foreach ($targets as $t) {
                $ins->execute([
                    ':cid'  => $commentId,
                    ':tmod' => $t['target_module'],
                    ':trid' => $t['target_record_id'],
                    ':tok'  => mb_substr($t['token'], 0, 191),
                ]);
            }
        } catch (PDOException $e) {
            error_log('[SqlCommentRecordMentionRepository::replaceMentionRows] ' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $cols
     * @return list<string>
     */
    private function buildTitleMatchClauses(array $cols): array
    {
        $clauses = [];
        foreach (self::MATCH_COLUMNS as $cand) {
            if (isset($cols[$cand])) {
                $qCol = SqlIdentifierValidator::quote($cand);
                $clauses[] = "({$qCol} = :t_exact OR {$qCol} = :t_spaced)";
            }
        }
        if (isset($cols['first_name'], $cols['last_name'])) {
            $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
            $clauses[] = $isSqlite
                ? "(TRIM(COALESCE(`first_name`, '') || ' ' || COALESCE(`last_name`, '')) = :t_spaced)"
                : "(CONCAT_WS(' ', `first_name`, `last_name`) = :t_spaced)";
        }

        return $clauses;
    }
}
