<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Server\About\Domain\Repository\WorkloadDatabaseMetricsRepositoryInterface;
use Exception;
use PDO;

/**
 * PDO-backed workload metrics repository using `SHOW TABLE STATUS` on MySQL/MariaDB and `sqlite_master` on SQLite.
 *
 * Memoizes the table status snapshot per instance so evaluating size, table count, and index size executes one query.
 *
 * @package App\Modules\Panel\Server\About\Infrastructure\Repository
 */
final class SqlWorkloadDatabaseMetricsRepository implements WorkloadDatabaseMetricsRepositoryInterface
{
    /** @var array{total_mb: float, index_mb: float, table_count: int}|null */
    private ?array $cachedStorageSnapshot = null;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /** {@inheritdoc} */
    public function probeStorageSnapshot(): array
    {
        if ($this->cachedStorageSnapshot !== null) {
            return $this->cachedStorageSnapshot;
        }

        $snapshot = $this->isSqliteDriver()
            ? $this->probeSqliteStorageSnapshot()
            : $this->probeMysqlTableStatusSnapshot();

        return $this->cachedStorageSnapshot = $snapshot;
    }

    /** {@inheritdoc} */
    public function probeConnectionUsage(): array
    {
        if ($this->isSqliteDriver()) {
            return ['active' => 1, 'max' => 150];
        }

        $active = 1;
        $max = 150;
        $stmt = $this->pdo->query("SHOW STATUS LIKE 'Threads_connected'");
        if ($stmt !== false) {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $active = (int) ($row['Value'] ?? $row['value'] ?? 1);
            }
        }
        $stmtMax = $this->pdo->query("SHOW VARIABLES LIKE 'max_connections'");
        if ($stmtMax !== false) {
            $rowMax = $stmtMax->fetch(PDO::FETCH_ASSOC);
            if (is_array($rowMax)) {
                $max = (int) ($rowMax['Value'] ?? $rowMax['value'] ?? 150);
            }
        }

        return ['active' => $active, 'max' => $max];
    }

    /** {@inheritdoc} */
    public function probeInnodbBufferUsage(): array
    {
        if ($this->isSqliteDriver()) {
            return ['used_bytes' => 0, 'total_bytes' => 134217728];
        }

        $used = 0;
        $total = 134217728;
        $stmt = $this->pdo->query("SHOW STATUS LIKE 'Innodb_buffer_pool_bytes_data'");
        if ($stmt !== false) {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $used = (int) ($row['Value'] ?? $row['value'] ?? 0);
            }
        }
        $stmtTot = $this->pdo->query("SHOW VARIABLES LIKE 'innodb_buffer_pool_size'");
        if ($stmtTot !== false) {
            $rowTot = $stmtTot->fetch(PDO::FETCH_ASSOC);
            if (is_array($rowTot)) {
                $total = (int) ($rowTot['Value'] ?? $rowTot['value'] ?? 134217728);
            }
        }

        return ['used_bytes' => $used, 'total_bytes' => $total];
    }

    /**
     * @return array{total_mb: float, index_mb: float, table_count: int}
     */
    private function probeMysqlTableStatusSnapshot(): array
    {
        $stmt = $this->pdo->query('SHOW TABLE STATUS');
        if ($stmt === false) {
            return ['total_mb' => 18.5, 'index_mb' => 0.0, 'table_count' => 0];
        }
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $dataBytes = 0;
        $indexBytes = 0;
        foreach ($rows as $row) {
            $dataBytes += (int) ($row['Data_length'] ?? $row['data_length'] ?? 0);
            $indexBytes += (int) ($row['Index_length'] ?? $row['index_length'] ?? 0);
        }

        return [
            'total_mb'    => round(($dataBytes + $indexBytes) / 1048576, 2),
            'index_mb'    => round($indexBytes / 1048576, 2),
            'table_count' => count($rows),
        ];
    }

    /**
     * @return array{total_mb: float, index_mb: float, table_count: int}
     */
    private function probeSqliteStorageSnapshot(): array
    {
        $tblStmt = $this->pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
        );
        $tableCount = $tblStmt !== false ? (int) $tblStmt->fetchColumn() : 0;

        $idxStmt = $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index'");
        $indexCount = $idxStmt !== false ? (int) $idxStmt->fetchColumn() : 0;

        $pageCountStmt = $this->pdo->query('PRAGMA page_count');
        $pageCount = $pageCountStmt !== false ? (int) $pageCountStmt->fetchColumn() : 0;

        $pageSizeStmt = $this->pdo->query('PRAGMA page_size');
        $pageSize = $pageSizeStmt !== false ? (int) $pageSizeStmt->fetchColumn() : 4096;

        return [
            'total_mb'    => round(($pageCount * $pageSize) / 1048576, 2),
            'index_mb'    => round(($indexCount * $pageSize) / 1048576, 2),
            'table_count' => $tableCount,
        ];
    }

    private function isSqliteDriver(): bool
    {
        try {
            return strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        } catch (Exception $e) {
            error_log('[SqlWorkloadDatabaseMetricsRepository] Driver check notice: ' . $e->getMessage());

            return false;
        }
    }
}
