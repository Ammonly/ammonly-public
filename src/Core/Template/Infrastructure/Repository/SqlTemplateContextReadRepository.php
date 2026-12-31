<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Template\Domain\Repository\TemplateEnrichmentReadRepositoryInterface;
use App\Core\Template\Domain\Repository\TemplateRecordReadRepositoryInterface;
use Exception;
use PDO;

/**
 * Cohesive SQL read repository for template variable resolution, line-item enrichment,
 * counterparty lookups, and organizational structure issuer queries via `SqlTableSchemaHelper`.
 */
final class SqlTemplateContextReadRepository implements
    TemplateRecordReadRepositoryInterface,
    TemplateEnrichmentReadRepositoryInterface
{
    /** @var array<string, ?string> */
    private array $moduleTableCache = [];

    public function __construct(private readonly ?PDO $pdo = null) {}

    /** {@inheritdoc} */
    public function resolveModuleTableAndColumns(string $tablePrefix, string $moduleName): ?array
    {
        if ($this->pdo === null) {
            return null;
        }
        $table = $this->resolveModuleTableName($tablePrefix, $moduleName);
        $columns = ($table !== null && SqlIdentifierValidator::isValid($table))
            ? array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table))
            : [];

        return ($table !== null && $columns !== []) ? [$table, $columns] : null;
    }

    /** {@inheritdoc} */
    public function fetchModuleFieldsCatalog(string $tablePrefix, string $moduleName): array
    {
        if ($this->pdo === null) {
            return [];
        }
        $safePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $rawMod = $safePrefix . 'core_module_records';
        $rawField = $safePrefix . 'core_field_records';
        $rawUi = $safePrefix . 'core_uitype_records';
        $modFilter = $this->resolveModuleActiveClause($rawMod);
        $isReal = SqlModuleCatalogReader::isRealDriver($this->pdo);
        if ($modFilter === null || ($isReal && !SqlTableSchemaHelper::tableExists($this->pdo, $rawField))) {
            return [];
        }

        $f = SqlIdentifierValidator::quote($rawField);
        $m = SqlIdentifierValidator::quote($rawMod);
        $hasUi = !$isReal || SqlTableSchemaHelper::tableExists($this->pdo, $rawUi);
        $selectCat = $hasUi ? 'u.`category`' : 'NULL AS `category`';
        $joinUi = $hasUi ? 'LEFT JOIN ' . SqlIdentifierValidator::quote($rawUi) . ' u ON u.`id` = f.`uitype_id` ' : '';
        $sql = "SELECT f.`field_key`, f.`label`, {$selectCat} FROM {$f} f JOIN {$m} m ON m.`id` = f.`module_id` "
            . "{$joinUi}WHERE m.`name` = :module_name{$modFilter} AND f.`special_access` = 1 ORDER BY f.`sort_order`";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':module_name' => $moduleName]);

        return $this->normalizeRowList($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** {@inheritdoc} */
    public function fetchAuthorizedRecordRow(
        string $table,
        array $selectableColumns,
        bool $requireSpecialAccess,
        int $recordId,
        ?int $companyScopeId = null,
        ?int $ownerScopeUserId = null,
    ): ?array {
        if ($this->pdo === null || $selectableColumns === [] || $recordId <= 0) {
            return null;
        }
        $escapedCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectableColumns));
        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = '`id` = :id' . ($requireSpecialAccess ? ' AND `special_access` = 1' : '');
        $params = [':id' => $recordId];
        $this->appendScopePredicates($whereSql, $params, $companyScopeId, $ownerScopeUserId);

        $stmt = $this->pdo->prepare("SELECT {$escapedCols} FROM {$quotedTable} WHERE {$whereSql} LIMIT 1");
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** {@inheritdoc} */
    public function fetchAuthorizedRecordList(
        string $table,
        array $selectableColumns,
        bool $requireSpecialAccess,
        array $recordIds = [],
        ?int $companyScopeId = null,
        ?int $ownerScopeUserId = null,
        int $limit = 500,
    ): array {
        if ($this->pdo === null || $selectableColumns === []) {
            return [];
        }
        $safeIds = $recordIds !== []
            ? array_values(array_filter(array_map('intval', $recordIds), static fn(int $id): bool => $id > 0))
            : [];
        if ($recordIds !== [] && $safeIds === []) {
            return [];
        }

        $escapedCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectableColumns));
        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = '1=1' . ($requireSpecialAccess ? ' AND `special_access` = 1' : '');
        if ($safeIds !== []) {
            $whereSql .= ' AND `id` IN (' . implode(',', $safeIds) . ')';
        }
        $params = [];
        $this->appendScopePredicates($whereSql, $params, $companyScopeId, $ownerScopeUserId);
        $safeLimit = max(1, min(500, $limit));
        $sql = "SELECT {$escapedCols} FROM {$quotedTable} WHERE {$whereSql} ORDER BY `id` DESC LIMIT {$safeLimit}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $this->normalizeRowList($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** {@inheritdoc} */
    public function resolveLineItemsTable(string $baseTable): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $invTable = str_replace('_records', '_line_items', $baseTable);
        if ($invTable === $baseTable) {
            return null;
        }
        SqlIdentifierValidator::assertIdentifier($invTable);

        return SqlTableSchemaHelper::tableExists($this->pdo, $invTable) ? $invTable : null;
    }

    /** {@inheritdoc} */
    public function fetchLineItemsForRecord(string $lineItemsTable, array $columns, int $recordId): array
    {
        $quotedTable = SqlIdentifierValidator::quote($lineItemsTable);
        if ($this->pdo === null || $columns === [] || $recordId <= 0) {
            return [];
        }
        $selectCols = $this->resolveSelectableColumns($lineItemsTable, $columns);
        if ($selectCols === []) {
            return [];
        }
        $escCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectCols));
        $stmt = $this->pdo->prepare(
            "SELECT {$escCols} FROM {$quotedTable} WHERE `record_id` = :rid ORDER BY `sort_order` ASC, `id` ASC"
        );
        $stmt->execute([':rid' => $recordId]);

        return $this->normalizeRowList($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** {@inheritdoc} */
    public function fetchCounterpartyRow(string $rawTable, array $baseColumns, int $recordId): ?array
    {
        if ($this->pdo === null || $recordId <= 0 || !SqlIdentifierValidator::isValid($rawTable)) {
            return null;
        }
        if (SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)
                ? (new RecordSecurityRowReader())->fetch($this->pdo, $rawTable, $recordId, $baseColumns)
                : null;
        }

        $cols = array_values(array_unique(['id', ...$baseColumns]));
        $selectSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $quotedTable = SqlIdentifierValidator::quote($rawTable);
        $stmt = $this->pdo->prepare("SELECT {$selectSql} FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (['id' => $recordId] + $row) : null;
    }

    /** {@inheritdoc} */
    public function fetchPrimaryStructureIssuerRow(string $tablePrefix, array $candidateColumns): ?array
    {
        if ($this->pdo === null || $candidateColumns === []) {
            return null;
        }

        $result = null;
        try {
            $safePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
            $rawTable = $safePrefix . 'mod_structure_records';
            $selectCols = $this->resolveSelectableColumns($rawTable, $candidateColumns);
            if ($selectCols !== []) {
                $quotedTable = SqlIdentifierValidator::quote($rawTable);
                $colSql = implode(', ', array_map(SqlIdentifierValidator::quote(...), $selectCols));
                $sql = "SELECT {$colSql} FROM {$quotedTable} "
                    . "WHERE `special_access` = 1 AND `status` = 'active' "
                    . "ORDER BY CASE WHEN `structure_type` IN ('headquarters', 'company') THEN 0 ELSE 1 END, "
                    . '`sort_order` ASC, `id` ASC LIMIT 1';
                $stmt = $this->pdo->query($sql);
                $row = ($stmt !== false) ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
                $result = is_array($row) ? $row : null;
            }
        } catch (Exception $e) {
            error_log('[SqlTemplateContextReadRepository] Structure query error: ' . $e->getMessage());
        }

        return $result;
    }

    private function resolveModuleTableName(string $tablePrefix, string $moduleName): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        $safePrefix = SqlIdentifierValidator::assertIdentifier($tablePrefix);
        $cacheKey = $safePrefix . ':' . $moduleName;
        if (array_key_exists($cacheKey, $this->moduleTableCache)) {
            return $this->moduleTableCache[$cacheKey];
        }
        $rawTable = $safePrefix . 'core_module_records';
        $hasTable = !SqlModuleCatalogReader::isRealDriver($this->pdo)
            || SqlTableSchemaHelper::tableExists($this->pdo, $rawTable);

        return $this->moduleTableCache[$cacheKey] = $hasTable
            ? $this->queryModuleTableColumn($this->pdo, $rawTable, $moduleName)
            : null;
    }

    private function queryModuleTableColumn(PDO $pdo, string $rawTable, string $moduleName): ?string
    {
        $quoted = SqlIdentifierValidator::quote($rawTable);
        $stmt = $pdo->prepare("SELECT `table_name` FROM {$quoted} WHERE `name` = :name LIMIT 1");
        $stmt->execute([':name' => $moduleName]);
        $res = $stmt->fetchColumn();

        return (is_string($res) && $res !== '') ? $res : null;
    }

    private function resolveModuleActiveClause(string $rawModTable): ?string
    {
        if ($this->pdo === null) {
            return null;
        }
        if (!SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return ' AND m.`is_active` = 1';
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawModTable);
        $clause = (isset($cols['special_access']) ? ' AND m.`special_access` = 1' : '')
            . (isset($cols['is_active']) ? ' AND m.`is_active` = 1' : '');

        return $cols === [] ? null : $clause;
    }

    /**
     * @param list<string> $candidateColumns
     * @return list<string>
     */
    private function resolveSelectableColumns(string $rawTable, array $candidateColumns): array
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return $candidateColumns;
        }
        $existing = SqlTableSchemaHelper::getTableColumns($this->pdo, $rawTable);
        if ($existing === []) {
            return [];
        }

        return array_values(array_filter(
            $candidateColumns,
            static fn(string $col): bool => isset($existing[$col])
        ));
    }

    /** @param array<string, mixed> $params */
    private function appendScopePredicates(
        string &$whereSql,
        array &$params,
        ?int $companyScopeId,
        ?int $ownerScopeUserId,
    ): void {
        if ($companyScopeId !== null && $companyScopeId > 0) {
            $whereSql .= ' AND `company_id` = :actor_company_id';
            $params[':actor_company_id'] = $companyScopeId;
        }
        if ($ownerScopeUserId !== null) {
            $whereSql .= ' AND `owner` = :owner_uid';
            $params[':owner_uid'] = $ownerScopeUserId;
        }
    }

    /** @return list<array<string, mixed>> */
    private function normalizeRowList(mixed $rawRows): array
    {
        if (!is_array($rawRows)) {
            return [];
        }

        $out = [];
        foreach ($rawRows as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }
        return $out;
    }
}
