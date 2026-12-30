<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Installer\Service\SqlPrefixTransformerService;
use App\Core\Installer\Service\SqlStatementSplitter;
use App\Core\Installer\Service\TierDmlPrefixGuard;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Module\Domain\Repository\DeferredRelationsRepositoryInterface;
use App\Core\Module\Infrastructure\Repository\SqlDeferredRelationsRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * Manages deferred binding of cross-module relations (`1:M`, `M:M`, and `Grid`), skipping
 * tuples referencing omitted optional module packs cleanly without failing tier installation.
 */
final class DeferredRelationsManager implements ResettableCacheInterface
{
    private const string RELATION_INSERT_PATTERN =
        '/^(INSERT\s+(?:(?:OR\s+REPLACE|IGNORE)\s+)?INTO\s+`?[a-z0-9_]+'
        . '(core_relation_(?:1m|mm|grid)_records|core_grid_tab_records)`?\s*\(([^)]+)\)\s*VALUES)\s*'
        . '([\s\S]*?)(\s*ON\s+DUPLICATE\s+KEY\s+UPDATE[\s\S]*|;)?$/i';

    /** @var array<string, array{ids: array<int, true>, names: array<string, int>}> */
    private static array $catalogCache = [];
    /** @var list<string> */
    private array $pendingSqlFiles = [];

    public function __construct(private readonly ?DeferredRelationsRepositoryInterface $repository = null) {}

    public static function clearCache(): void { self::$catalogCache = []; }
    public static function resetMemoryState(): void { self::clearCache(); }

    public static function invalidateCatalog(
        PDO|DeferredRelationsRepositoryInterface|null $pdo = null, ?string $tablePrefix = null,
    ): void {
        if ($pdo === null) {
            self::$catalogCache = [];
            return;
        }
        $pdoKey = spl_object_id($pdo) . ':';
        foreach (array_keys(self::$catalogCache) as $k) {
            if (($tablePrefix !== null && $k === $pdoKey . $tablePrefix)
                || ($tablePrefix === null && str_starts_with($k, $pdoKey))
            ) {
                unset(self::$catalogCache[$k]);
            }
        }
    }

    public function queueRelationSql(string $filePath): void
    {
        if (file_exists($filePath) && !in_array($filePath, $this->pendingSqlFiles, true)) {
            $this->pendingSqlFiles[] = $filePath;
        }
    }

    /** @return list<string> */
    public function getPendingSqlFiles(): array { return $this->pendingSqlFiles; }
    public function clearQueue(): void { $this->pendingSqlFiles = []; }

