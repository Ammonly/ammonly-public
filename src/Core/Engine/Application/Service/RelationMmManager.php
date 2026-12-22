<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\Relation\RelationMmFieldResolver;
use App\Core\Engine\Application\Service\Relation\RelationMmLinkHookRegistry;
use App\Core\Engine\Application\Service\Relation\RelationMmPivotSchemaResolver;
use App\Core\Engine\Application\Service\Relation\RelationMmQueryResolver;
use App\Core\Engine\Application\Service\Relation\RelationMmRecordAuthorizer;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use PDO;

/**
 * M:M Relation Application Service.
 *
 * Manages Many-to-Many association operations across modules with strict fail-closed CBAC,
 * source/target BOLA verification, Helpdesk company isolation, and safe column projection.
 */
final readonly class RelationMmManager
{
    private const string COL_TARGET_ID = 't.`id`';
    private const int DEFAULT_RELATED_LIMIT = 100;
    private const int MAX_RELATED_LIMIT = 500;

    private RelationMmFieldResolver $fieldResolver;
    private RelationMmQueryResolver $queryResolver;
    private RelationMmRecordAuthorizer $authorizer;
    private RelationMmLinkHookRegistry $linkHookRegistry;

    public function __construct(
        private MetadataRepositoryInterface $metadata,
        private PDO $pdo,
        ?RelationMmFieldResolver $fieldResolver = null,
        ?RelationMmQueryResolver $queryResolver = null,
        ?PermissionGuard $guard = null,
        ?RelationMmLinkHookRegistry $linkHookRegistry = null,
    ) {
        $this->fieldResolver = $fieldResolver ?? new RelationMmFieldResolver();
        $this->queryResolver = $queryResolver ?? new RelationMmQueryResolver($guard, null, $pdo);
        $this->authorizer = new RelationMmRecordAuthorizer($pdo, $guard ?? $this->queryResolver->getGuard());
        $this->linkHookRegistry = $linkHookRegistry ?? new RelationMmLinkHookRegistry();
    }

    /** Resolves the M:M relation definition between source module and target module. */
    public function resolveMmRelation(string $sourceModuleName, string $targetModuleName): ?RelationMmMetadata
    {
        $sourceModule = $this->metadata->findModule($sourceModuleName);
        $relations = $this->metadata->findMmRelationsBySourceModule($sourceModule->id);

        return array_find(
            $relations,
            static fn(RelationMmMetadata $rel): bool => $rel->targetModuleName === $targetModuleName
        );
    }

    /**
     * Fetches linked records for a given source record and target module.
     *
     * @return array{
     *     target_module: ModuleMetadata,
     *     fields: array<FieldMetadata>,
     *     records: array<int, array<string, mixed>>,
     *     total: int
     * }
     */
    public function fetchRelatedRecords(
        string $sourceModuleName,
        int $sourceRecordId,
        string $targetModuleName,
        ?PermissionContext $context = null,
        int $limit = self::DEFAULT_RELATED_LIMIT,
    ): array {
        $sourceModule = $this->metadata->findModule($sourceModuleName);
        $targetModule = $this->metadata->findModule($targetModuleName);
        $relation = $this->resolveMmRelation($sourceModuleName, $targetModuleName);

        if (
            !$this->authorizer->hasValidRelationContext($sourceModule, $targetModule, $relation, $context)
            || !$this->authorizer->canAccessRecord($sourceModule, $sourceRecordId, $context, 'read')
        ) {
            return ['target_module' => $targetModule, 'fields' => [], 'records' => [], 'total' => 0];
        }

        /** @var RelationMmMetadata $relation */
        $info = $this->resolveRelationIdentifiers($sourceModule, $targetModule, $relation);
        $allFields = $this->metadata->findFields($targetModule->id);
        $fields = $this->filterReadableFields($targetModule, $allFields, $context);
        $visibleFields = $this->fieldResolver->resolveVisibleRelationFields($targetModule, $fields, $relation);
        if (($info['mode'] ?? '') === RelationMmPivotSchemaResolver::MODE_MISSING) {
            return ['target_module' => $targetModule, 'fields' => $visibleFields, 'records' => [], 'total' => 0];
        }
        $safeLimit = max(1, min(self::MAX_RELATED_LIMIT, $limit));

        [$whereSql, $params] = $this->queryResolver->buildRelatedRecordsWhere(
            $info['source_col'],
            $sourceRecordId,
            $targetModule,
            $allFields,
            $context,
            $info
        );

        $pivotResolver = new RelationMmPivotSchemaResolver($this->fieldResolver);
        $fromAndJoinSql = $pivotResolver->buildRelatedFromAndJoinSql($info, $targetModule->tableName);

        $sql = sprintf(
            'SELECT %s FROM %s %s ORDER BY t.`id` DESC LIMIT %d',
            $this->buildTargetSelectClause($visibleFields, $targetModule->tableName),
            $fromAndJoinSql,
            $whereSql,
            $safeLimit
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var array<int, array<string, mixed>> $records */
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'target_module' => $targetModule,
            'fields'        => $visibleFields,
            'records'       => $records,
            'total'         => count($records),
        ];
    }

    /**
     * Searches target module records available for linking (excluding already linked records).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function fetchAvailableRecordsToLink(
        string $sourceModuleName,
        int $sourceRecordId,
        string $targetModuleName,
        array $options = [],
        ?PermissionContext $context = null,
    ): array {
        $sourceModule = $this->metadata->findModule($sourceModuleName);
        $targetModule = $this->metadata->findModule($targetModuleName);
        $relation = $this->resolveMmRelation($sourceModuleName, $targetModuleName);
        $perPage = max(1, min(100, (int) ($options['per_page'] ?? 15)));

        if (
            !$this->authorizer->hasValidRelationContext($sourceModule, $targetModule, $relation, $context)
            || !$this->authorizer->canAccessRecord($sourceModule, $sourceRecordId, $context, 'read')
        ) {
            return $this->queryResolver->buildEmptyAvailablePayload($relation, $targetModule, $perPage);
        }

        /** @var RelationMmMetadata $relation */
        $info = $this->resolveRelationIdentifiers($sourceModule, $targetModule, $relation);
        $quotedTargetTable = SqlIdentifierValidator::quote($targetModule->tableName);
        $allFields = $this->metadata->findFields($targetModule->id);
        $fields = $this->filterReadableFields($targetModule, $allFields, $context);
        $visibleFields = $this->fieldResolver->resolveVisibleRelationFields($targetModule, $fields);
        [$validKeys, $searchableCols] = $this->resolveSearchableColumns($fields, $targetModule->tableName);

        $sortField = (string) ($options['sort_field'] ?? 'id');
        $safeSortField = isset($validKeys[$sortField]) ? SqlIdentifierValidator::assertIdentifier($sortField) : 'id';
        $safeSortOrder = strtoupper((string) ($options['sort_order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $columnFilters = (array) ($options['column_filters'] ?? []);
        $generalQuery = trim((string) ($options['general_query'] ?? ''));

        [$whereSql, $params] = $this->queryResolver->buildAvailableRecordsWhere(
            $info + ['source_id' => $sourceRecordId],
            [
                'column_filters'  => $columnFilters,
                'valid_keys'      => $validKeys,
                'searchable_cols' => $searchableCols,
                'general_query'   => $generalQuery,
            ],
            $targetModule,
            $allFields,
            $context
        );

        $stmtCount = $this->pdo->prepare(sprintf('SELECT COUNT(*) FROM %s AS t %s', $quotedTargetTable, $whereSql));
        $stmtCount->execute($params);
        $total = (int) $stmtCount->fetchColumn();

        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = max(1, (int) ($options['page'] ?? 1));
        if ($page > $totalPages && $total > 0) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        $sql = sprintf(
            'SELECT %s FROM %s AS t %s ORDER BY t.%s %s LIMIT %d OFFSET %d',
            $this->buildTargetSelectClause($visibleFields, $targetModule->tableName),
            $quotedTargetTable,
            $whereSql,
            SqlIdentifierValidator::quote($safeSortField),
            $safeSortOrder,
            $perPage,
            $offset
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        /** @var array<int, array<string, mixed>> $records */
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'relation'       => $relation,
            'target_module'  => $targetModule,
            'fields'         => $visibleFields,
            'records'        => $records,
            'total'          => $total,
            'page'           => $page,
            'per_page'       => $perPage,
            'total_pages'    => $totalPages,
            'sort_field'     => $safeSortField,
            'sort_order'     => $safeSortOrder,
            'column_filters' => $columnFilters,
            'query'          => $generalQuery,
        ];
    }

    /** Links a target record to a source record after BOLA verification on both records. */
    public function linkRecords(
        string $sourceModuleName,
        int $sourceRecordId,
        string $targetModuleName,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): bool {
        $sourceModule = $this->metadata->findModule($sourceModuleName);
        $targetModule = $this->metadata->findModule($targetModuleName);
        $relation = $this->resolveMmRelation($sourceModuleName, $targetModuleName);

        if (
            !$this->authorizer->hasValidRelationContext($sourceModule, $targetModule, $relation, $context)
            || !$this->authorizer->canAccessRecord($sourceModule, $sourceRecordId, $context, 'edit')
            || !$this->authorizer->canAccessRecord($targetModule, $targetRecordId, $context, 'read')
        ) {
            return false;
        }

        /** @var RelationMmMetadata $relation */
        $info = $this->resolveRelationIdentifiers($sourceModule, $targetModule, $relation);
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) $this->pdo->beginTransaction();
        $committed = false;
        try {
            $pendingHooks = $this->linkHookRegistry->runBeforeLink(
                $sourceModule, $sourceRecordId, $targetModule, $targetRecordId, $context
            );
            $linked = (new RelationMmPivotSchemaResolver($this->fieldResolver))
                ->executeLink($this->pdo, $info, $sourceRecordId, $targetRecordId);
            if ($linked && $pendingHooks !== []) $this->linkHookRegistry->runAfterLink($pendingHooks, $context);
            if ($startedTx && $this->pdo->inTransaction()) $this->pdo->commit();
            $committed = true;
            return $linked;
        } finally {
            if ($startedTx && !$committed && $this->pdo->inTransaction()) $this->pdo->rollBack();
        }
    }

    /** Unlinks a target record from a source record after BOLA verification on both records. */
    public function unlinkRecords(
        string $sourceModuleName,
        int $sourceRecordId,
        string $targetModuleName,
        int $targetRecordId,
        ?PermissionContext $context = null,
    ): bool {
        $sourceModule = $this->metadata->findModule($sourceModuleName);
        $targetModule = $this->metadata->findModule($targetModuleName);
        $relation = $this->resolveMmRelation($sourceModuleName, $targetModuleName);

        if (
            !$this->authorizer->hasValidRelationContext($sourceModule, $targetModule, $relation, $context)
            || !$this->authorizer->canAccessRecord($sourceModule, $sourceRecordId, $context, 'edit')
            || !$this->authorizer->canAccessRecord($targetModule, $targetRecordId, $context, 'read')
        ) {
            return false;
        }

        /** @var RelationMmMetadata $relation */
        $info = $this->resolveRelationIdentifiers($sourceModule, $targetModule, $relation);

        return (new RelationMmPivotSchemaResolver($this->fieldResolver))
            ->executeUnlink($this->pdo, $info, $sourceRecordId, $targetRecordId);
    }

    /** Resolves foreign key column name based on module name. */
    public function resolveForeignKeyColumn(string $moduleName): string
    {
        return $this->fieldResolver->resolveForeignKeyColumn($moduleName);
    }

    /**
     * Fetches strictly safe security/ownership columns for record access verification (never secrets or `SELECT *`).
     *
     * @return array<string, mixed>|null
     */
    public function fetchRecordRow(string $moduleName, int $recordId, ?PermissionContext $context = null): ?array
    {
        $result = null;
        try {
            $module = $this->metadata->findModule($moduleName);
            $row = $this->authorizer->fetchSafeSecurityRow($module, $recordId);
            if (
                $row !== null
                && ($context === null || $this->authorizer->canAccessRecordRow($module, $row, $context, 'read'))
            ) {
                $result = $row;
            }
        } catch (\Exception $e) {
            error_log('Failed to fetch M:M record row: ' . $e->getMessage());
        }

        return $result;
    }

    /** @param array<int, FieldMetadata> $allFields @return list<FieldMetadata> */
    private function filterReadableFields(
        ModuleMetadata $targetModule, array $allFields, ?PermissionContext $context
    ): array {
        return array_values(array_filter(
            $allFields,
            fn(FieldMetadata $f): bool => $this->queryResolver->canReadField($targetModule, $f->fieldKey, $context)
        ));
    }

    /** @param list<FieldMetadata> $fields @return array{0: array<string, bool>, 1: list<string>} */
    private function resolveSearchableColumns(array $fields, string $targetTableName = ''): array
    {
        $physicalCols = $targetTableName !== ''
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $targetTableName) : [];
        $validKeys = ['id' => true];
        $searchableCols = [];
        $textUiTypes = ['string_input', 'text_area', 'email_input', 'phone', 'url', 'autonumber', '1005'];
        foreach ($fields as $f) {
            if ($f->isVirtual() || ($physicalCols !== [] && !isset($physicalCols[$f->fieldKey]))) {
                continue;
            }
            $validKeys[$f->fieldKey] = true;
            if (in_array($f->uitypeName, $textUiTypes, true) || $f->isTitleField() || $f->isGlobalSearch) {
                $searchableCols[] = 't.' . SqlIdentifierValidator::quote($f->fieldKey);
            }
        }
        $uniqueCols = array_values(array_unique($searchableCols));

        return [$validKeys, $uniqueCols !== [] ? $uniqueCols : [self::COL_TARGET_ID]];
    }

    /**
     * @return array{
     *     mode: string, table: string, source_col: string, target_col: string,
     *     source_module: string, target_module: string, fixed_mod_col: string|null, fixed_mod_val: string|null
     * }
     */
    private function resolveRelationIdentifiers(
        ModuleMetadata $sourceModule, ModuleMetadata $targetModule, RelationMmMetadata $relation
    ): array {
        return (new RelationMmPivotSchemaResolver($this->fieldResolver))
            ->resolve($this->pdo, $sourceModule, $targetModule, $relation);
    }

    /** @param array<int, FieldMetadata> $visibleFields */
    private function buildTargetSelectClause(array $visibleFields, string $targetTableName = ''): string
    {
        $physicalCols = $targetTableName !== ''
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $targetTableName) : [];
        $selectCols = [self::COL_TARGET_ID];
        foreach ($visibleFields as $f) {
            $exists = $physicalCols === [] || isset($physicalCols[$f->fieldKey]);
            if (!$f->isVirtual() && $exists && SqlIdentifierValidator::isValid($f->fieldKey)) {
                $selectCols[] = 't.' . SqlIdentifierValidator::quote($f->fieldKey);
            }
        }

        return implode(', ', array_unique($selectCols));
    }
}
