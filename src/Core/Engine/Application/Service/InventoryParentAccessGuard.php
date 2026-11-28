<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Enforces CBAC, cross-tier boundaries, Helpdesk company isolation, active lifecycle (`special_access = 1`),
 * and parent-record BOLA (`canRecord`) for inventory schema and line-item operations.
 */
final readonly class InventoryParentAccessGuard
{
    private const string TOOL_MODULE_BUILDER = 'module_builder';
    private const string OP_READ = 'read';
    private const array PARENT_SECURITY_COLUMNS = [
        'id',
        'owner',
        'owner_type',
        'co_owners',
        'created_by',
        'shared_with',
        'company_id',
        'special_access',
        'is_superuser',
        'is_system',
    ];

    /**
     * Asserts `module_builder` tool capability for inventory schema and field mutations (fails closed on null guard).
     */
    public function assertBuilderAuthorized(?PermissionGuard $guard, ?PermissionContext $context): void
    {
        if (
            $guard === null
            || $context === null
            || !$context->isAuthenticated()
            || !$guard->canTool($context, self::TOOL_MODULE_BUILDER)
        ) {
            throw PermissionDeniedException::superuserRequired(self::TOOL_MODULE_BUILDER);
        }
    }

    /**
     * Asserts authenticated actor, non-null guard, tier boundary, and module-level read/edit capability.
     */
    public function assertModuleActionAuthorized(
        ?PermissionGuard $guard,
        ModuleMetadata $module,
        string $operation,
        ?PermissionContext $context
    ): PermissionGuard {
        if ($guard === null || $context === null || !$context->isAuthenticated()) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($module->name, $context);
        $tableTierId = $this->resolveTableTierId($module->tableName);
        if (
            $tableTierId !== null
            && $context->actorTierId !== AppTier::Panel->tierId()
            && $tableTierId !== $context->actorTierId
        ) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        $permitted = $operation === self::OP_READ
            ? $guard->canView($context, 'module', $module->name)
            : $guard->canAction($context, $operation, $module->name);
        if (!$permitted) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        return $guard;
    }

    /**
     * Enforces parent-record existence, `special_access = 1`, Helpdesk `company_id` isolation, and `canRecord()`.
     */
    public function assertParentRecordAccess(
        ?PermissionGuard $guard,
        PDO $pdo,
        ModuleMetadata $module,
        int $recordId,
        string $operation,
        ?PermissionContext $context
    ): void {
        $activeGuard = $this->assertModuleActionAuthorized($guard, $module, $operation, $context);
        if ($recordId <= 0) {
            throw new InvalidArgumentException('Record ID must be positive.');
        }

        /** @var PermissionContext $actorContext */
        $actorContext = $context;
        $parentRow = $this->fetchParentRecordSnapshot($pdo, $module, $recordId);
        if (
            $parentRow === null
            || (array_key_exists('special_access', $parentRow) && (int) $parentRow['special_access'] !== 1)
        ) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        $this->assertHelpdeskCompanyIsolation($activeGuard, $module, $parentRow, $actorContext);

        $subject = $parentRow + ['module_name' => $module->name, 'module' => $module->name];
        $tableTierId = $this->resolveTableTierId($module->tableName);
        if ($tableTierId !== null && !isset($subject['tier_id'])) {
            $subject['tier_id'] = $tableTierId;
        }

        if (!$activeGuard->canRecord($actorContext, $subject, $operation)) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
    }

    /**
     * Resolves parent `record_id` for a given inventory line item primary key using quoted identifiers.
     */
    public function resolveParentRecordIdForItem(PDO $pdo, string $inventoryTable, int $itemId): ?int
    {
        $quotedTable = SqlIdentifierValidator::quote($inventoryTable);
        $resolved = null;

        try {
            $stmt = $pdo->prepare("SELECT `record_id` FROM {$quotedTable} WHERE `id` = :item_id LIMIT 1");
            if ($stmt !== false) {
                $stmt->bindValue(':item_id', $itemId, PDO::PARAM_INT);
                $stmt->execute();
                $recordId = $stmt->fetchColumn();
                if ($recordId !== false && (int) $recordId > 0) {
                    $resolved = (int) $recordId;
                }
            }
        } catch (PDOException $e) {
            error_log('[InventoryParentAccessGuard] Inventory item parent lookup failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $parentRow
     */
    private function assertHelpdeskCompanyIsolation(
        PermissionGuard $guard,
        ModuleMetadata $module,
        array $parentRow,
        PermissionContext $context
    ): void {
        if (
            $context->actorTierId !== AppTier::Helpdesk->tierId()
            || $guard->canView($context, 'all_companies', $module->name)
        ) {
            return;
        }

        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }

        if (
            array_key_exists('company_id', $parentRow)
            && (int) ($parentRow['company_id'] ?? 0) !== $context->actorCompanyId
        ) {
            throw PermissionDeniedException::superuserRequired($module->name);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchParentRecordSnapshot(PDO $pdo, ModuleMetadata $module, int $recordId): ?array
    {
        $baseTable = SqlIdentifierValidator::assertIdentifier($module->tableName, 'base table name');
        $pkColumn = $module->primaryKey !== '' ? $module->primaryKey : 'id';
        SqlIdentifierValidator::assertIdentifier($pkColumn, 'primary key column');

        $physicalCols = SqlTableSchemaHelper::getTableColumns($pdo, $baseTable);
        if ($physicalCols === [] || !isset($physicalCols[$pkColumn])) {
            return null;
        }

        $selected = array_values(array_unique(array_filter(
            array_merge([$pkColumn], self::PARENT_SECURITY_COLUMNS),
            static fn(string $col): bool => isset($physicalCols[$col])
        )));
        $colSql = implode(', ', array_map(
            static fn(string $col): string => SqlIdentifierValidator::quote($col),
            $selected
        ));
        $quotedTable = SqlIdentifierValidator::quote($baseTable);
        $quotedPk = SqlIdentifierValidator::quote($pkColumn);

        return $this->queryParentRow($pdo, $colSql, $quotedTable, $quotedPk, $recordId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function queryParentRow(
        PDO $pdo,
        string $colSql,
        string $quotedTable,
        string $quotedPk,
        int $recordId
    ): ?array {
        $result = null;

        try {
            $stmt = $pdo->prepare("SELECT {$colSql} FROM {$quotedTable} WHERE {$quotedPk} = :record_id LIMIT 1");
            if ($stmt !== false) {
                $stmt->bindValue(':record_id', $recordId, PDO::PARAM_INT);
                $stmt->execute();
                /** @var array<string, mixed>|false $row */
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                $result = is_array($row) ? $row : null;
            }
        } catch (PDOException $e) {
            error_log('[InventoryParentAccessGuard] Parent snapshot lookup failed: ' . $e->getMessage());
        }

        return $result;
    }

    private function resolveTableTierId(string $tableName): ?int
    {
        return match (substr($tableName, 0, 2)) {
            'p_'    => AppTier::Panel->tierId(),
            'h_'    => AppTier::Helpdesk->tierId(),
            'c_'    => AppTier::Crm->tierId(),
            's_'    => AppTier::Shop->tierId(),
            default => null,
        };
    }
}
