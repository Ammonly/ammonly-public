<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\EngineRecordCompanionActivityRepositoryInterface;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Repository\SqlEngineRecordCompanionActivityRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use PDO;
use WeakMap;

/**
 * Batch-loads and caches record display labels grouped by target table with `special_access = 1`,
 * Helpdesk `company_id` isolation, optional `PermissionGuard::canRecord()` BOLA checks,
 * strict `SqlIdentifierValidator::quote()` quoting, and actor/tenant-scoped cache keys.
 */
final class ScopedRecordLabelBatchLoader implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 512;
    private const int MAX_IDS_PER_CHUNK = 500;
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string COL_COMPANY_ID = 'company_id';
    private const string VIEW_ALL_COMPANIES = 'all_companies';

    /** @var array<string, array{label: string, unlinked: bool}> */
    private static array $displayCache = [];

    /** @var WeakMap<PDO, int>|null */
    private static ?WeakMap $pdoSequenceMap = null;
    private static int $nextPdoSeq = 0;

    public function __construct(
        private readonly ?PermissionGuard $guard = null,
        private readonly ?EngineRecordCompanionActivityRepositoryInterface $repository = null,
    ) {}

    public static function clearCache(): void { self::$displayCache = []; }
    public static function resetMemoryState(): void { self::clearCache(); }

    public function isContextDenied(?PermissionContext $context, string $moduleName = ''): bool
    {
        if ($context === null) {
            return false;
        }
        return !$context->isAuthenticated()
            || ($this->isCompanyIsolatedTenantScoped($context, $moduleName)
                && ($context->actorCompanyId === null || $context->actorCompanyId <= 0));
    }

    public function buildActorScopeKey(?PermissionContext $context, string $moduleName = ''): string
    {
        if ($context === null) {
            return 'ctx:none';
        }
        $allCompanies = $this->hasAllCompaniesView($context, $moduleName) ? 1 : 0;
        $emailHash = $context->actorEmail !== null && $context->actorEmail !== ''
            ? substr(hash('sha256', strtolower($context->actorEmail)), 0, 8) : '0';

        return sprintf(
            '%s:p%d:a%d:ac%d:e%s',
            $context->getCacheScopeKey(),
            $context->actorProfileId ?? 0,
            $context->actorAccessId ?? 0,
            $allCompanies,
            $emailHash
        );
    }

    /**
     * @param array{table: string, pk: string, cols: list<string>, module: string} $targetSpec
     * @param list<int|string>                                                     $ids
     * @param callable(array<string, mixed>, string): ?string                      $formatter
     * @return array<string, string>
     */
    public function batchLoadFormattedLabels(
        PDO $pdo, array $targetSpec, array $ids, callable $formatter, ?PermissionContext $context = null,
    ): array {
        return $this->batchLoadInternal($pdo, $targetSpec, $ids, $formatter, $context, false)['labels'];
    }

    /**
     * @param array{table: string, pk: string, cols: list<string>, module: string} $targetSpec
     * @param list<int|string>                                                     $ids
     * @param callable(array<string, mixed>, string): ?string                      $formatter
     * @return array{labels: array<string, string>, unlinked: array<string, bool>}
     */
    public function batchLoadDisplayLabelsAndLinkability(
        PDO $pdo, array $targetSpec, array $ids, callable $formatter, ?PermissionContext $context = null,
    ): array {
        return $this->batchLoadInternal($pdo, $targetSpec, $ids, $formatter, $context, true);
    }

    /**
     * @param array{table: string, pk: string, cols: list<string>, module: string} $targetSpec
     * @param list<int|string> $ids
     * @param callable(array<string, mixed>, string): ?string $formatter
     * @return array{labels: array<string, string>, unlinked: array<string, bool>}
     */
    private function batchLoadInternal(
        PDO $pdo, array $targetSpec, array $ids, callable $formatter,
        ?PermissionContext $context, bool $allowUnlinkedCrmLabels,
    ): array {
        $table = trim($targetSpec['table']);
        $pk = trim($targetSpec['pk']) !== '' ? trim($targetSpec['pk']) : 'id';
        $moduleName = trim($targetSpec['module']);
        $normalizedIds = $this->normalizeUniqueIds($ids);
        $validIds = $table !== '' && SqlIdentifierValidator::isValid($table) && SqlIdentifierValidator::isValid($pk);
        if (
            $normalizedIds === []
            || !$validIds
            || $this->isContextDenied($context, $moduleName)
            || $this->isMissingPhysicalTable($pdo, $table)
        ) {
            return ['labels' => [], 'unlinked' => []];
        }
        $safeCols = array_values(array_unique(array_filter(
            array_map('trim', $targetSpec['cols']),
            static fn(string $col): bool => $col !== '' && SqlIdentifierValidator::isValid($col)
        )));
        $cachePrefix = sprintf(
            '%s:%d:%s:%s:%s:%s:', $allowUnlinkedCrmLabels ? 'disp' : 'strict',
            self::getPdoKey($pdo), $this->buildActorScopeKey($context, $moduleName),
            $table, $pk, implode(',', $safeCols)
        );
        [$labels, $unlinked, $missingIds] = $this->partitionDisplayCache($normalizedIds, $cachePrefix);
        if ($missingIds !== []) {
            $spec = [
                'table' => $table, 'pk' => $pk, 'cols' => $safeCols,
                'module' => $moduleName, 'unlinked_crm' => $allowUnlinkedCrmLabels,
            ];
            foreach ($this->queryMissingIds($pdo, $spec, $missingIds, $formatter, $context) as $idKey => $entry) {
                $labels[$idKey] = $entry['label'];
                if ($entry['unlinked']) {
                    $unlinked[$idKey] = true;
                }
                BoundedLruMap::put(
                    self::$displayCache, $cachePrefix . $idKey, $entry, self::MAX_CACHE_ENTRIES, self::class
                );
            }
        }
        return ['labels' => $labels, 'unlinked' => $unlinked];
    }

    /**
     * @param array{table: string, pk: string, cols: list<string>, module: string, unlinked_crm: bool} $targetSpec
     * @param list<string> $missingIds
     * @param callable(array<string, mixed>, string): ?string $formatter
     * @return array<string, array{label: string, unlinked: bool}>
     */
    private function queryMissingIds(
        PDO $pdo, array $targetSpec, array $missingIds, callable $formatter, ?PermissionContext $context,
    ): array {
        $table = $targetSpec['table'];
        $pk = $targetSpec['pk'];
        $moduleName = $targetSpec['module'];
        $isReal = SqlModuleCatalogReader::isRealDriver($pdo);
        $physicalCols = $isReal ? SqlTableSchemaHelper::getTableColumns($pdo, $table) : [];
        if ($isReal && ($physicalCols === [] || !isset($physicalCols[$pk]))) {
            return [];
        }
        $selectCols = $this->buildSelectColumnList($pk, $targetSpec['cols'], $physicalCols, $context !== null);
        $quotedTable = SqlIdentifierValidator::quote($table);
        $coOwners = $context !== null && $isReal
            ? (new CoOwnerSnapshotColumn())->expressionForTable($pdo, $table, $quotedTable, $pk) : null;
        $colSql = implode(', ', array_map(
            static fn(string $col): string => $col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null
                ? $coOwners : SqlIdentifierValidator::quote($col),
            $selectCols
        ));
        $quotedPk = SqlIdentifierValidator::quote($pk);
        [$scopeSql, $scopeParams] = $this->buildScopePredicates(
            $table, $quotedPk, $moduleName, $physicalCols, $context
        );
        return $this->executeChunkedBatchQuery(
            $pdo,
            ['sqlHead' => "SELECT {$colSql} FROM {$quotedTable} WHERE {$quotedPk} IN ", 'scopeSql' => $scopeSql],
            [
                'ids' => $missingIds, 'scopeParams' => $scopeParams, 'pk' => $pk,
                'module' => $moduleName, 'unlinked_crm' => $targetSpec['unlinked_crm'],
            ],
            $formatter,
            $context
        );
    }

    /**
     * @param array{sqlHead: string, scopeSql: string} $sqlParts
     * @param array{ids: list<string>, scopeParams: list<mixed>, pk: string, module: string, unlinked_crm: bool} $meta
     * @param callable(array<string, mixed>, string): ?string $formatter
     * @return array<string, array{label: string, unlinked: bool}>
     */
    private function executeChunkedBatchQuery(
        PDO $pdo, array $sqlParts, array $meta, callable $formatter, ?PermissionContext $context,
    ): array {
        $loaded = [];
        try {
            foreach (array_chunk($meta['ids'], self::MAX_IDS_PER_CHUNK) as $chunk) {
                $rows = $this->fetchChunkRows($pdo, $sqlParts, $chunk, $meta['scopeParams']);
                $this->appendAuthorizedChunkLabels($rows, $meta, $formatter, $context, $loaded);
            }
        } catch (Exception $e) {
            error_log('[ScopedRecordLabelBatchLoader] batch query failed: ' . $e->getMessage());
        }
        return $loaded;
    }

    /**
     * @param array{sqlHead: string, scopeSql: string} $sqlParts
     * @param list<string>                             $chunk
     * @param list<mixed>                              $scopeParams
     * @return array<int, array<string, mixed>>
     */
    private function fetchChunkRows(PDO $pdo, array $sqlParts, array $chunk, array $scopeParams): array
    {
        $repo = $this->repository ?? new SqlEngineRecordCompanionActivityRepository($pdo);

        return $repo->fetchChunkedRecordLabelRows($sqlParts['sqlHead'], $sqlParts['scopeSql'], $chunk, $scopeParams);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array{
     *     ids: list<string>, scopeParams: list<mixed>, pk: string, module: string, unlinked_crm: bool
     * } $queryMeta
     * @param callable(array<string, mixed>, string): ?string     $formatter
     * @param array<string, array{label: string, unlinked: bool}> $loaded
     */
    private function appendAuthorizedChunkLabels(
        array $rows,
        array $queryMeta,
        callable $formatter,
        ?PermissionContext $context,
        array &$loaded,
    ): void {
        $pk = $queryMeta['pk'];
        $moduleName = $queryMeta['module'];
        $allowUnlinked = $queryMeta['unlinked_crm']
            && ($context === null || !TierAccessPolicy::hasCompanyIsolationForContext($context));
        foreach ($rows as $row) {
            $idKey = isset($row[$pk]) ? trim((string) $row[$pk]) : '';
            if ($idKey === '' || !$this->isRowActive($row)) {
                continue;
            }
            $permitted = $this->isRowLinkPermitted($row, $moduleName, $context);
            if (!$permitted && !$allowUnlinked) {
                continue;
            }
            $label = $formatter($row, $idKey);
            if ($label !== null && $label !== '') {
                $loaded[$idKey] = ['label' => $label, 'unlinked' => !$permitted];
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function isRowActive(array $row): bool
    {
        return !array_key_exists(self::COL_SPECIAL_ACCESS, $row) || (int) $row[self::COL_SPECIAL_ACCESS] === 1;
    }

    /** @param array<string, mixed> $row */
    private function isRowLinkPermitted(array $row, string $moduleName, ?PermissionContext $context): bool
    {
        if ($this->guard === null || $context === null || $moduleName === '') {
            return true;
        }
        if (!$this->guard->canView($context, 'module', $moduleName)) {
            return false;
        }
        $hasOwner = array_key_exists('owner', $row) || array_key_exists('owner_id', $row)
            || array_key_exists('user_id', $row) || array_key_exists('created_by', $row);

        return !$hasOwner || $this->guard->canRecord($context, $row + ['module_name' => $moduleName], 'read');
    }

    /** @param array<string, mixed> $physicalCols @return array{0: string, 1: list<mixed>} */
    private function buildScopePredicates(
        string $table, string $quotedPk, string $moduleName, array $physicalCols, ?PermissionContext $context,
    ): array {
        $clauses = isset($physicalCols[self::COL_SPECIAL_ACCESS])
            ? [SqlIdentifierValidator::quote(self::COL_SPECIAL_ACCESS) . ' = 1'] : [];
        $params = [];
        if ($context !== null && $this->isCompanyIsolatedTenantScoped($context, $moduleName)) {
            $companyId = (int) $context->actorCompanyId;
            if (isset($physicalCols[self::COL_COMPANY_ID])) {
                $clauses[] = SqlIdentifierValidator::quote(self::COL_COMPANY_ID) . ' = ?';
                $params[] = $companyId;
            } elseif (str_ends_with($table, 'mod_companies_records')) {
                $clauses[] = $quotedPk . ' = ?';
                $params[] = $companyId;
            }
        }
        return [$clauses !== [] ? ' AND ' . implode(' AND ', $clauses) : '', $params];
    }

    /** @param list<string> $requestedCols @param array<string, mixed> $physicalCols @return list<string> */
    private function buildSelectColumnList(
        string $pk, array $requestedCols, array $physicalCols, bool $includeSecurityCols,
    ): array {
        $selected = [$pk];
        foreach ($requestedCols as $col) {
            if ($physicalCols === [] || isset($physicalCols[$col])) {
                $selected[] = $col;
            }
        }
        if ($includeSecurityCols && $physicalCols !== []) {
            foreach (RecordSecurityRowReader::SECURITY_COLUMNS as $secCol) {
                if (isset($physicalCols[$secCol])) {
                    $selected[] = $secCol;
                }
            }
        }
        return array_values(array_unique($selected));
    }

    private function isCompanyIsolatedTenantScoped(PermissionContext $context, string $moduleName): bool
    {
        return TierAccessPolicy::hasCompanyIsolationForContext($context)
            && !$this->hasAllCompaniesView($context, $moduleName);
    }

    private function hasAllCompaniesView(PermissionContext $context, string $moduleName): bool
    {
        $resolvedTier = AppTier::tryFromTierId($context->actorTierId);
        $fallbackMod = $resolvedTier !== null ? $resolvedTier->value : 'companies';

        return $this->guard !== null && $this->guard->canView(
            $context,
            self::VIEW_ALL_COMPANIES,
            $moduleName !== '' ? $moduleName : $fallbackMod
        );
    }

    /** @param list<int|string> $ids @return list<string> */
    private function normalizeUniqueIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            $str = trim((string) $id);
            if ($str !== '' && $str !== '0') {
                $unique[$str] = true;
            }
        }
        return array_keys($unique);
    }

    /** @param list<string> $ids @return array{0: array<string, string>, 1: array<string, bool>, 2: list<string>} */
    private function partitionDisplayCache(array $ids, string $cachePrefix): array
    {
        $labels = $unlinked = $missing = [];
        foreach ($ids as $idKey) {
            $cached = BoundedLruMap::get(self::$displayCache, $cachePrefix . $idKey);
            if (is_array($cached) && isset($cached['label'])) {
                $labels[$idKey] = (string) $cached['label'];
                if (!empty($cached['unlinked'])) {
                    $unlinked[$idKey] = true;
                }
            } else {
                $missing[] = $idKey;
            }
        }
        return [$labels, $unlinked, $missing];
    }

    private function isMissingPhysicalTable(PDO $pdo, string $table): bool
    {
        return $this->repository === null
            && SqlModuleCatalogReader::isRealDriver($pdo)
            && !SqlTableSchemaHelper::tableExists($pdo, $table);
    }

    private static function getPdoKey(PDO $pdo): int
    {
        self::$pdoSequenceMap ??= new WeakMap();
        if (!isset(self::$pdoSequenceMap[$pdo])) {
            self::$pdoSequenceMap[$pdo] = ++self::$nextPdoSeq;
        }
        return self::$pdoSequenceMap[$pdo];
    }
}
