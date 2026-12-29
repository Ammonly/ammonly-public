<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * SQL Repository for User-Scoped Background Task Queue Feeds and Completion Bell Notifications.
 */
final readonly class SqlUserTaskQueueRepository
{
    public const array EXCLUDED_INTERNAL_JOB_TYPES = [
        'audit_cleanup',
        'session_cleanup',
        'dav_push_calendar',
        'dav_push_contact',
        'dav_push_ticket',
    ];

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo,
        string $tablePrefix,
    ) {
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
    }

    public function countActiveTasksForUser(int $userId): int
    {
        $rawTable = $this->tablePrefix . 'mod_queue_records';
        if ($userId <= 0 || $this->pdo === null || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return 0;
        }
        $quoted = SqlIdentifierValidator::quote($rawTable);
        $excluded = $this->buildExcludedJobTypesClause();
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$quoted} "
            . 'WHERE `special_access` = 1 '
            . "AND `status` IN ('pending', 'running', 'processing', 'queued_control_plane') "
            . $excluded['sql']
            . 'AND (`owner` = :owner_uid OR `created_by` = :creator_uid)'
        );
        $stmt->execute([':owner_uid' => $userId, ':creator_uid' => $userId] + $excluded['params']);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchRecentTasksForUser(int $userId, int $limit): array
    {
        $rawTable = $this->tablePrefix . 'mod_queue_records';
        if ($userId <= 0 || $this->pdo === null || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return [];
        }
        $clampedLimit = max(1, min(50, $limit));
        $quoted = SqlIdentifierValidator::quote($rawTable);
        $resultCol = SqlTableSchemaHelper::hasColumn($this->pdo, $rawTable, 'result_url')
            ? ', `result_url`'
            : '';
        $excluded = $this->buildExcludedJobTypesClause();
        $activeList = "'pending', 'running', 'processing', 'queued_control_plane'";
        $sql = "SELECT `id`, `job_type`, `label`, `status`, `progress_percent`, `processed_items`, "
            . "`total_items`, `error_message`{$resultCol}, `created_at`, `started_at`, "
            . '`completed_at`, `failed_at` '
            . "FROM {$quoted} "
            . 'WHERE `special_access` = 1 '
            . $excluded['sql']
            . 'AND (`owner` = :owner_uid OR `created_by` = :creator_uid) '
            . "ORDER BY CASE WHEN `status` IN ({$activeList}) THEN 0 ELSE 1 END ASC, `id` DESC "
            . "LIMIT {$clampedLimit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':owner_uid' => $userId, ':creator_uid' => $userId] + $excluded['params']);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array{sql: string, params: array<string, string>}
     */
    private function buildExcludedJobTypesClause(): array
    {
        $placeholders = [];
        $params = [];
        foreach (self::EXCLUDED_INTERNAL_JOB_TYPES as $idx => $jobType) {
            $key = ':excl_' . $idx;
            $placeholders[] = $key;
            $params[$key] = $jobType;
        }

        return [
            'sql'    => 'AND `job_type` NOT IN (' . implode(', ', $placeholders) . ') ',
            'params' => $params,
        ];
    }

    /**
     * @param array<string, mixed> $candidate
     */
    public function insertPrivateBellNotification(array $candidate): int
    {
        $rawTable = $this->tablePrefix . 'mod_notifications_records';
        if ($this->pdo === null || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return 0;
        }
        $availableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        $insertCols = [];
        $params = [];
        foreach ($candidate as $col => $val) {
            if (isset($availableCols[$col]) || in_array($col, $availableCols, true)) {
                $insertCols[] = $col;
                $params[':' . $col] = $val;
            }
        }
        if ($insertCols === []) {
            return 0;
        }

        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $colSql = implode(', ', array_map(
            static fn(string $c): string => SqlIdentifierValidator::quote($c),
            $insertCols
        ));
        $phSql = implode(', ', array_map(static fn(string $c): string => ':' . $c, $insertCols));

        $stmt = $this->pdo->prepare("INSERT INTO {$quotedTable} ({$colSql}) VALUES ({$phSql})");
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }
}
