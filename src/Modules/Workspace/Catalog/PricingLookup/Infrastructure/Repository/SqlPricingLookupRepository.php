<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Catalog\PricingLookup\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Catalog\PricingLookup\Domain\Repository\PricingLookupRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL persistence implementation of PricingLookupRepositoryInterface.
 *
 * @package App\Modules\Workspace\Catalog\PricingLookup\Infrastructure\Repository
 */
final readonly class SqlPricingLookupRepository implements PricingLookupRepositoryInterface
{
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->prefix = $prefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /** {@inheritdoc} */
    public function getActiveTaxes(
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array {
        if (!$this->isModuleViewPermitted($context, $permissionGuard, 'taxes')) {
            return [];
        }

        return $this->queryPricingTable(
            tableSuffix: 'mod_tax_rates_records',
            moduleName: 'taxes',
            baseColumns: ['id', 'tax_code', 'tax_name', 'rate_percent', 'calculation_mode', 'is_default'],
            orderBy: 'id ASC',
            context: $context,
            permissionGuard: $permissionGuard
        );
    }

    /** {@inheritdoc} */
    public function getActiveDiscounts(
        ?PermissionContext $context = null,
        ?PermissionGuard $permissionGuard = null
    ): array {
        if (!$this->isModuleViewPermitted($context, $permissionGuard, 'discounts')) {
            return [];
        }

        return $this->queryPricingTable(
            tableSuffix: 'mod_discounts_records',
            moduleName: 'discounts',
            baseColumns: [
                'id', 'discount_code', 'discount_name', 'name',
                'discount_value', 'discount_type', 'is_default', 'is_active',
            ],
            orderBy: 'id ASC',
            context: $context,
            permissionGuard: $permissionGuard
        );
    }

    private function isModuleViewPermitted(
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard,
        string $moduleName
    ): bool {
        $guard = $permissionGuard ?? $this->permissionGuard;
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            return false;
        }

        return $guard->canView($context, $moduleName)
            || $guard->canView($context, 'pricing_lookup')
            || $guard->canTool($context, 'pricing_lookup');
    }

    /**
     * @param list<string> $baseColumns
     * @return list<array<string, mixed>>
     */
    private function queryPricingTable(
        string $tableSuffix,
        string $moduleName,
        array $baseColumns,
        string $orderBy,
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard
    ): array {
        try {
            $tableName = SqlIdentifierValidator::assertIdentifier($this->prefix . $tableSuffix);
            $available = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
            $selectCols = $available !== []
                ? array_values(array_filter($baseColumns, static fn(string $col): bool => isset($available[$col])))
                : [];
            if ($selectCols === []) {
                return [];
            }
            $quotedTable = SqlIdentifierValidator::quote($tableName);
            $selectExprs = array_map(SqlIdentifierValidator::quote(...), $selectCols);
            $coExpr = (new CoOwnerSnapshotColumn())->expressionForTable($this->pdo, $tableName, $quotedTable);
            foreach (RecordSecurityRowReader::SECURITY_COLUMNS as $secCol) {
                if ($secCol === CoOwnerSnapshotColumn::COLUMN) {
                    if ($coExpr !== null) {
                        $selectExprs[] = $coExpr;
                    }
                    continue;
                }
                if (isset($available[$secCol]) && !in_array($secCol, $selectCols, true)) {
                    $selectExprs[] = SqlIdentifierValidator::quote($secCol);
                }
            }

            $conditions = [];
            if (isset($available['special_access'])) {
                $conditions[] = '`special_access` = 1';
            }
            if (isset($available['is_active'])) {
                $conditions[] = '`is_active` = 1';
            }
            $where = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';

            $colList = implode(', ', $selectExprs);
            $sql = "SELECT {$colList} FROM {$quotedTable} {$where} ORDER BY {$orderBy}";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute();
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            return $this->filterAuthorizedRows($rows, $baseColumns, $moduleName, $context, $permissionGuard);
        } catch (Exception $e) {
            error_log(sprintf('[SqlPricingLookupRepository] %s query error: %s', $moduleName, $e->getMessage()));
            return [];
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $baseColumns
     * @return list<array<string, mixed>>
     */
    private function filterAuthorizedRows(
        array $rows,
        array $baseColumns,
        string $moduleName,
        ?PermissionContext $context,
        ?PermissionGuard $permissionGuard
    ): array {
        $guard = $permissionGuard ?? $this->permissionGuard;
        if ($context === null || !$context->isAuthenticated() || $guard === null) {
            return [];
        }

        $allowed = [];
        foreach ($rows as $row) {
            $checkRecord = $row + ['module' => $moduleName, 'module_name' => $moduleName];
            if (!$guard->canRecord($context, $checkRecord, 'read')) {
                continue;
            }

            $projected = [];
            foreach ($baseColumns as $col) {
                if (array_key_exists($col, $row)) {
                    $projected[$col] = $row[$col];
                }
            }
            if (!isset($projected['name']) && isset($projected['discount_name'])) {
                $projected['name'] = $projected['discount_name'];
            }
            $allowed[] = $projected;
        }

        return $allowed;
    }
}
