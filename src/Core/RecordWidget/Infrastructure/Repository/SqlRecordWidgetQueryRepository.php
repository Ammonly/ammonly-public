<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Domain\Repository\RecordWidgetQueryRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of `RecordWidgetQueryRepositoryInterface` strictly scoped to the active tier tables.
 *
 * @package App\Core\RecordWidget\Infrastructure\Repository
 */
final readonly class SqlRecordWidgetQueryRepository implements RecordWidgetQueryRepositoryInterface
{
    public function __construct(
        private PDO $pdo,
    ) {
    }

    public function markCalendarEventCompleted(string $calendarTable, int $eventId, string $nowUtc): bool
    {
        $cols = ($eventId > 0 && SqlIdentifierValidator::isValid($calendarTable))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $calendarTable)
            : [];
        if ($cols === []) {
            return false;
        }
        $sets = ['`status` = :status'];
        $params = [':status' => 'completed', ':id' => $eventId];
        if (isset($cols['updated_at'])) {
            $sets[] = '`updated_at` = :now';
            $params[':now'] = $nowUtc;
        }
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE ' . SqlIdentifierValidator::quote($calendarTable)
                . ' SET ' . implode(', ', $sets) . " WHERE `id` = :id{$saClause}"
            );

            return $stmt->execute($params);
        } catch (PDOException $e) {
            error_log('[SqlRecordWidgetQueryRepository::markCalendarEventCompleted] ' . $e->getMessage());

            return false;
        }
    }

    /** @param array<string, mixed> $data */
    public function insertSchemaAwareRow(string $table, array $data, string $logContext = 'RecordWidget'): int
    {
        $cols = SqlIdentifierValidator::isValid($table)
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        $insertCols = array_values(array_filter(array_keys($data), static fn(string $c): bool => isset($cols[$c])));
        if ($insertCols === []) {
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
            error_log("[SqlRecordWidgetQueryRepository::{$logContext}] " . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, mixed> */
    public function loadHealthScoreSettingsConfig(string $prefix): array
    {
        $setTable = $prefix . 'core_settings_records';
        $hasTable = SqlIdentifierValidator::isValid($setTable)
            && SqlTableSchemaHelper::getTableColumns($this->pdo, $setTable) !== [];
        if (!$hasTable) {
            return [];
        }

        $decoded = null;
        try {
            $stmt = $this->pdo->prepare(
                'SELECT `setting_value` FROM ' . SqlIdentifierValidator::quote($setTable)
                . " WHERE `setting_key` = 'process.health_score_config' LIMIT 1"
            );
            $stmt->execute();
            $decoded = json_decode((string) $stmt->fetchColumn(), true);
        } catch (PDOException $e) {
            error_log('[SqlRecordWidgetQueryRepository::loadHealthScoreSettingsConfig] ' . $e->getMessage());
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param list<string>         $usernames
     * @param array<string, mixed> $scopeParams
     * @return list<int>
     */
    public function findMentionableUserIds(
        string $usersTable,
        array $usernames,
        string $scopeSql,
        array $scopeParams,
    ): array {
        if ($usernames === [] || $scopeSql === '' || !SqlIdentifierValidator::isValid($usersTable)) {
            return [];
        }
        $params = $scopeParams;
        $placeholders = [];
        foreach (array_values($usernames) as $idx => $uname) {
            $ph = ':mn_u_' . $idx;
            $placeholders[] = $ph;
            $params[$ph] = $uname;
        }
        $inSql = implode(', ', $placeholders);
        $ids = [];

        try {
            $stmt = $this->pdo->prepare(
                'SELECT `u`.`id` FROM ' . SqlIdentifierValidator::quote($usersTable) . ' AS `u` '
                . "WHERE LOWER(`u`.`username`) IN ({$inSql}) AND {$scopeSql}"
            );
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $rawUid) {
                $uid = (int) $rawUid;
                if ($uid > 0) {
                    $ids[] = $uid;
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordWidgetQueryRepository::findMentionableUserIds] ' . $e->getMessage());
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $scopeParams
     * @return list<array{id: int, username: string, display_name: string}>
     */
    public function searchAutocompleteUsers(
        string $usersTable,
        string $likePattern,
        string $escapeSql,
        int $limit,
        string $scopeSql,
        array $scopeParams,
    ): array {
        if ($scopeSql === '' || !SqlIdentifierValidator::isValid($usersTable)) {
            return [];
        }
        $safeLim = max(1, min(20, $limit));
        $sql = 'SELECT `u`.`id`, `u`.`username`, `u`.`first_name`, `u`.`last_name` '
            . 'FROM ' . SqlIdentifierValidator::quote($usersTable) . ' AS `u` '
            . 'WHERE ' . $scopeSql . ' AND ('
            . "LOWER(`u`.`username`) LIKE :q1{$escapeSql} "
            . "OR LOWER(`u`.`first_name`) LIKE :q2{$escapeSql} "
            . "OR LOWER(`u`.`last_name`) LIKE :q3{$escapeSql}"
            . ") ORDER BY `u`.`username` ASC LIMIT {$safeLim}";
        $params = [':q1' => $likePattern, ':q2' => $likePattern, ':q3' => $likePattern] + $scopeParams;
        $results = [];

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $full = trim(((string) ($r['first_name'] ?? '')) . ' ' . ((string) ($r['last_name'] ?? '')));
                $results[] = [
                    'id'           => (int) ($r['id'] ?? 0),
                    'username'     => (string) ($r['username'] ?? ''),
                    'display_name' => $full !== '' ? $full : (string) ($r['username'] ?? ''),
                ];
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordWidgetQueryRepository::searchAutocompleteUsers] ' . $e->getMessage());
        }

        return $results;
    }
}
