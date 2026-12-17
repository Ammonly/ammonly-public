<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Domain\Repository\WorkflowCrossTierRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use Exception;
use InvalidArgumentException;
use PDO;

/** SQL implementation of WorkflowCrossTierRepositoryInterface with strict whitelisting and parameterized queries. */
final class SqlWorkflowCrossTierRepository implements WorkflowCrossTierRepositoryInterface
{
    private const string SQL_LIMIT_CLAUSE = ' LIMIT %d';

    private readonly SqlWorkflowCrossTierSchemaHelper $schema;
    private readonly SqlWorkflowCrossTierAuditWriter $auditWriter;

    public function __construct(
        PDO $pdo,
        ?SqlWorkflowCrossTierSchemaHelper $schema = null,
        ?SqlWorkflowCrossTierAuditWriter $auditWriter = null
    ) {
        $this->schema = $schema ?? new SqlWorkflowCrossTierSchemaHelper($pdo);
        $this->auditWriter = $auditWriter ?? new SqlWorkflowCrossTierAuditWriter($this->schema);
    }

    /** {@inheritdoc} */
    public function runInTransaction(callable $callback): mixed { return $this->schema->runInTransaction($callback); }
    public function tableExists(string $table): bool { return $this->schema->tableExists($table); }

    /** {@inheritdoc} */
    public function getColumns(string $table): array { return $this->schema->getColumns($table); }

