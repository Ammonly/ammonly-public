<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Maps\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Query\Clause\Filter\SecurityFilterClauseBuilder;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Maps\Application\Service\MapAccessGuardHelper;
use App\Modules\Workspace\Desk\Maps\Domain\Repository\MapRecordRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL persistence implementation of MapRecordRepositoryInterface with fail-close CBAC, BOLA, and tier isolation.
 *
 * @package App\Modules\Workspace\Desk\Maps\Infrastructure\Repository
 */
final class SqlMapRecordRepository implements MapRecordRepositoryInterface
{
    private const int MAX_BATCH_IDS = 200;
    private const int MAX_HIERARCHY_ROWS = 200;
    private const string ADDRESS_COLUMNS =
        '`r`.`address_street`, `r`.`address_building_number`, `r`.`address_apartment_number`, '
        . '`r`.`address_postal_code`, `r`.`address_city`, `r`.`address_country`, `r`.`address_latitude`, '
        . '`r`.`address_longitude`, `r`.`parent_id`';

    private readonly SecurityFilterClauseBuilder $securityFilterBuilder;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?PermissionGuard $permissionGuard = null,
        ?SecurityFilterClauseBuilder $securityFilterBuilder = null,
    ) {
        $this->securityFilterBuilder = $securityFilterBuilder
            ?? new SecurityFilterClauseBuilder(null, null, $this->pdo);
    }

    public function findRecordWithHierarchy(
        string $module,
        int $id,
        ?PermissionContext $context = null,
        ?object $guard = null
    ): array {
        $canonicalModule = MapAccessGuardHelper::normalizeModuleName($module);
        $table = MapAccessGuardHelper::resolveSpatialTable($canonicalModule, $context);
        $activeGuard = $this->resolveGuard($guard);
        $empty = ['record' => null, 'hierarchy' => []];
        if (
            $table === null
            || $id <= 0
            || $activeGuard === null
            || !MapAccessGuardHelper::canViewModule($activeGuard, $context, $module)
        ) {
            return $empty;
        }

        $result = $empty;
        try {
            $params = [':id' => $id];
            $scopeClause = MapAccessGuardHelper::buildRecordScopeSql(
                $this->pdo,
                $this->securityFilterBuilder,
                $table,
                $canonicalModule,
                $context,
                $activeGuard,
                $params
            );
            $selectCols = $this->buildSelectColumns($canonicalModule, $table);
            $quotedTable = SqlIdentifierValidator::quote($table);

            $sql = "SELECT {$selectCols} FROM {$quotedTable} AS `r` "
                . "WHERE `r`.`id` = :id AND `r`.`special_access` = 1{$scopeClause} LIMIT 1";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $fetched = $stmt->fetch(PDO::FETCH_ASSOC);
            $record = is_array($fetched) ? $this->normalizeRowName($fetched, $canonicalModule) : null;

            if (
                $record !== null
                && MapAccessGuardHelper::isRowAuthorized($record, $canonicalModule, $context, $activeGuard)
            ) {
                $rootId = !empty($record['parent_id']) ? (int) $record['parent_id'] : $id;
                $hierarchy = $this->fetchAuthorizedHierarchyRows(
                    $table,
                    $selectCols,
                    $canonicalModule,
                    $rootId,
                    $context,
                    $activeGuard
                );
                $result = ['record' => $record, 'hierarchy' => $hierarchy];
            }
        } catch (Exception $e) {
            error_log('Failed to fetch map record with hierarchy: ' . $e->getMessage());
        }

        return $result;
    }

    /** @return list<array<string, mixed>> */
    private function fetchAuthorizedHierarchyRows(
        string $table,
        string $selectCols,
        string $canonicalModule,
        int $rootId,
        ?PermissionContext $context,
        PermissionGuard $activeGuard
    ): array {
        $hParams = [':root_id' => $rootId, ':parent_id' => $rootId];
        $hScope = MapAccessGuardHelper::buildRecordScopeSql(
            $this->pdo,
            $this->securityFilterBuilder,
            $table,
            $canonicalModule,
            $context,
            $activeGuard,
            $hParams
        );
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hierarchySql = "SELECT {$selectCols} FROM {$quotedTable} AS `r` "
            . "WHERE (`r`.`id` = :root_id OR `r`.`parent_id` = :parent_id) "
            . "AND `r`.`special_access` = 1{$hScope} LIMIT " . self::MAX_HIERARCHY_ROWS;
        $hStmt = $this->pdo->prepare($hierarchySql);
        $hStmt->execute($hParams);

        $rows = [];
        foreach ($hStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $normalized = $this->normalizeRowName($row, $canonicalModule);
            if (MapAccessGuardHelper::isRowAuthorized($normalized, $canonicalModule, $context, $activeGuard)) {
                $rows[] = $normalized;
            }
        }

        return $rows;
    }

    public function fetchBatchRecords(
        string $module,
        array $ids,
        ?PermissionContext $context = null,
        ?object $guard = null
    ): array {
        $canonicalModule = MapAccessGuardHelper::normalizeModuleName($module);
        $table = MapAccessGuardHelper::resolveSpatialTable($canonicalModule, $context);
        $activeGuard = $this->resolveGuard($guard);
        if (
            $table === null
            || $ids === []
            || $activeGuard === null
            || !MapAccessGuardHelper::canViewModule($activeGuard, $context, $module)
        ) {
            return [];
        }

        try {
            [$placeholders, $params] = $this->bindIdPlaceholders($ids);
            $scopeClause = MapAccessGuardHelper::buildRecordScopeSql(
                $this->pdo,
                $this->securityFilterBuilder,
                $table,
                $canonicalModule,
                $context,
                $activeGuard,
                $params
            );
            $selectCols = $this->buildSelectColumns($canonicalModule, $table);
            $inClause = implode(', ', $placeholders);
            $quotedTable = SqlIdentifierValidator::quote($table);

            $sql = "SELECT {$selectCols} FROM {$quotedTable} AS `r` "
                . "WHERE `r`.`id` IN ({$inClause}) AND `r`.`special_access` = 1{$scopeClause} "
                . 'LIMIT ' . self::MAX_BATCH_IDS;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            $rows = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $normalized = $this->normalizeRowName($row, $canonicalModule);
                if (MapAccessGuardHelper::isRowAuthorized($normalized, $canonicalModule, $context, $activeGuard)) {
                    $rows[] = $normalized;
                }
            }

            return $rows;
        } catch (Exception $e) {
            error_log('Failed to fetch batch map records: ' . $e->getMessage());

            return [];
        }
    }

    public function fetchAuthLogRows(
        array $ids,
        ?PermissionContext $context = null,
        ?object $guard = null
    ): array {
        $activeGuard = $this->resolveGuard($guard);
        if ($ids === [] || !MapAccessGuardHelper::isAuthLogAllowed($context, $activeGuard)) {
            return [];
        }

        try {
            [$placeholders, $params] = $this->bindIdPlaceholders($ids);
            $inClause = implode(', ', $placeholders);
            $authLogTable = AppTier::panel()->logsTable('user_auth');
            $sql = 'SELECT `id`, `user_id`, `status`, `failure_reason`, `login_identifier`, '
                . '`ip_address`, `user_agent`, `created_at` '
                . "FROM `{$authLogTable}` WHERE `id` IN ({$inClause}) LIMIT " . self::MAX_BATCH_IDS;
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('Failed to fetch auth log rows: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<int, int> $ids
     * @return array{0: list<string>, 1: array<string, int>}
     */
    private function bindIdPlaceholders(array $ids): array
    {
        $capped = array_slice(array_values($ids), 0, self::MAX_BATCH_IDS);
        $placeholders = [];
        $params = [];
        foreach ($capped as $idx => $rawId) {
            $key = ':id_' . $idx;
            $placeholders[] = $key;
            $params[$key] = (int) $rawId;
        }

        return [$placeholders, $params];
    }

    private function buildSelectColumns(string $module, string $table): string
    {
        $nameExpr = $module === 'contacts' ? '`r`.`first_name`, `r`.`last_name`' : '`r`.`name`';
        $base = "`r`.`id`, {$nameExpr}, " . self::ADDRESS_COLUMNS;

        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $coOwners = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $table, '`r`');
        $extra = [];
        foreach (RecordSecurityRowReader::SECURITY_COLUMNS as $col) {
            if ($col === 'id') {
                continue;
            }
            if ($col === CoOwnerSnapshotColumn::COLUMN && $coOwners !== null) {
                $extra[] = $coOwners;
            } elseif (isset($cols[$col])) {
                $extra[] = "`r`.`{$col}`";
            }
        }

        return $extra !== [] ? $base . ', ' . implode(', ', $extra) : $base;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRowName(array $row, string $module): array
    {
        if ($module === 'contacts' && !isset($row['name'])) {
            $row['name'] = trim(((string) ($row['first_name'] ?? '')) . ' ' . ((string) ($row['last_name'] ?? '')));
        }

        return $row;
    }

    private function resolveGuard(?object $guard): ?PermissionGuard
    {
        $explicit = $guard instanceof PermissionGuard ? $guard : $this->permissionGuard;

        return MapAccessGuardHelper::resolveGuard($explicit, $this->pdo);
    }
}