    public function applyPendingRelations(
        PDO|DeferredRelationsRepositoryInterface $pdo, ?string $tablePrefix = null,
    ): int {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(), 'table_prefix'
        );
        $repo = $this->resolveRepository($pdo);
        $tx = new SqlPrefixTransformerService();
        $catalog = $this->loadInstalledModuleCatalog($pdo, $repo, $prefix, refreshCache: true);
        $executed = 0;
        foreach ($this->pendingSqlFiles as $file) {
            $stmts = $this->readRelationStatements($file);
            if ($stmts !== [] && $this->executeFileStatements($repo, $tx, $stmts, $prefix, $file, $catalog)) {
                $executed++;
            }
        }
        $this->pendingSqlFiles = [];
        return $executed;
    }

    public function isModulePairReady(
        PDO|DeferredRelationsRepositoryInterface $pdo,
        int|string $sourceModule,
        int|string $targetModule,
        ?string $tablePrefix = null,
    ): bool {
        return $this->resolveModuleId($pdo, $sourceModule, $tablePrefix) !== null
            && $this->resolveModuleId($pdo, $targetModule, $tablePrefix) !== null;
    }

    public function resolveModuleId(
        PDO|DeferredRelationsRepositoryInterface $pdo, int|string $module, ?string $tablePrefix = null,
    ): ?int {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(), 'table_prefix'
        );
        $repo = $this->resolveRepository($pdo);
        $catalog = $this->loadInstalledModuleCatalog($pdo, $repo, $prefix);
        if ($catalog !== null) {
            return self::lookupCatalogModuleId($catalog, $module);
        }
        return $repo->findModuleId($prefix, $module);
    }

    /**
     * @param array{name: string, label: string, source_module: int|string, target_module: int|string,
     *     target_field_key: string, relation_type?: string, allowed_actions?: string, sort_order?: int} $data
     */
    public function registerRelation1M(
        PDO|DeferredRelationsRepositoryInterface $pdo, array $data, ?string $tablePrefix = null,
    ): bool {
        $prefix = SqlIdentifierValidator::assertIdentifier(
            $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix(), 'table_prefix'
        );
        $sourceId = $this->resolveModuleId($pdo, $data['source_module'], $prefix);
        $targetId = $sourceId !== null ? $this->resolveModuleId($pdo, $data['target_module'], $prefix) : null;
        if ($sourceId === null || $targetId === null) {
            return false;
        }
        return $this->resolveRepository($pdo)->upsertRelation1M($prefix, $sourceId, $targetId, $data);
    }

    private function resolveRepository(
        PDO|DeferredRelationsRepositoryInterface $pdo,
    ): DeferredRelationsRepositoryInterface {
        return $pdo instanceof DeferredRelationsRepositoryInterface
            ? $pdo
            : ($this->repository ?? new SqlDeferredRelationsRepository($pdo));
    }

    /** @param array{ids: array<int, true>, names: array<string, int>} $catalog */
    private static function lookupCatalogModuleId(array $catalog, int|string $module): ?int
    {
        if (is_int($module)) {
            return ($module > 0 && isset($catalog['ids'][$module])) ? $module : null;
        }
        $slug = strtolower(trim($module));
        return $slug !== '' ? ($catalog['names'][$slug] ?? null) : null;
    }

    /** @return list<string> */
    private function readRelationStatements(string $file): array
    {
        $sql = is_file($file) ? file_get_contents($file) : false;
        return ($sql === false || trim($sql) === '')
            ? [] : SqlStatementSplitter::split(SqlStatementSplitter::cleanComments($sql));
    }

    /** @param list<string> $statements @param array{ids: array<int, true>, names: array<string, int>}|null $catalog */
    private function executeFileStatements(
        DeferredRelationsRepositoryInterface $repo, SqlPrefixTransformerService $tx,
        array $statements, string $prefix, string $file, ?array $catalog,
    ): bool {
        try {
            foreach ($statements as $statement) {
                $transformed = $tx->transform($statement, $prefix);
                $filtered = $catalog !== null ? self::filterRelationStatement($transformed, $catalog) : $transformed;
                if ($filtered !== null) {
                    TierDmlPrefixGuard::assertAllowed($filtered, $prefix, basename($file));
                    $repo->executeStatement($filtered);
                }
            }
            return true;
        } catch (PDOException $e) {
            error_log(sprintf('[DeferredRelationsManager] Failed executing %s: %s', $file, $e->getMessage()));
            return false;
        }
    }

    /** @return array{ids: array<int, true>, names: array<string, int>}|null */
    private function loadInstalledModuleCatalog(
        PDO|DeferredRelationsRepositoryInterface $keyOwner, DeferredRelationsRepositoryInterface $repo,
        string $prefix, bool $refreshCache = false,
    ): ?array {
        $cacheKey = spl_object_id($keyOwner) . ':' . $prefix;
        if (!$refreshCache && isset(self::$catalogCache[$cacheKey])) {
            return self::$catalogCache[$cacheKey];
        }
        $rows = $repo->loadModuleCatalogRows($prefix);
        if (is_array($rows)) {
            RuntimeMemoryRegistry::register(self::class);
            self::$catalogCache[$cacheKey] = self::indexCatalogRows($rows);
        }
        return is_array($rows) ? self::$catalogCache[$cacheKey] : null;
    }

    /** @param array<int, mixed> $rows @return array{ids: array<int, true>, names: array<string, int>} */
    private static function indexCatalogRows(array $rows): array
    {
        [$ids, $names] = [[], []];
        foreach ($rows as $row) {
            $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
            $slug = is_array($row) ? strtolower(trim((string) ($row['name'] ?? ''))) : '';
            if ($id > 0) {
                $ids[$id] = true;
                if ($slug !== '') {
                    $names[$slug] = $id;
                }
            }
        }
        return ['ids' => $ids, 'names' => $names];
    }

    /** @param array{ids: array<int, true>, names: array<string, int>} $catalog */
    private static function filterRelationStatement(string $sql, array $catalog): ?string
    {
        if (preg_match(self::RELATION_INSERT_PATTERN, trim($sql), $m) !== 1) {
            return $sql;
        }
        $kind = strtolower($m[2]);
        $cols = array_map(static fn(string $c): string => strtolower(trim($c, " `\t\r\n")), explode(',', $m[3]));
        if (!self::hasFilterableModuleColumns($kind, $cols)) {
            return $sql;
        }
        $kept = array_values(array_filter(
            self::extractValueTuples($m[4]),
            static fn(string $t): bool =>
                self::isRelationTupleInstalled($kind, $cols, self::splitTupleFields($t), $catalog)
        ));
        $tail = isset($m[5]) && trim($m[5]) !== ';' ? ' ' . trim($m[5]) : '';

        return $kept === [] ? null : $m[1] . ' ' . implode(', ', $kept) . $tail;
    }

    /** @param list<string> $cols */
    private static function hasFilterableModuleColumns(string $kind, array $cols): bool
    {
        return match ($kind) {
            'core_relation_1m_records' =>
                in_array('source_module_id', $cols, true) && in_array('target_module_id', $cols, true),
            'core_relation_mm_records' =>
                in_array('source_module_ids', $cols, true) && in_array('target_module_ids', $cols, true),
            'core_relation_grid_records', 'core_grid_tab_records' => in_array('module_id', $cols, true),
            default => false,
        };
    }

    /**
     * @param list<string> $cols @param list<string> $fields
     * @param array{ids: array<int, true>, names: array<string, int>} $catalog
     */
    private static function isRelationTupleInstalled(string $kind, array $cols, array $fields, array $catalog): bool
    {
        $valAt = static function (string $col) use ($cols, $fields): ?string {
            $idx = array_search($col, $cols, true);
            return is_int($idx) ? ($fields[$idx] ?? '') : null;
        };
        if ($kind === 'core_relation_1m_records') {
            $poly = $valAt('target_module_ids');
            return self::isModuleIdTokenInstalled((string) $valAt('source_module_id'), $catalog['ids'], false)
                && self::isModuleIdTokenInstalled((string) $valAt('target_module_id'), $catalog['ids'], false)
                && ($poly === null || self::isModuleIdTokenInstalled($poly, $catalog['ids'], true));
        }
        if ($kind === 'core_relation_mm_records') {
            return self::isModuleIdTokenInstalled((string) $valAt('source_module_ids'), $catalog['ids'], false)
                && self::isModuleIdTokenInstalled((string) $valAt('target_module_ids'), $catalog['ids'], false);
        }
        $params = $valAt('widget_params');
        return self::isModuleIdTokenInstalled((string) $valAt('module_id'), $catalog['ids'], false)
            && ($params === null || self::areGridWidgetParamsInstalled($params, $catalog));
    }

    /** @param array<int, true> $installedIds */
    private static function isModuleIdTokenInstalled(string $rawToken, array $installedIds, bool $allowNull): bool
    {
        $unquoted = self::unquoteSqlLiteral($rawToken);
        if ($unquoted === null) {
            return $allowNull;
        }
        if (ctype_digit($unquoted)) {
            return isset($installedIds[(int) $unquoted]);
        }
        $decoded = json_decode($unquoted, true);
        return is_array($decoded) && $decoded !== []
            && array_all($decoded, static fn(mixed $v): bool => is_numeric($v) && isset($installedIds[(int) $v]));
    }

    /** @param array{ids: array<int, true>, names: array<string, int>} $catalog */
    private static function areGridWidgetParamsInstalled(string $rawParams, array $catalog): bool
    {
        $unquoted = self::unquoteSqlLiteral($rawParams);
        $decoded = ($unquoted !== null && $unquoted !== '') ? json_decode($unquoted, true) : null;
        if (!is_array($decoded)) {
            return true;
        }
        $checkSlug = static function (string $key) use ($decoded, $catalog): bool {
            $slug = strtolower(trim((string) ($decoded[$key] ?? '')));
            return $slug === '' || isset($catalog['names'][$slug]);
        };
        $checkId = static fn(string $key): bool =>
            !isset($decoded[$key]) || !is_numeric($decoded[$key]) || isset($catalog['ids'][(int) $decoded[$key]]);
        return array_all(['source_module', 'target_module'], $checkSlug)
            && array_all(['source_module_id', 'target_module_id'], $checkId);
    }

    private static function unquoteSqlLiteral(string $rawToken): ?string
    {
        $trimmed = trim($rawToken);
        if ($trimmed === '' || strcasecmp($trimmed, 'NULL') === 0) {
            return null;
        }
        $isQuoted = str_starts_with($trimmed, "'") && str_ends_with($trimmed, "'") && strlen($trimmed) >= 2;
        return $isQuoted
            ? str_replace(["''", "\\'", '\\"', '\\\\'], ["'", "'", '"', '\\'], substr($trimmed, 1, -1))
            : $trimmed;
    }

    /** @return list<string> */
    private static function extractValueTuples(string $valuesSql): array
    {
        [$tuples, $inStr, $depth, $start, $i, $len] = [[], false, 0, -1, 0, strlen($valuesSql)];
        while ($i < $len) {
            $ch = $valuesSql[$i];
            if ($inStr) {
                [$inStr, $i] = self::advanceQuotedIndex($valuesSql, $i, $len);
                $i++;
                continue;
            }
            if ($ch === "'") {
                $inStr = true;
            } elseif ($ch === '(') {
                $start = $depth === 0 ? $i : $start;
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0 && $start >= 0) {
                    $tuples[] = substr($valuesSql, $start, $i - $start + 1);
                    $start = -1;
                }
            }
            $i++;
        }

        return $tuples;
    }

    /** @return list<string> */
    private static function splitTupleFields(string $tuple): array
    {
        $inner = substr($tuple, 1, -1);
        [$fields, $cur, $inStr, $depth, $i, $len] = [[], '', false, 0, 0, strlen($inner)];
        while ($i < $len) {
            $ch = $inner[$i];
            if ($inStr) {
                [$inStr, $nextIdx] = self::advanceQuotedIndex($inner, $i, $len);
                $cur .= substr($inner, $i, $nextIdx - $i + 1);
                $i = $nextIdx + 1;
                continue;
            }
            if ($ch === ',' && $depth === 0) {
                $fields[] = trim($cur);
                $cur = '';
                $i++;
                continue;
            }
            $inStr = $ch === "'";
            $depth += ($ch === '(' ? 1 : 0) - ($ch === ')' ? 1 : 0);
            $cur .= $ch;
            $i++;
        }
        $fields[] = trim($cur);

        return $fields;
    }

    /** @return array{0: bool, 1: int} */
    private static function advanceQuotedIndex(string $sql, int $idx, int $len): array
    {
        $ch = $sql[$idx];
        $isEscaped = ($ch === '\\' && $idx + 1 < $len) || ($ch === "'" && ($sql[$idx + 1] ?? '') === "'");

        return $isEscaped ? [true, $idx + 1] : [$ch !== "'", $idx];
    }
}