    /** {@inheritdoc} */
    public function fetchRows(
        string $table,
        array $criteria = [],
        string $orderByColumn = 'id',
        string $orderDirection = 'ASC',
        int $afterId = 0,
        int $limit = 0
    ): array {
        $this->schema->assertAllowedTable($table);
        $this->schema->assertValidIdentifier($orderByColumn);
        $dir = strtoupper($orderDirection) === 'DESC' ? 'DESC' : 'ASC';

        $cols = $this->schema->getColumns($table);
        if ($cols === []) {
            return [];
        }
        if (!in_array($orderByColumn, $cols, true)) {
            throw new InvalidArgumentException(sprintf('Unknown sort column "%s" on "%s".', $orderByColumn, $table));
        }

        [$clauses, $params] = $this->buildCriteriaClauses($table, $cols, $criteria);
        if ($afterId > 0 && in_array('id', $cols, true)) {
            $clauses[] = '`id` > :after_id';
            $params[':after_id'] = $afterId;
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $whereSql = $clauses !== [] ? ('WHERE ' . implode(' AND ', $clauses)) : '';
        $limitSql = $limit > 0 ? sprintf(self::SQL_LIMIT_CLAUSE, $limit) : '';
        $sql = "SELECT {$colSql} FROM `{$table}` {$whereSql} ORDER BY `{$orderByColumn}` {$dir}{$limitSql}";

        $stmt = $this->schema->prepareCached($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<string>                               $cols
     * @param array<string, int|float|string|bool|null>  $criteria
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function buildCriteriaClauses(string $table, array $cols, array $criteria): array
    {
        $clauses = [];
        $params = [];
        $index = 0;
        foreach ($criteria as $col => $val) {
            $this->schema->assertValidIdentifier($col);
            if (!in_array($col, $cols, true)) {
                throw new InvalidArgumentException(sprintf('Unknown filter column "%s" on "%s".', $col, $table));
            }
            if ($val === null) {
                $clauses[] = "`{$col}` IS NULL";
                continue;
            }
            $ph = ':c_' . $index++;
            $clauses[] = "`{$col}` = {$ph}";
            $params[$ph] = $this->normalizeCriterionValue($val);
        }

        return [$clauses, $params];
    }

    private function normalizeCriterionValue(int|float|string|bool $value): int|float|string
    {
        if (is_bool($value)) {
            return (int) $value;
        }

        return $value;
    }

    /** {@inheritdoc} */
    public function fetchEligibleCrmCompanies(bool $checkHelpdeskFlag, int $afterId = 0, int $limit = 0): array
    {
        $cols = $this->schema->getColumns(AppTier::crm()->moduleTable('companies'));
        $hasFlagColumn = in_array('is_helpdesk_enabled', $cols, true);
        if ($cols === [] || ($checkHelpdeskFlag && !$hasFlagColumn)) {
            return [];
        }

        return $hasFlagColumn
            ? $this->queryHelpdeskEligibleCompanies($cols, $afterId, $limit)
            : $this->fetchRows(
                AppTier::crm()->moduleTable('companies'),
                ['special_access' => 1],
                'id',
                'ASC',
                $afterId,
                $limit
            );
    }

    /**
     * @param list<string> $cols
     * @return list<array<string, mixed>>
     */
    private function queryHelpdeskEligibleCompanies(array $cols, int $afterId, int $limit): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $colSql = '`' . implode('`, `', $cols) . '`';
        $cursorSql = $afterId > 0 ? ' AND `id` > :after_id' : '';
        $limitSql = $limit > 0 ? sprintf(self::SQL_LIMIT_CLAUSE, $limit) : '';
        $sql = "SELECT {$colSql} FROM `{$crmPrefix}mod_companies_records` "
            . "WHERE `is_helpdesk_enabled` = :enabled AND `special_access` = :access{$cursorSql} "
            . "ORDER BY `id` ASC{$limitSql}";

        try {
            $stmt = $this->schema->prepareCached($sql);
            $params = [':enabled' => 1, ':access' => 1];
            if ($afterId > 0) {
                $params[':after_id'] = $afterId;
            }
            $stmt->execute($params);

            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlWorkflowCrossTierRepository] Companies query failed closed: ' . $e->getMessage());

            return [];
        }
    }

    /** {@inheritdoc} */
    public function fetchPublicCrmComments(bool $checkInternalFlag, int $afterId = 0, int $limit = 0): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        unset($checkInternalFlag);
        $cols = $this->schema->getColumns(AppTier::crm()->moduleTable('comments'));
        if ($cols === []) {
            return [];
        }

        [$clauses, $params] = $this->buildPublicCommentFilterClauses($cols);
        if ($afterId > 0 && in_array('id', $cols, true)) {
            $clauses[] = '`id` > :after_id';
            $params[':after_id'] = $afterId;
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $whereSql = $clauses !== [] ? ('WHERE ' . implode(' AND ', $clauses)) : '';
        $limitSql = $limit > 0 ? sprintf(self::SQL_LIMIT_CLAUSE, $limit) : '';
        $sql = "SELECT {$colSql} FROM `{$crmPrefix}mod_comments_records` {$whereSql} ORDER BY `id` ASC{$limitSql}";

        $stmt = $this->schema->prepareCached($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<string> $cols
     * @return array{0: list<string>, 1: array<string, mixed>}
     */
    private function buildPublicCommentFilterClauses(array $cols): array
    {
        $clauses = [];
        $params = [];
        $equalityFilters = [
            'special_access'  => [':access', 1],
            'target_module'   => [':target_module', 'tickets'],
        ];
        foreach ($equalityFilters as $col => [$ph, $val]) {
            if (in_array($col, $cols, true)) {
                $clauses[] = "`{$col}` = {$ph}";
                $params[$ph] = $val;
            }
        }
        if (in_array('is_sync_enabled', $cols, true)) {
            $clauses[] = '`is_sync_enabled` = :sync_enabled';
            $params[':sync_enabled'] = 1;
        } elseif (in_array('is_shared', $cols, true)) {
            $clauses[] = '`is_shared` = :shared';
            $params[':shared'] = 1;
        }
        if (in_array('is_internal', $cols, true)) {
            $clauses[] = '(`is_internal` = :internal OR `is_internal` IS NULL)';
            $params[':internal'] = 0;
        }
        if (in_array('is_private', $cols, true)) {
            $clauses[] = '(`is_private` = :private_flag OR `is_private` IS NULL)';
            $params[':private_flag'] = 0;
        }
        if (in_array('visibility', $cols, true)) {
            $clauses[] = '(`visibility` IS NULL OR LOWER(TRIM(`visibility`)) NOT IN (:vis_priv, :vis_int))';
            $params[':vis_priv'] = 'private';
            $params[':vis_int'] = 'internal';
        }

        return [$clauses, $params];
    }

    /** {@inheritdoc} */
    public function preloadIdentityMap(string $sTier, string $sMod, string $tTier, string $tMod): array
    {
        $panelPrefix = AppTier::panel()->prefix();
        if (!$this->schema->tableExists(AppTier::panel()->coreTable('sync_identity_map'))) {
            return [];
        }

        $stmt = $this->schema->prepareCached(
            'SELECT `source_record_id`, `target_record_id`, `source_version_hash` '
            . "FROM `{$panelPrefix}core_sync_identity_map` "
            . 'WHERE `source_tier` = :st AND `source_module` = :sm '
            . 'AND `target_tier` = :tt AND `target_module` = :tm'
        );
        $stmt->execute([':st' => $sTier, ':sm' => $sMod, ':tt' => $tTier, ':tm' => $tMod]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['source_record_id']] = [
                'target_id' => (int) $row['target_record_id'],
                'hash'      => (string) ($row['source_version_hash'] ?? ''),
            ];
        }

        return $map;
    }

    /** {@inheritdoc} */
    public function preloadUniqueLookup(string $table, string $column): array
    {
        $this->schema->assertAllowedTable($table);
        $this->schema->assertValidIdentifier($column);
        if (!in_array($column, $this->schema->getColumns($table), true)) {
            return [];
        }

        $stmt = $this->schema->prepareCached(
            "SELECT `id`, `{$column}` FROM `{$table}` WHERE `{$column}` IS NOT NULL"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $lookup = [];
        foreach ($rows as $row) {
            $key = trim((string) $row[$column]);
            if ($key !== '') {
                $lookup[$key] = (int) $row['id'];
            }
        }

        return $lookup;
    }

    public function findByUniqueColumn(string $table, string $column, string $value): ?int
    {
        $this->schema->assertAllowedTable($table);
        $this->schema->assertValidIdentifier($column);
        if ($value === '' || !in_array($column, $this->schema->getColumns($table), true)) {
            return null;
        }

        $stmt = $this->schema->prepareCached("SELECT `id` FROM `{$table}` WHERE `{$column}` = :val LIMIT 1");
        $stmt->execute([':val' => $value]);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /** {@inheritdoc} */
    public function upsertRecord(string $table, array $tableColumns, array $payload, ?int $existingId): int
    {
        $this->schema->assertAllowedTable($table);
        $filtered = [];
        foreach ($payload as $col => $val) {
            if (in_array($col, $tableColumns, true)) {
                $this->schema->assertValidIdentifier($col);
                $filtered[$col] = $val;
            }
        }
        if ($filtered === []) {
            return 0;
        }

        if ($existingId !== null && $existingId > 0) {
            $sets = [];
            $params = [':id' => $existingId];
            foreach ($filtered as $col => $val) {
                $sets[] = "`{$col}` = :{$col}";
                $params[":{$col}"] = $val;
            }
            $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :id';
            $this->schema->prepareCached($sql)->execute($params);

            return $existingId;
        }

        if (in_array('owner', $tableColumns, true) && !isset($filtered['owner'])) {
            $filtered['owner'] = 1;
        }
        if (in_array('created_by', $tableColumns, true) && !isset($filtered['created_by'])) {
            $filtered['created_by'] = 1;
        }

        $cols = array_keys($filtered);
        $colList = '`' . implode('`, `', $cols) . '`';
        $placeholders = ':' . implode(', :', $cols);
        $params = [];
        foreach ($filtered as $col => $val) {
            $params[":{$col}"] = $val;
        }

        $this->schema->prepareCached("INSERT INTO `{$table}` ({$colList}) VALUES ({$placeholders})")->execute($params);

        return (int) $this->schema->getPdoForTable($table)->lastInsertId();
    }

    public function markCompanyHelpdeskSyncedAt(int $crmCompanyId, string $timestamp): void
    {
        $crmPrefix = AppTier::crm()->prefix();
        $this->schema->prepareCached(
            "UPDATE `{$crmPrefix}mod_companies_records` SET `helpdesk_synced_at` = :ts WHERE `id` = :id"
        )->execute([':ts' => $timestamp, ':id' => $crmCompanyId]);
    }

    public function persistSyncCorrelation(
        SyncIdentityMapPayloadDto $correlation,
        string $ruleExpression
    ): void {
        $this->auditWriter->persistSyncCorrelation(
            $correlation,
            $ruleExpression,
            fn(string $tbl, array $cols, array $pl, ?int $id): int => $this->upsertRecord($tbl, $cols, $pl, $id)
        );
    }

    public function resolveDefaultCategoryTemplateId(): ?int
    {
        return $this->schema->resolveDefaultCategoryTemplateId();
    }
    public function rebuildCategoryNestedSet(): void { $this->schema->rebuildCategoryNestedSet(); }

    public function resolveActiveSyncWorkflowId(string $targetTier, int $defaultId): ?int
    {
        unset($targetTier);
        return $this->auditWriter->resolveActiveSyncWorkflowId($defaultId);
    }

    /** {@inheritdoc} */
    public function recordWorkflowExecution(
        int $workflowId,
        string $direction,
        array $stats,
        int $durationMs,
        array $declarativeRules
    ): void {
        $this->auditWriter->recordWorkflowExecution($workflowId, $direction, $stats, $durationMs, $declarativeRules);
    }
}
