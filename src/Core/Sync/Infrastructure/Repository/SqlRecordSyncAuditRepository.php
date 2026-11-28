<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\RecordSyncAuditRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL implementation of RecordSyncAuditRepositoryInterface.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlRecordSyncAuditRepository implements RecordSyncAuditRepositoryInterface
{
    private const string LOG_PREFIX = '[SqlRecordSyncAuditRepository] ';

    public function __construct(
        private PDO $pdo
    ) {
    }

    public function fetchRecordSyncEnabledFlag(string $table, int $recordId, bool $default): bool
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'is_sync_enabled')) {
            return $default;
        }

        try {
            $stmt = $this->pdo->prepare("SELECT `is_sync_enabled` FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $recordId]);
            $val = $stmt->fetchColumn();
            if ($val !== false) {
                return (int) $val === 1;
            }
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
        }

        return $default;
    }

    public function updateRecordSyncEnabledFlag(string $table, int $recordId, bool $enabled): void
    {
        $quotedTable = SqlIdentifierValidator::quote($table);

        try {
            $stmt = $this->pdo->prepare("UPDATE {$quotedTable} SET `is_sync_enabled` = :val WHERE `id` = :id");
            $stmt->execute([':val' => $enabled ? 1 : 0, ':id' => $recordId]);
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function fetchTableRow(string $table, int $id): ?array
    {
        $cols = $this->getTableColumns($table);
        if ($cols === []) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $colSql = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function getTableColumns(string $table): array
    {
        SqlIdentifierValidator::assertIdentifier($table);

        return array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
    }

    /** {@inheritdoc} */
    public function upsertTargetRecord(string $table, int $existingTargetId, array $payload): array
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        foreach (array_keys($payload) as $col) {
            SqlIdentifierValidator::assertIdentifier($col);
        }

        if ($existingTargetId > 0) {
            $sets = [];
            $params = [':id' => $existingTargetId];
            foreach ($payload as $col => $val) {
                $quotedCol = SqlIdentifierValidator::quote($col);
                $sets[] = "{$quotedCol} = :c_{$col}";
                $params[":c_{$col}"] = $val;
            }
            $this->pdo->prepare(
                sprintf('UPDATE %s SET %s WHERE `id` = :id', $quotedTable, implode(', ', $sets))
            )->execute($params);

            return ['target_id' => $existingTargetId, 'operation' => 'update'];
        }

        $keys = array_keys($payload);
        $colNames = implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $keys));
        $placeholders = implode(', ', array_map(static fn(string $c): string => ":c_{$c}", $keys));
        $params = [];
        foreach ($payload as $col => $val) {
            $params[":c_{$col}"] = $val;
        }
        $this->pdo->prepare(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', $quotedTable, $colNames, $placeholders)
        )->execute($params);

        return ['target_id' => (int) $this->pdo->lastInsertId(), 'operation' => 'create'];
    }

    public function recordMonitorAudit(
        string $srcTier,
        string $dstTier,
        string $moduleName,
        int $srcId,
        int $dstId,
        string $op
    ): void {
        $monitorTable = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'mod_sync_monitor_records');
        if ($monitorTable === null) {
            return;
        }

        $cols = $this->getTableColumns($monitorTable);
        if ($cols === []) {
            return;
        }

        try {
            $this->insertMonitorAuditRow(
                $monitorTable,
                $cols,
                [
                    'src'    => $srcTier,
                    'dst'    => $dstTier,
                    'mod'    => $moduleName,
                    'src_id' => $srcId,
                    'dst_id' => $dstId,
                    'op'     => $op,
                ]
            );
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());
        }
    }

    /** {@inheritdoc} */
    public function fetchSubModuleRows(
        string $table,
        string $moduleName,
        int $ticketId,
        string $labelCol,
        array $mapLookup,
        bool $defaultSync
    ): array {
        $cols = $this->getTableColumns($table);
        if ($cols === []) {
            return [];
        }

        try {
            $quotedTable = SqlIdentifierValidator::quote($table);
            $colSql = $this->quoteColumns($cols);
            $hasPoly = in_array('target_module', $cols, true) && in_array('target_record_id', $cols, true);
            $where = $hasPoly
                ? "(`ticket_id` = :tid OR (`target_module` = 'tickets' AND `target_record_id` = :tid2))"
                : '`ticket_id` = :tid';
            $stmt = $this->pdo->prepare(
                "SELECT {$colSql} FROM {$quotedTable} "
                . "WHERE {$where} AND `special_access` = 1 ORDER BY `id` DESC LIMIT 50"
            );
            $stmt->execute($hasPoly ? [':tid' => $ticketId, ':tid2' => $ticketId] : [':tid' => $ticketId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $items = [];
            foreach ($rows as $r) {
                $id = (int) ($r['id'] ?? 0);
                $items[] = [
                    'id'              => $id,
                    'module'          => $moduleName,
                    'title'           => mb_substr(strip_tags((string) ($r[$labelCol] ?? "#{$id}")), 0, 90),
                    'is_sync_enabled' => array_key_exists('is_sync_enabled', $r)
                        ? (int) $r['is_sync_enabled'] === 1
                        : $defaultSync,
                    'created_at'      => (string) ($r['created_at'] ?? ''),
                    'mapping'         => $mapLookup["{$moduleName}:{$id}"] ?? null,
                ];
            }

            return $items;
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchChronologicalAuditTrail(string $moduleName, int $recordId, int $targetId): array
    {
        $monitorTable = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'mod_sync_monitor_records');
        $cols = $monitorTable !== null ? $this->getTableColumns($monitorTable) : [];
        if ($monitorTable === null || $cols === []) {
            return [];
        }

        try {
            $quotedTable = SqlIdentifierValidator::quote($monitorTable);
            $colSql = $this->quoteColumns($cols);
            $sql = "SELECT {$colSql} FROM {$quotedTable} "
                . 'WHERE (`module_name` = :mod AND (`source_record_id` = :rid OR `target_record_id` = :rid2)) '
                . 'ORDER BY `created_at` DESC, `id` DESC LIMIT 40';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([
                ':mod'  => $moduleName,
                ':rid'  => $recordId,
                ':rid2' => $targetId > 0 ? $targetId : $recordId,
            ]);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log(self::LOG_PREFIX . $e->getMessage());

            return [];
        }
    }

    /**
     * Inserts monitor audit row matching canonical `p_mod_sync_monitor_records` DDL or legacy variants.
     *
     * @param list<string> $cols
     * @param array{src: string, dst: string, mod: string, src_id: int, dst_id: int, op: string} $ctx
     */
    private function insertMonitorAuditRow(string $monitorTable, array $cols, array $ctx): void
    {
        $quotedTable = SqlIdentifierValidator::quote($monitorTable);
        $hasCanonical = in_array('module_name', $cols, true) && in_array('source_record_id', $cols, true);
        if ($hasCanonical && in_array('direction', $cols, true) && in_array('http_status', $cols, true)) {
            $this->insertCanonicalHttpAuditRow($quotedTable, $cols, $ctx);

            return;
        }
        if ($hasCanonical) {
            $this->insertCanonicalMinimalAuditRow($quotedTable, $ctx);

            return;
        }
        if (in_array('direction', $cols, true) && in_array('source_module', $cols, true)) {
            $this->insertLegacyAuditRow($quotedTable, $ctx);
        }
    }

    /**
     * @param list<string> $cols
     * @param array{src: string, dst: string, mod: string, src_id: int, dst_id: int, op: string} $ctx
     */
    private function insertCanonicalHttpAuditRow(string $quotedTable, array $cols, array $ctx): void
    {
        $fields = [
            'trace_id'         => bin2hex(random_bytes(8)),
            'profile_id'       => 1,
            'direction'        => "{$ctx['src']}_to_{$ctx['dst']}",
            'source_tier'      => $ctx['src'],
            'target_tier'      => $ctx['dst'],
            'module_name'      => $ctx['mod'],
            'source_record_id' => $ctx['src_id'],
            'target_record_id' => $ctx['dst_id'],
            'http_method'      => $ctx['op'] === 'create' ? 'POST' : 'PUT',
            'endpoint_url'     => "/api/v1/engine/{$ctx['mod']}",
            'http_status'      => 200,
            'status'           => 'success',
        ];
        foreach (['duration_ms' => 0, 'special_access' => 1, 'created_at' => gmdate('Y-m-d H:i:s')] as $opt => $val) {
            if (in_array($opt, $cols, true)) {
                $fields[$opt] = $val;
            }
        }
        $this->executeDynamicInsert($quotedTable, $fields);
    }

    /** @param array{src: string, dst: string, mod: string, src_id: int, dst_id: int, op: string} $ctx */
    private function insertCanonicalMinimalAuditRow(string $quotedTable, array $ctx): void
    {
        $this->pdo->prepare(
            "INSERT INTO {$quotedTable}
             (`profile_id`, `trace_id`, `source_tier`, `target_tier`, `module_name`,
              `source_record_id`, `target_record_id`, `operation`, `sync_status`, `special_access`)
             VALUES (1, :tr, :st, :tt, :mod, :sid, :tid, :op, 'success', 1)"
        )->execute([
            ':tr'  => bin2hex(random_bytes(8)),
            ':st'  => $ctx['src'],
            ':tt'  => $ctx['dst'],
            ':mod' => $ctx['mod'],
            ':sid' => $ctx['src_id'],
            ':tid' => $ctx['dst_id'],
            ':op'  => $ctx['op'],
        ]);
    }

    /** @param array{src: string, dst: string, mod: string, src_id: int, dst_id: int, op: string} $ctx */
    private function insertLegacyAuditRow(string $quotedTable, array $ctx): void
    {
        $this->pdo->prepare(
            "INSERT INTO {$quotedTable}
             (`profile_id`, `trace_id`, `direction`, `source_module`, `target_module`,
              `local_record_id`, `remote_record_id`, `http_method`, `endpoint_url`,
              `status`, `http_status_code`, `special_access`)
             VALUES (1, :tr, :dir, :mod, :tmod, :sid, :tid, :mth, :url, 'success', 200, 1)"
        )->execute([
            ':tr'   => bin2hex(random_bytes(8)),
            ':dir'  => "{$ctx['src']}_to_{$ctx['dst']}",
            ':mod'  => $ctx['mod'],
            ':tmod' => $ctx['mod'],
            ':sid'  => $ctx['src_id'],
            ':tid'  => $ctx['dst_id'],
            ':mth'  => $ctx['op'] === 'create' ? 'POST' : 'PUT',
            ':url'  => "/api/v1/engine/{$ctx['mod']}",
        ]);
    }

    /** @param list<string> $cols */
    private function quoteColumns(array $cols): string
    {
        return implode(', ', array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols));
    }

    /** @param array<string, mixed> $fields */
    private function executeDynamicInsert(string $quotedTable, array $fields): void
    {
        $keys = array_keys($fields);
        $colSql = $this->quoteColumns($keys);
        $phSql = implode(', ', array_map(static fn(string $c): string => ":p_{$c}", $keys));
        $params = [];
        foreach ($fields as $col => $val) {
            $params[":p_{$col}"] = $val;
        }
        $this->pdo->prepare("INSERT INTO {$quotedTable} ({$colSql}) VALUES ({$phSql})")->execute($params);
    }
}
