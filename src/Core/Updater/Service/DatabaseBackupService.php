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
 * Creates and streams portable full or tier-selective SQL backups of database schema and data.
 */
final class DatabaseBackupService
{
    private const string SNAPSHOT_HEADER_PREFIX = BackupStreamIntegrityHelper::SNAPSHOT_HEADER_PREFIX;
    private const string SELECTIVE_HEADER_PREFIX = BackupStreamIntegrityHelper::SELECTIVE_HEADER_PREFIX;
    private const string IDENTIFIER_PATTERN = '/^\w+$/';
    private const int DEFAULT_INSERT_BATCH_SIZE = 200;
    public const string PREFIX_MANUAL = 'db_backup_';
    public const string PREFIX_PRE_UPDATE = 'pre_update_db_';

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $backupDirectory,
        private readonly SqlQuoteScanner $scanner = new SqlQuoteScanner(),
        private readonly int $insertBatchSize = self::DEFAULT_INSERT_BATCH_SIZE,
    ) {
    }

    /** @throws UnexpectedValueException If backup directory or file cannot be written. */
    public function createBackup(?string $label = null, string $filenamePrefix = self::PREFIX_MANUAL): string
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        return $this->writeTablesBackupSnapshot(
            $this->discoverBaseTables($driver), self::SNAPSHOT_HEADER_PREFIX, $driver, $label, $filenamePrefix
        );
    }

    /** @param list<string> $targetTables */
    public function createSelectiveBackup(
        array $targetTables, ?string $label = null, string $filenamePrefix = self::PREFIX_MANUAL,
    ): ?string {
        if ($targetTables === []) { return null; }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $liveSet = array_fill_keys($this->discoverBaseTables($driver), true);
        $selected = array_values(array_filter(
            array_unique($targetTables),
            static fn(string $t): bool => preg_match(self::IDENTIFIER_PATTERN, $t) === 1 && isset($liveSet[$t])
        ));

        return $selected === [] ? null : $this->writeTablesBackupSnapshot(
            $selected, self::SELECTIVE_HEADER_PREFIX, $driver, $label, $filenamePrefix
        );
    }

    /** @param list<string> $tables */
    private function writeTablesBackupSnapshot(
        array $tables, string $headerPrefix, string $driver, ?string $label = null,
        string $filenamePrefix = self::PREFIX_MANUAL,
    ): string {
        $safePrefix = preg_match('/^\w+$/', $filenamePrefix) === 1 ? $filenamePrefix : self::PREFIX_MANUAL;
        $safeLabel = $label !== null ? '_' . (preg_replace('/[^\w.-]/', '_', $label) ?? 'snapshot') : '';
        $fileName = sprintf('%s%s_%s%s.sql', $safePrefix, date('Ymd_His'), bin2hex(random_bytes(4)), $safeLabel);
        $filePath = rtrim($this->backupDirectory, '/\\') . '/' . $fileName;
        try {
            AtomicFileWriter::ensureSafeDirectory($this->backupDirectory, 0700);
            $handle = AtomicFileWriter::openPrivateWriteStream($filePath, 0600);
        } catch (UpdaterException $e) {
            throw new UnexpectedValueException($e->getMessage(), 0, $e);
        }

        $startedTx = false;
        $completed = false;
        try {
            $startedTx = $this->beginConsistentReadSnapshot($driver);
            $this->writeStrict($handle, $headerPrefix . ' (' . date('c') . ")\n");
        if ($driver !== 'sqlite') {
            $this->writeStrict($handle, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
        }
        $tableCounts = [];
        foreach ($tables as $table) { $tableCounts[$table] = $this->dumpTable($handle, $table, $driver); }
        if ($driver !== 'sqlite') { $this->writeStrict($handle, "SET FOREIGN_KEY_CHECKS = 1;\n"); }
            $manifestLine = BackupStreamIntegrityHelper::formatTablesManifestLine($tableCounts);
            $this->writeStrict($handle, $manifestLine);
            $this->writeStrict($handle, BackupStreamIntegrityHelper::SNAPSHOT_FOOTER_MARKER . "\n");
            if (!fflush($handle)) {
                throw new UnexpectedValueException("Unable to flush database backup file: {$filePath}");
            }
            $completed = true;
        } finally {
            $this->endConsistentReadSnapshot($startedTx);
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

    /** @throws UnexpectedValueException If backup file is invalid or restoration fails. */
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
        [$isFullSnapshot, $expectedTables] = BackupStreamIntegrityHelper::assertSnapshotIntegrity(
            $handle, $backupFilePath
        );
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->setForeignKeyChecks($driver, false);
        try {
            [$executed, $hasContent, $snapshotTables] = $this->streamAndExecuteBackup($handle);
            if (!$hasContent) {
                throw new UnexpectedValueException("Database backup file is empty: {$backupFilePath}");
            }
            BackupStreamIntegrityHelper::assertDeclaredTablesRestored($expectedTables, $snapshotTables);
            BackupStreamIntegrityHelper::assertDeclaredRowCountsRestored($this->pdo, $expectedTables);
            if ($isFullSnapshot) {
                $executed += $this->dropTablesAbsentFromSnapshot($driver, $snapshotTables);
            }

            return $executed;
        } finally {
            fclose($handle);
            $this->setForeignKeyChecks($driver, true);
        }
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
            $hasContent = $hasContent || trim($line) !== '';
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
        } elseif (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?/i', $statement, $m)) {
            $snapshotTables[$m[1]] = true;
            if (!isset($droppedTables[$m[1]])) {
                $this->pdo->exec(sprintf('DROP TABLE IF EXISTS `%s`', $m[1]));
                $droppedTables[$m[1]] = true;
            }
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
                return $stmt === false ? [] : array_values(array_filter(
                    $stmt->fetchAll(PDO::FETCH_COLUMN), static fn (mixed $v): bool => is_string($v) && $v !== ''
                ));
            }
            $stmt = $this->pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
            while ($stmt !== false && ($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                if (isset($row[0]) && is_string($row[0]) && $row[0] !== '') { $tables[] = $row[0]; }
            }
        } catch (Exception $e) {
            throw new UnexpectedValueException(
                'Database backup failed during table discovery: ' . $e->getMessage(), 0, $e
            );
        }

        return $tables;
    }

    /** @param resource $handle */
    private function dumpTable($handle, string $table, string $driver): ?int
    {
        if (preg_match(self::IDENTIFIER_PATTERN, $table) !== 1) {
            return null;
        }
        $createSql = $this->fetchCreateTableStatement($table, $driver);
        if ($createSql === null) {
            throw new UnexpectedValueException("Database backup failed: missing CREATE TABLE DDL for `{$table}`.");
        }
        $this->writeStrict($handle, "-- Table: {$table}\nDROP TABLE IF EXISTS `{$table}`;\n{$createSql};\n\n");
        $cols = $this->fetchTableColumnNames($table, $driver);
        if ($cols === []) {
            throw new UnexpectedValueException("Database backup failed: no columns discovered for `{$table}`.");
        }
        $quotedCols = array_map(static fn (string $c): string => '`' . str_replace('`', '``', $c) . '`', $cols);
        $colSql = implode(', ', $quotedCols);
        $useBufferedAttr = self::resolveUnbufferedQueryAttr($driver);
        if ($useBufferedAttr !== null) {
            $this->pdo->setAttribute($useBufferedAttr, false);
        }
        try {
            $stmt = $this->pdo->query("SELECT {$colSql} FROM `{$table}`");
            if ($stmt === false) {
                throw new UnexpectedValueException("Database backup failed: SELECT failed for `{$table}`.");
            }
            $rowCount = $this->writeStatementRows($handle, $stmt, $table, $colSql, $driver);
            $stmt->closeCursor();
            $this->writeStrict($handle, "\n");
        } finally {
            if ($useBufferedAttr !== null) {
                $this->pdo->setAttribute($useBufferedAttr, true);
            }
        }

        return $rowCount;
    }

    private static function resolveUnbufferedQueryAttr(string $driver): ?int
    {
        if ($driver !== 'mysql') { return null; }
        return class_exists(\Pdo\Mysql::class)
            ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    }
    /** @param resource $handle */
    private function writeStatementRows($handle, \PDOStatement $stmt, string $table, string $colSql, string $d): int
    {
        $batchSize = max(1, $this->insertBatchSize);
        $tuples = []; $rowCount = 0; $prefix = "INSERT INTO `{$table}` ({$colSql}) VALUES ";
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row) || $row === []) { continue; }
            $vals = array_map(fn (mixed $v): string => $this->formatSqlValue($v, $d), array_values($row));
            $tuples[] = '(' . implode(', ', $vals) . ')'; $rowCount++;
            if (count($tuples) >= $batchSize) {
                $this->writeStrict($handle, $prefix . implode(",\n", $tuples) . ";\n"); $tuples = [];
            }
        }
        if ($tuples !== []) { $this->writeStrict($handle, $prefix . implode(",\n", $tuples) . ";\n"); }
        return $rowCount;
    }

    /** @param resource $handle */
    private function writeStrict($handle, string $chunk): void
    {
        if (($w = fwrite($handle, $chunk)) === false || $w !== strlen($chunk)) {
            throw new UnexpectedValueException('Failed to write complete database backup stream chunk.');
        }
    }

    private function fetchCreateTableStatement(string $table, string $driver): ?string
    {
        try {
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->prepare("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = :n LIMIT 1");
                $stmt->execute([':n' => $table]);
                $sql = $stmt->fetchColumn();
                return is_string($sql) && $sql !== '' ? $sql : null;
            }
            $stmt = $this->pdo->query("SHOW CREATE TABLE `{$table}`");
            $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_NUM) : false;
            return (is_array($row) && isset($row[1]) && is_string($row[1]))
                ? (string) preg_replace('/^CREATE TABLE /i', 'CREATE TABLE IF NOT EXISTS ', $row[1], 1) : null;
        } catch (Exception $e) {
            throw new UnexpectedValueException("Failed inspecting CREATE TABLE `{$table}`: " . $e->getMessage(), 0, $e);
        }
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
            throw new UnexpectedValueException(
                "Database backup failed discovering columns for `{$table}`: " . $e->getMessage(), 0, $e
            );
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
            return ($driver === 'sqlite' ? "X'" : '0x') . bin2hex($strVal) . ($driver === 'sqlite' ? "'" : '');
        }
        $quoted = $this->pdo->quote($strVal);
        if ($quoted === false) {
            throw new UnexpectedValueException('Database driver failed to quote SQL string literal safely.');
        }
        return $quoted;
    }
}
