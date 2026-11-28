<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;
use Exception;
use PDO;
use UnexpectedValueException;

/**
 * Creates and streams portable SQL backups of the application database schema and data.
 */
final class DatabaseBackupService
{
    private const string SNAPSHOT_HEADER_PREFIX = '-- Ammonly Database Backup';
    private const string SNAPSHOT_FOOTER_MARKER = '-- Ammonly Database Backup COMPLETE';
    private const string IDENTIFIER_PATTERN = '/^\w+$/';
    private const int DEFAULT_INSERT_BATCH_SIZE = 200;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $backupDirectory,
        private readonly SqlQuoteScanner $scanner = new SqlQuoteScanner(),
        private readonly int $insertBatchSize = self::DEFAULT_INSERT_BATCH_SIZE,
    ) {
    }

    /** @throws UnexpectedValueException If backup directory or file cannot be written. */
    public function createBackup(?string $label = null): string
    {
        $safeLabel = $label !== null ? '_' . (preg_replace('/[^a-zA-Z0-9._-]/', '_', $label) ?? 'snapshot') : '';
        $fileName = sprintf('db_backup_%s%s.sql', date('Ymd_His'), $safeLabel);
        $filePath = rtrim($this->backupDirectory, '/\\') . '/' . $fileName;
        try {
            AtomicFileWriter::ensureSafeDirectory($this->backupDirectory, 0700);
            $handle = AtomicFileWriter::openPrivateWriteStream($filePath, 0600);
        } catch (UpdaterException $e) {
            throw new UnexpectedValueException($e->getMessage(), 0, $e);
        }

        $startedSnapshotTx = false;
        $completed = false;
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $startedSnapshotTx = $this->beginConsistentReadSnapshot($driver);
            $this->writeStrict($handle, self::SNAPSHOT_HEADER_PREFIX . ' (' . date('c') . ")\n");
            if ($driver !== 'sqlite') {
                $this->writeStrict($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
            }
            foreach ($this->discoverBaseTables($driver) as $table) {
                $this->dumpTable($handle, $table, $driver);
            }
            if ($driver !== 'sqlite') {
                $this->writeStrict($handle, "SET FOREIGN_KEY_CHECKS = 1;\n");
            }
            $this->writeStrict($handle, self::SNAPSHOT_FOOTER_MARKER . "\n");
            if (!fflush($handle)) {
                throw new UnexpectedValueException("Unable to flush database backup file: {$filePath}");
            }
            $completed = true;
        } finally {
            $this->endConsistentReadSnapshot($startedSnapshotTx);
            fclose($handle);
            if (!$completed) {
                AtomicFileWriter::unlinkQuietly($filePath);
            }
        }

        return $filePath;
    }

    private function beginConsistentReadSnapshot(string $driver): bool
    {
        if ($driver !== 'mysql' || $this->pdo->inTransaction()) {
            return false;
        }
        $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        return true;
    }

    private function endConsistentReadSnapshot(bool $startedSnapshotTx): void
    {
        if (!$startedSnapshotTx) {
            return;
        }
        try {
            $this->pdo->exec('ROLLBACK');
        } catch (Exception $e) {
            error_log('[DatabaseBackupService] Snapshot rollback warning: ' . $e->getMessage());
        }
    }

    /** @throws UnexpectedValueException If backup file does not exist, is a symlink, empty, or restoration fails. */
    public function restoreBackup(string $backupFilePath): int
    {
        if (is_link($backupFilePath)) {
            throw new UnexpectedValueException("Refusing to restore database backup from symlink: {$backupFilePath}");
        }
        if (!is_file($backupFilePath) || !is_readable($backupFilePath)) {
            throw new UnexpectedValueException("Database backup file not found or unreadable: {$backupFilePath}");
        }
        $handle = AtomicFileWriter::invokeFilesystem(static fn (): mixed => fopen($backupFilePath, 'rb'));
        if (!is_resource($handle)) {
            throw new UnexpectedValueException("Unable to open database backup file for reading: {$backupFilePath}");
        }
        $isFullSnapshot = $this->assertSnapshotIntegrity($handle, $backupFilePath);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->setForeignKeyChecks($driver, false);
        try {
            [$executed, $hasContent, $snapshotTables] = $this->streamAndExecuteBackup($handle);
            if (!$hasContent) {
                throw new UnexpectedValueException("Database backup file is empty: {$backupFilePath}");
            }
            if ($isFullSnapshot) {
                $executed += $this->dropTablesAbsentFromSnapshot($driver, $snapshotTables);
            }
            return $executed;
        } finally {
            fclose($handle);
            $this->setForeignKeyChecks($driver, true);
        }
    }

    /** @param resource $handle */
    private function assertSnapshotIntegrity($handle, string $backupFilePath): bool
    {
        $firstLine = fgets($handle);
        $isFull = is_string($firstLine)
            && str_starts_with(ltrim($firstLine, "\xEF\xBB\xBF"), self::SNAPSHOT_HEADER_PREFIX);
        if ($isFull) {
            fseek($handle, 0, SEEK_END);
            $tailOffset = max(0, (int) ftell($handle) - 256);
            fseek($handle, $tailOffset);
            $tail = (string) stream_get_contents($handle);
            if (!str_contains($tail, self::SNAPSHOT_FOOTER_MARKER)) {
                fclose($handle);
                throw new UnexpectedValueException(
                    "Database backup snapshot is truncated or missing completion footer: {$backupFilePath}"
                );
            }
        }
        rewind($handle);
        return $isFull;
    }

    private function setForeignKeyChecks(string $driver, bool $enabled): void
    {
        if ($driver === 'sqlite') {
            $this->pdo->exec($enabled ? 'PRAGMA foreign_keys = ON' : 'PRAGMA foreign_keys = OFF');
            return;
        }
        $this->pdo->exec($enabled ? 'SET FOREIGN_KEY_CHECKS = 1' : 'SET FOREIGN_KEY_CHECKS = 0');
    }

    /**
     * @param resource $handle
     * @return array{0: int, 1: bool, 2: array<string, bool>}
     */
    private function streamAndExecuteBackup($handle): array
    {
        $state = ['current' => '', 'quote' => '', 'escape' => false, 'blockComment' => false];
        $executed = 0;
        $hasContent = false;
        $snapshotTables = [];
        $droppedTables = [];
        while (($line = fgets($handle)) !== false) {
            if (trim($line) !== '') {
                $hasContent = true;
            }
            foreach ($this->scanner->consumeStreamLine($line, $state) as $statement) {
                $this->executeRestoreStatement($statement, $snapshotTables, $droppedTables);
                $executed++;
            }
        }
        if (trim($state['current']) !== '') {
            $this->executeRestoreStatement(trim($state['current']), $snapshotTables, $droppedTables);
            $executed++;
        }
        return [$executed, $hasContent, $snapshotTables];
    }

    /**
     * @param array<string, bool> $snapshotTables
     * @param array<string, bool> $droppedTables
     */
    private function executeRestoreStatement(string $statement, array &$snapshotTables, array &$droppedTables): void
    {
        if (preg_match('/^DROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?(\w+)`?/i', $statement, $m)) {
            $snapshotTables[$m[1]] = true;
            $droppedTables[$m[1]] = true;
            $this->pdo->exec($statement);
            return;
        }
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $statement, $m)) {
            $tableName = $m[1];
            $snapshotTables[$tableName] = true;
            if (!isset($droppedTables[$tableName])) {
                $this->pdo->exec(sprintf('DROP TABLE IF EXISTS `%s`', $tableName));
                $droppedTables[$tableName] = true;
            }
            $this->pdo->exec($statement);
            return;
        }
        $this->pdo->exec($statement);
    }

    /** @param array<string, bool> $snapshotTables */
    private function dropTablesAbsentFromSnapshot(string $driver, array $snapshotTables): int
    {
        $dropped = 0;
        foreach ($this->discoverBaseTables($driver) as $liveTable) {
            if (!isset($snapshotTables[$liveTable]) && preg_match(self::IDENTIFIER_PATTERN, $liveTable) === 1) {
                $this->pdo->exec(sprintf('DROP TABLE IF EXISTS `%s`', $liveTable));
                $dropped++;
            }
        }
        return $dropped;
    }

    /** @return list<string> */
    private function discoverBaseTables(string $driver): array
    {
        $tables = [];
        try {
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->query(
                    "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
                );
                if ($stmt === false) {
                    return [];
                }
                return array_values(array_filter(
                    $stmt->fetchAll(PDO::FETCH_COLUMN),
                    static fn (mixed $v): bool => is_string($v) && $v !== ''
                ));
            }
            $stmt = $this->pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            while ($stmt !== false && ($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                if (isset($row[0]) && is_string($row[0]) && $row[0] !== '') {
                    $tables[] = $row[0];
                }
            }
        } catch (Exception $e) {
            error_log('[DatabaseBackupService] Table discovery failed: ' . $e->getMessage());
        }
        return $tables;
    }

    /** @param resource $handle */
    private function dumpTable($handle, string $table, string $driver): void
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $table) !== 1) {
            return;
        }
        $createSql = $this->fetchCreateTableStatement($table, $driver);
        if ($createSql !== null) {
            $this->writeStrict($handle, "-- Table: {$table}\nDROP TABLE IF EXISTS `{$table}`;\n{$createSql};\n\n");
        }
        $tableColumns = $this->fetchTableColumnNames($table, $driver);
        if ($tableColumns === []) {
            return;
        }
        $columnSql = implode(', ', array_map(
            static fn (string $col): string => '`' . str_replace('`', '``', $col) . '`',
            $tableColumns
        ));
        $stmt = $this->pdo->query("SELECT {$columnSql} FROM `{$table}`");
        if ($stmt === false) {
            return;
        }
        $batchSize = max(1, $this->insertBatchSize);
        $tuples = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row) || $row === []) {
                continue;
            }
            $values = array_map(fn (mixed $val): string => $this->formatSqlValue($val, $driver), array_values($row));
            $tuples[] = '(' . implode(', ', $values) . ')';
            if (count($tuples) >= $batchSize) {
                $this->writeInsertBatch($handle, $table, $columnSql, $tuples);
                $tuples = [];
            }
        }
        if ($tuples !== []) {
            $this->writeInsertBatch($handle, $table, $columnSql, $tuples);
        }
        $this->writeStrict($handle, "\n");
    }

    /**
     * @param resource $handle
     * @param list<string> $tuples
     */
    private function writeInsertBatch($handle, string $table, string $columnSql, array $tuples): void
    {
        $sql = sprintf("INSERT INTO `%s` (%s) VALUES %s;\n", $table, $columnSql, implode(",\n", $tuples));
        $this->writeStrict($handle, $sql);
    }

    /** @param resource $handle */
    private function writeStrict($handle, string $chunk): void
    {
        $written = fwrite($handle, $chunk);
        if ($written === false || $written !== strlen($chunk)) {
            throw new UnexpectedValueException('Failed to write complete database backup stream chunk.');
        }
    }

    private function fetchCreateTableStatement(string $table, string $driver): ?string
    {
        try {
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->prepare(
                    "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = :name LIMIT 1"
                );
                $stmt->execute([':name' => $table]);
                $sql = $stmt->fetchColumn();
                return is_string($sql) && $sql !== '' ? $sql : null;
            }
            $stmt = $this->pdo->query("SHOW CREATE TABLE `{$table}`");
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_NUM) : false;
            if (is_array($row) && isset($row[1]) && is_string($row[1])) {
                return (string) preg_replace('/^CREATE TABLE /i', 'CREATE TABLE IF NOT EXISTS ', $row[1], 1);
            }
        } catch (Exception $e) {
            error_log('[DatabaseBackupService] Create table inspect failed: ' . $e->getMessage());
        }
        return null;
    }

    /** @return list<string> */
    private function fetchTableColumnNames(string $table, string $driver): array
    {
        $cols = [];
        try {
            $query = $driver === 'sqlite' ? "PRAGMA table_xinfo(`{$table}`)" : "SHOW COLUMNS FROM `{$table}`";
            $stmt = $this->pdo->query($query);
            $mode = $driver === 'sqlite' ? PDO::FETCH_ASSOC : PDO::FETCH_NUM;
            while ($stmt !== false && ($row = $stmt->fetch($mode)) !== false) {
                $name = is_array($row) ? $this->extractInsertableColumnName($row, $driver) : '';
                if ($name !== '') {
                    $cols[] = $name;
                }
            }
        } catch (Exception $e) {
            error_log('[DatabaseBackupService] Column discovery failed: ' . $e->getMessage());
        }
        return $cols;
    }

    /** @param array<int|string, mixed> $row */
    private function extractInsertableColumnName(array $row, string $driver): string
    {
        if ($driver === 'sqlite') {
            return ((int) ($row['hidden'] ?? 0)) >= 2 ? '' : (string) ($row['name'] ?? '');
        }
        $extra = strtolower((string) ($row[5] ?? ''));

        return str_contains($extra, 'generated') ? '' : (string) ($row[0] ?? '');
    }

    private function formatSqlValue(mixed $value, string $driver): string
    {
        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return match (true) {
                $value === null => 'NULL',
                is_bool($value) => $value ? '1' : '0',
                default         => (string) $value,
            };
        }
        $strVal = (string) $value;
        if (str_contains($strVal, "\0") || !mb_check_encoding($strVal, 'UTF-8')) {
            $hex = bin2hex($strVal);
            return $driver === 'sqlite' ? "X'{$hex}'" : "0x{$hex}";
        }
        $quoted = $this->pdo->quote($strVal);
        if ($quoted === false) {
            throw new UnexpectedValueException('Database driver failed to quote SQL string literal safely.');
        }
        return $quoted;
    }
}
