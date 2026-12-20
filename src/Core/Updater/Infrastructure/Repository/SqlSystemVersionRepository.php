<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Exception\UpdaterException;
use PDO;
use PDOException;

/**
 * PDO-backed repository reading and persisting system version history in `{prefix}core_system_version`.
 */
final class SqlSystemVersionRepository implements SystemVersionRepositoryInterface, ResettableCacheInterface
{
    private const string TABLE_SUFFIX = 'core_system_version';
    private const string STATUS_INSTALLED = 'installed';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string COL_STATUS = 'status';
    private const string COL_EPOCH = 'epoch';

    /** @var list<string> */
    private const array ALL_COLUMNS = [
        'id', 'version', 'from_version', 'epoch', 'operation_type', 'status', 'profile',
        'package_filename', 'package_size_bytes', 'package_checksum', 'signing_key_id',
        'files_updated', 'files_deleted', 'schema_changes', 'duration_ms', 'backup_reference',
        'actor_id', 'applied_by', 'execution_log_json', 'installed_at', 'special_access',
    ];

    /** @var array<string, list<string>> */
    private static array $columnCache = [];

    /** @var array<string, ?SystemVersionRecordDto> */
    private static array $latestCache = [];

    private readonly string $prefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::panel()->prefix();
    }

    public static function resetMemoryState(): void
    {
        self::$columnCache = [];
        self::$latestCache = [];
    }

    public function findCurrentVersion(): ?string
    {
        $latest = $this->findLatestInstalled();

        return $latest !== null && $latest->version !== '' ? $latest->version : null;
    }

    public function getCurrentVersion(): string
    {
        return $this->findCurrentVersion() ?? self::INITIAL_BASELINE_VERSION;
    }

    public function getCurrentEpoch(): int
    {
        $latest = $this->findLatestInstalled();

        return $latest !== null ? max(1, $latest->epoch) : 1;
    }

    public function hasInitialInstallRecord(): bool
    {
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($table === null || !in_array('operation_type', $cols, true)) {
            return false;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = in_array(self::COL_SPECIAL_ACCESS, $cols, true)
            ? "WHERE `operation_type` = 'initial_install' AND `special_access` = 1"
            : "WHERE `operation_type` = 'initial_install'";
        try {
            $stmt = $this->pdo->query("SELECT 1 FROM {$quotedTable} {$whereSql} LIMIT 1");

            return $stmt !== false && $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('[SqlSystemVersionRepository] Initial baseline query failed: ' . $e->getMessage());

            return false;
        }
    }

    public function findLatestInstalled(): ?SystemVersionRecordDto
    {
        $cacheKey = $this->buildInstanceCacheKey($this->prefix);
        if (array_key_exists($cacheKey, self::$latestCache)) {
            return self::$latestCache[$cacheKey];
        }
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($table === null || $cols === []) {
            return null;
        }
        $record = $this->queryLatestInstalledRecord($table, $cols);
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(self::$latestCache, $cacheKey, $record, 16, self::class);

        return $record;
    }

    public function findById(int $id): ?SystemVersionRecordDto
    {
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($id <= 0 || $table === null || $cols === []) {
            return null;
        }
        $quotedTable = SqlIdentifierValidator::quote($table);
        $selectList = $this->formatColumnSelectList($cols);
        $whereSql = in_array(self::COL_SPECIAL_ACCESS, $cols, true)
            ? 'WHERE `id` = :id AND `special_access` = 1'
            : 'WHERE `id` = :id';
        try {
            $stmt = $this->pdo->prepare("SELECT {$selectList} FROM {$quotedTable} {$whereSql} LIMIT 1");
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? SystemVersionRecordDto::fromRow($row) : null;
        } catch (PDOException $e) {
            error_log('[SqlSystemVersionRepository] findById failed: ' . $e->getMessage());

            return null;
        }
    }

    public function listHistory(int $page = 1, int $perPage = 25): array
    {
        $safePage = max(1, $page);
        $safePerPage = min(100, max(1, $perPage));
        $table = $this->resolveSafeTable($this->prefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($table === null || $cols === []) {
            return ['items' => [], 'total' => 0, 'page' => $safePage, 'per_page' => $safePerPage];
        }

        return $this->queryPaginatedHistory($table, $cols, $safePage, $safePerPage);
    }

    public function recordEntry(array $entry, array $mirrorPrefixes = []): int
    {
        self::resetMemoryState();
        $primaryId = $this->insertIntoPrefixedTable($this->prefix, $entry);
        foreach (array_unique($mirrorPrefixes) as $extraPrefix) {
            if ($extraPrefix !== '' && $extraPrefix !== $this->prefix) {
                $this->insertIntoPrefixedTable($extraPrefix, $entry);
            }
        }
        self::resetMemoryState();

        return $primaryId;
    }

    /** @param list<string> $cols */
    private function queryLatestInstalledRecord(string $table, array $cols): ?SystemVersionRecordDto
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $selectList = $this->formatColumnSelectList($cols);
        $conditions = [];
        $params = [];
        if (in_array(self::COL_STATUS, $cols, true)) {
            $conditions[] = '`status` = :st';
            $params[':st'] = self::STATUS_INSTALLED;
        }
        if (in_array(self::COL_SPECIAL_ACCESS, $cols, true)) {
            $conditions[] = '`special_access` = 1';
        }
        $whereSql = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $orderSql = $this->buildChronologicalOrderClause($cols);
        try {
            $stmt = $this->pdo->prepare("SELECT {$selectList} FROM {$quotedTable} {$whereSql} {$orderSql} LIMIT 1");
            $stmt->execute($params);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? SystemVersionRecordDto::fromRow($row) : null;
        } catch (PDOException $e) {
            error_log('[SqlSystemVersionRepository] Latest version query failed: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * @param list<string> $cols
     * @return array{items: list<SystemVersionRecordDto>, total: int, page: int, per_page: int}
     */
    private function queryPaginatedHistory(string $table, array $cols, int $page, int $perPage): array
    {
        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = in_array(self::COL_SPECIAL_ACCESS, $cols, true) ? 'WHERE `special_access` = 1' : '';
        $offset = ($page - 1) * $perPage;
        $selectList = $this->formatColumnSelectList($cols);
        $orderSql = $this->buildChronologicalOrderClause($cols);
        try {
            $cntStmt = $this->pdo->query("SELECT COUNT(`id`) FROM {$quotedTable} {$whereSql}");
            $total = $cntStmt !== false ? (int) $cntStmt->fetchColumn() : 0;
            $sql = "SELECT {$selectList} FROM {$quotedTable} {$whereSql} {$orderSql} LIMIT :lim OFFSET :off";
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $items = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (is_array($row)) {
                    $items[] = SystemVersionRecordDto::fromRow($row);
                }
            }

            return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
        } catch (PDOException $e) {
            error_log('[SqlSystemVersionRepository] History query failed: ' . $e->getMessage());

            return ['items' => [], 'total' => 0, 'page' => $page, 'per_page' => $perPage];
        }
    }

    /** @param array<string, mixed> $entry */
    private function insertIntoPrefixedTable(string $targetPrefix, array $entry): int
    {
        $table = $this->resolveSafeTable($targetPrefix);
        $cols = $table !== null ? $this->discoverAvailableColumns($table) : [];
        if ($table === null || $cols === []) {
            return 0;
        }
        $insertCols = [];
        $placeholders = [];
        $params = [];
        foreach ($this->buildInsertCandidateMap($targetPrefix, $entry) as $colName => $value) {
            if (!in_array($colName, $cols, true)) {
                continue;
            }
            $insertCols[] = '`' . $colName . '`';
            $placeholders[] = ':p_' . $colName;
            $params[':p_' . $colName] = $value;
        }
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            SqlIdentifierValidator::quote($table), implode(', ', $insertCols), implode(', ', $placeholders)
        );
        try {
            $this->pdo->prepare($sql)->execute($params);
            $id = (int) $this->pdo->lastInsertId();
            if ($id <= 0) {
                throw new UpdaterException("System version insert into {$table} returned invalid ID 0.");
            }
            return $id;
        } catch (PDOException $e) {
            throw new UpdaterException(
                "Failed to persist system version history in {$table}: " . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function buildInsertCandidateMap(string $targetPrefix, array $entry): array
    {
        $rawLog = $entry['execution_log'] ?? ($entry['execution_log_json'] ?? null);
        $strLog = is_string($rawLog) && trim($rawLog) !== '' ? $rawLog : null;
        $encodedLog = is_array($rawLog)
            ? (string) json_encode($rawLog, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $strLog;
        $matchedTier = AppTier::tryFromPrefix($targetPrefix);
        $defaultProfile = $matchedTier !== null ? $matchedTier->value : 'panel';

        return [
            'version'            => trim((string) ($entry['version'] ?? self::INITIAL_BASELINE_VERSION)),
            'from_version'       => $entry['from_version'] ?? null,
            self::COL_EPOCH      => max(1, (int) ($entry['epoch'] ?? 1)),
            'operation_type'     => (string) ($entry['operation_type'] ?? 'manual_zip'),
            self::COL_STATUS     => (string) ($entry['status'] ?? self::STATUS_INSTALLED),
            'profile'            => (string) ($entry['profile'] ?? $defaultProfile),
            'package_filename'   => $entry['package_filename'] ?? null,
            'package_size_bytes' => $entry['package_size_bytes'] ?? null,
            'package_checksum'   => $entry['package_checksum'] ?? null,
            'signing_key_id'     => $entry['signing_key_id'] ?? null,
            'files_updated'      => max(0, (int) ($entry['files_updated'] ?? 0)),
            'files_deleted'      => max(0, (int) ($entry['files_deleted'] ?? 0)),
            'schema_changes'     => max(0, (int) ($entry['schema_changes'] ?? 0)),
            'duration_ms'        => max(0, (int) ($entry['duration_ms'] ?? 0)),
            'backup_reference'   => $entry['backup_reference'] ?? null,
            'actor_id'           => $entry['actor_id'] ?? null,
            'applied_by'         => (string) ($entry['applied_by'] ?? 'system:update'),
            'execution_log_json' => $encodedLog,
            'installed_at'       => (string) ($entry['installed_at'] ?? date('Y-m-d H:i:s')),
            self::COL_SPECIAL_ACCESS => (int) ($entry['special_access'] ?? 1),
        ];
    }

    /** @return list<string> */
    private function discoverAvailableColumns(string $table): array
    {
        $cacheKey = $this->buildInstanceCacheKey($table);
        if (isset(self::$columnCache[$cacheKey])) {
            return self::$columnCache[$cacheKey];
        }
        $found = [];
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $quoted = SqlIdentifierValidator::quote($table);
            $stmt = $driver === 'sqlite'
                ? $this->pdo->query("PRAGMA table_info({$quoted})")
                : $this->pdo->query("SHOW COLUMNS FROM {$quoted}");
            foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
                $name = is_array($row) ? (string) ($row['name'] ?? ($row['Field'] ?? '')) : '';
                if ($name !== '' && in_array($name, self::ALL_COLUMNS, true)) {
                    $found[] = $name;
                }
            }
        } catch (PDOException $e) {
            if (!$this->isMissingTableException($e)) {
                error_log('[SqlSystemVersionRepository] Schema column discovery notice: ' . $e->getMessage());
            }

            return [];
        }
        if ($found !== []) {
            RuntimeMemoryRegistry::register(self::class);
            BoundedLruMap::put(self::$columnCache, $cacheKey, $found, 32, self::class);
        }

        return $found;
    }

    private function isMissingTableException(PDOException $e): bool
    {
        $msg = strtolower($e->getMessage());

        return (string) $e->getCode() === '42S02'
            || str_contains($msg, 'no such table')
            || str_contains($msg, "doesn't exist");
    }

    private function resolveSafeTable(string $targetPrefix): ?string
    {
        $table = $targetPrefix . self::TABLE_SUFFIX;

        return SqlIdentifierValidator::isValid($table) ? $table : null;
    }

    /** @param list<string> $cols */
    private function formatColumnSelectList(array $cols): string
    {
        return implode(', ', array_map(static fn(string $c): string => '`' . $c . '`', $cols));
    }

    /** @param list<string> $cols */
    private function buildChronologicalOrderClause(array $cols): string
    {
        $parts = [];
        if (in_array('operation_type', $cols, true)) {
            $parts[] = "(CASE WHEN `operation_type` = 'initial_install' THEN 0 ELSE 1 END) DESC";
        }
        if (in_array('installed_at', $cols, true)) {
            $parts[] = '`installed_at` DESC';
        }
        if (in_array(self::COL_EPOCH, $cols, true)) {
            $parts[] = '`epoch` DESC';
        }
        $parts[] = '`id` DESC';

        return 'ORDER BY ' . implode(', ', $parts);
    }

    private function buildInstanceCacheKey(string $scope): string
    {
        return spl_object_id($this->pdo) . ':' . $scope;
    }
}
