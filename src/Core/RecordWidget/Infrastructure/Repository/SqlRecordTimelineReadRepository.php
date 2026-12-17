<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordWidget\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Repository\RecordCompanionTableResolver;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\RecordWidget\Domain\Repository\RecordTimelineReadRepositoryInterface;
use PDO;
use PDOException;

/**
 * SQL implementation of per-module `{records_table}_reads` watermark storage and timeline calendar date mutations.
 */
final readonly class SqlRecordTimelineReadRepository implements RecordTimelineReadRepositoryInterface
{
    public function __construct(private ?PDO $pdo = null)
    {
    }

    public function fetchWatermark(string $prefix, string $moduleName, int $recordId, int $userId): ?string
    {
        $target = ($this->pdo !== null && $moduleName !== '' && $recordId > 0 && $userId > 0)
            ? RecordCompanionTableResolver::resolveReadsTarget($this->pdo, $prefix, $moduleName, null, false)
            : ['table' => null, 'isDedicated' => false];
        $table = $target['table'];
        if ($this->pdo === null || $table === null) {
            return null;
        }

        $quoted = SqlIdentifierValidator::quote($table);
        $sql = $target['isDedicated']
            ? "SELECT `last_read_at` FROM {$quoted} WHERE `record_id` = :rid AND `user_id` = :uid LIMIT 1"
            : "SELECT `last_read_at` FROM {$quoted} WHERE `module_name` = :mod "
                . 'AND `record_id` = :rid AND `user_id` = :uid LIMIT 1';
        $params = $target['isDedicated']
            ? [':rid' => $recordId, ':uid' => $userId]
            : [':mod' => $moduleName, ':rid' => $recordId, ':uid' => $userId];
        $result = null;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $val = $stmt->fetchColumn();
            $result = is_string($val) && trim($val) !== '' ? trim($val) : null;
        } catch (PDOException $e) {
            error_log('[SqlRecordTimelineReadRepository::fetchWatermark] ' . $e->getMessage());
        }

        return $result;
    }

    public function upsertWatermark(
        string $prefix,
        string $moduleName,
        int $recordId,
        int $userId,
        string $stamp,
    ): ?string {
        $target = ($this->pdo !== null && $moduleName !== '' && $recordId > 0 && $userId > 0)
            ? RecordCompanionTableResolver::resolveReadsTarget(
                $this->pdo,
                $prefix,
                $moduleName,
                null,
                !$this->pdo->inTransaction()
            )
            : ['table' => null, 'isDedicated' => false];
        $table = $target['table'];
        if ($this->pdo === null || $table === null) {
            return null;
        }

        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $quoted = SqlIdentifierValidator::quote($table);
        $sql = $this->buildUpsertSql($quoted, $target['isDedicated'], $isSqlite);
        $params = $target['isDedicated']
            ? [':rid' => $recordId, ':uid' => $userId, ':ts' => $stamp]
            : [':mod' => $moduleName, ':rid' => $recordId, ':uid' => $userId, ':ts' => $stamp];
        $result = null;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $result = $this->fetchWatermark($prefix, $moduleName, $recordId, $userId) ?? $stamp;
        } catch (PDOException $e) {
            error_log('[SqlRecordTimelineReadRepository::upsertWatermark] ' . $e->getMessage());
        }

        return $result;
    }

    /** {@inheritdoc} */
    public function fetchCompanionRelationTargets(string $prefix, string $moduleName, int $recordId): array
    {
        if ($this->pdo === null || $recordId <= 0) {
            return [];
        }
        $modId = RecordCompanionTableResolver::resolveModuleIdByName($this->pdo, $prefix, $moduleName) ?? 0;
        $relTable = RecordCompanionTableResolver::resolveRelationsTable(
            $this->pdo,
            $prefix,
            $modId,
            $moduleName,
            null,
            false
        );
        $cols = $relTable !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable) : [];
        if ($relTable === null || !isset($cols['target_module_id'], $cols['target_record_id'], $cols['record_id'])) {
            return [];
        }

        $quoted = SqlIdentifierValidator::quote($relTable);
        $stmt = $this->pdo->prepare(
            "SELECT `target_module_id`, `target_record_id` FROM {$quoted} WHERE `record_id` = :rid"
        );
        $stmt->execute([':rid' => $recordId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $targets = [];
        foreach ($rows as $row) {
            $tModId = (int) ($row['target_module_id'] ?? 0);
            $tRecId = (int) ($row['target_record_id'] ?? 0);
            $tMod = $tModId > 0
                ? (RecordCompanionTableResolver::resolveModuleNameById($this->pdo, $prefix, $tModId) ?? '')
                : '';
            if ($tMod !== '' && $tRecId > 0) {
                $targets["{$tMod}:{$tRecId}"] = ['module' => $tMod, 'id' => $tRecId];
            }
        }

        return $targets;
    }

    public function updateCalendarEventDates(string $calTable, int $eventId, string $startFmt, string $endFmt): void
    {
        if ($this->pdo === null || $eventId <= 0 || !SqlIdentifierValidator::isValid($calTable)) {
            return;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $calTable);
        $sets = ['`start_date` = :start_dt'];
        $params = [':start_dt' => $startFmt, ':id' => $eventId];
        if (isset($cols['end_date'])) {
            $sets[] = '`end_date` = :end_dt';
            $params[':end_dt'] = $endFmt;
        }
        if (isset($cols['updated_at'])) {
            $sets[] = '`updated_at` = :now_dt';
            $params[':now_dt'] = gmdate('Y-m-d H:i:s');
        }
        $saClause = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';

        try {
            $stmt = $this->pdo->prepare(
                'UPDATE ' . SqlIdentifierValidator::quote($calTable)
                . ' SET ' . implode(', ', $sets) . " WHERE `id` = :id{$saClause}"
            );
            $stmt->execute($params);
        } catch (PDOException $e) {
            error_log('[SqlRecordTimelineReadRepository::updateCalendarEventDates] ' . $e->getMessage());
        }
    }

    private function buildUpsertSql(string $quotedTable, bool $isDedicated, bool $isSqlite): string
    {
        if ($isDedicated) {
            return $isSqlite
                ? "INSERT INTO {$quotedTable} (`record_id`, `user_id`, `last_read_at`) VALUES (:rid, :uid, :ts) "
                    . 'ON CONFLICT(`record_id`, `user_id`) DO UPDATE SET `last_read_at` = '
                    . 'CASE WHEN excluded.`last_read_at` > `last_read_at` '
                    . 'THEN excluded.`last_read_at` ELSE `last_read_at` END'
                : "INSERT INTO {$quotedTable} (`record_id`, `user_id`, `last_read_at`) "
                    . 'VALUES (:rid, :uid, GREATEST(CURRENT_TIMESTAMP(6), :ts)) '
                    . 'ON DUPLICATE KEY UPDATE `last_read_at` = '
                    . 'GREATEST(`last_read_at`, CURRENT_TIMESTAMP(6), VALUES(`last_read_at`))';
        }

        return $isSqlite
            ? "INSERT INTO {$quotedTable} (`module_name`, `record_id`, `user_id`, `last_read_at`) "
                . 'VALUES (:mod, :rid, :uid, :ts) '
                . 'ON CONFLICT(`module_name`, `record_id`, `user_id`) DO UPDATE SET `last_read_at` = '
                . 'CASE WHEN excluded.`last_read_at` > `last_read_at` '
                . 'THEN excluded.`last_read_at` ELSE `last_read_at` END'
            : "INSERT INTO {$quotedTable} (`module_name`, `record_id`, `user_id`, `last_read_at`) "
                . 'VALUES (:mod, :rid, :uid, GREATEST(CURRENT_TIMESTAMP(6), :ts)) '
                . 'ON DUPLICATE KEY UPDATE `last_read_at` = '
                . 'GREATEST(`last_read_at`, CURRENT_TIMESTAMP(6), VALUES(`last_read_at`))';
    }
}
