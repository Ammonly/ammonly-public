<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;

/**
 * Manages shared record pin flags (`is_pinned` column) with fail-closed CBAC/BOLA,
 * Helpdesk company isolation, active lifecycle enforcement, and atomic SQL toggles.
 *
 * @package App\Core\Engine\Application\Service
 */
final readonly class RecordPinService
{
    /** @var list<string> */
    private const array SECURITY_COLUMNS = [
        'id',
        'owner',
        'owner_type',
        'created_by',
        'co_owners',
        'shared_with',
        'company_id',
        'special_access',
        'record_status',
        'is_superuser',
        'is_pinned',
    ];

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $guard = null,
    ) {
    }

    /**
     * Atomically toggles pinned state for an authorized active record.
     *
     * @throws InvalidArgumentException When table identifier is invalid.
     * @throws PermissionDeniedException When guard/context is missing, unauthenticated, or unauthorized.
     */
    public function togglePin(
        string $tableName,
        int $recordId,
        ?PermissionContext $context = null,
        ?string $moduleName = null,
    ): bool {
        $quotedTable = $this->quoteSafeTable($tableName);
        if ($recordId <= 0) {
            throw new PermissionDeniedException('Invalid record identifier for pin toggle.');
        }

        $effectiveModule = $this->resolveModuleName($tableName, $moduleName);
        $row = $this->authorizeRecordAccess($tableName, $recordId, $context, $effectiveModule, 'edit');
        /** @var PermissionContext $context */

        return $this->executeAtomicToggle($quotedTable, $recordId, $row, $context, $effectiveModule);
    }

    /**
     * Checks whether an authorized active record is pinned.
     *
     * Fails closed (returns false) when guard/context is missing, unauthenticated, or unauthorized.
     *
     * @throws InvalidArgumentException When table identifier is invalid.
     */
    public function isPinned(
        string $tableName,
        int $recordId,
        ?PermissionContext $context = null,
        ?string $moduleName = null,
    ): bool {
        $this->quoteSafeTable($tableName);
        if ($recordId <= 0 || $this->guard === null || $context === null || !$context->isAuthenticated()) {
            return false;
        }

        try {
            $effectiveModule = $this->resolveModuleName($tableName, $moduleName);
            $row = $this->authorizeRecordAccess($tableName, $recordId, $context, $effectiveModule, 'read');

            return (int) ($row['is_pinned'] ?? 0) === 1;
        } catch (PermissionDeniedException) {
            return false;
        }
    }

    /**
     * Checks if the table possesses an `is_pinned` column.
     */
    public function hasPinnedColumn(string $tableName): bool
    {
        if (preg_match('/[\r\n]/', $tableName) === 1 || !SqlIdentifierValidator::isValid($tableName)) {
            return false;
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'is_pinned');
    }

    /**
     * @return array<string, mixed>
     * @throws PermissionDeniedException
     */
    private function authorizeRecordAccess(
        string $tableName,
        int $recordId,
        ?PermissionContext $context,
        string $effectiveModule,
        string $operation,
    ): array {
        if ($this->guard === null || $context === null || !$context->isAuthenticated()) {
            throw new PermissionDeniedException('Authentication and permission guard are required for pin operations.');
        }

        CrossTierBoundaryGuard::assertModuleTierBoundary($effectiveModule, $context);
        $this->assertTableTierBoundary($tableName, $context);

        if (!$this->guard->canView($context, $effectiveModule)) {
            throw new PermissionDeniedException(sprintf('Access denied to module "%s".', $effectiveModule));
        }

        $row = $this->fetchSecurityRow($tableName, $recordId);
        if ($row === null || !$this->isActiveRecord($row)) {
            throw new PermissionDeniedException('Target record is unavailable or cannot be modified.');
        }

        $this->assertHelpdeskCompanyIsolation($row, $context, $effectiveModule);

        if (!$this->guard->canRecord($context, $row + ['module_name' => $effectiveModule], $operation)) {
            throw new PermissionDeniedException('Insufficient record permission for pin operation.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function executeAtomicToggle(
        string $quotedTable,
        int $recordId,
        array $row,
        PermissionContext $context,
        string $effectiveModule,
    ): bool {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $whereClauses = ['`id` = :id'];
            $params = [':id' => $recordId];

            if (array_key_exists('special_access', $row)) {
                $whereClauses[] = '`special_access` = 1';
            } elseif (array_key_exists('record_status', $row)) {
                $whereClauses[] = '`record_status` = 1';
            }

            if (
                $this->guard !== null
                && $context->actorTierId === 2
                && !$this->guard->canView($context, 'all_companies', $effectiveModule)
                && array_key_exists('company_id', $row)
                && $context->actorCompanyId !== null
            ) {
                $whereClauses[] = '`company_id` = :company_id';
                $params[':company_id'] = $context->actorCompanyId;
            }

            $whereSql = implode(' AND ', $whereClauses);
            $updateStmt = $this->pdo->prepare(
                "UPDATE {$quotedTable} SET `is_pinned` = 1 - `is_pinned` WHERE {$whereSql}"
            );
            $updateStmt->execute($params);
            if ($updateStmt->rowCount() === 0) {
                throw new PermissionDeniedException('Target record pin state could not be toggled.');
            }

            $selectStmt = $this->pdo->prepare("SELECT `is_pinned` FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
            $selectStmt->execute([':id' => $recordId]);
            $newVal = $selectStmt->fetchColumn();

            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $newVal !== false && (int) $newVal === 1;
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    private function fetchSecurityRow(string $tableName, int $recordId): ?array
    {
        $physicalCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $cols = array_values(array_filter(
            self::SECURITY_COLUMNS,
            static fn(string $col): bool => isset($physicalCols[$col])
        ));
        if ($cols === []) {
            $cols = ['id'];
        }

        $selectSql = implode(
            ', ',
            array_map(static fn(string $col): string => SqlIdentifierValidator::quote($col), $cols)
        );
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        $stmt = $this->pdo->prepare("SELECT {$selectSql} FROM {$quotedTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function isActiveRecord(array $row): bool
    {
        if (array_key_exists('special_access', $row)) {
            return (int) $row['special_access'] === 1;
        }
        if (array_key_exists('record_status', $row)) {
            return (int) $row['record_status'] === 1;
        }

        return true;
    }

    /** @param array<string, mixed> $row */
    private function assertHelpdeskCompanyIsolation(
        array $row,
        PermissionContext $context,
        string $effectiveModule,
    ): void {
        if (
            $this->guard === null
            || $context->actorTierId !== 2
            || $this->guard->canView($context, 'all_companies', $effectiveModule)
        ) {
            return;
        }
        if ($context->actorCompanyId === null || $context->actorCompanyId <= 0) {
            throw new PermissionDeniedException('Helpdesk company scope is required.');
        }
        if (array_key_exists('company_id', $row) && (int) $row['company_id'] !== $context->actorCompanyId) {
            throw new PermissionDeniedException('Cross-company record pin access is forbidden.');
        }
    }

    private function assertTableTierBoundary(string $tableName, PermissionContext $context): void
    {
        if ($context->actorTierId === AppTier::from('panel')->tierId()) {
            return;
        }
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier === null) {
            throw new PermissionDeniedException('Invalid actor tier context.');
        }
        $tblPrefix = TierRegistry::extractTablePrefix($tableName);
        if ($tblPrefix !== null && $tblPrefix !== $actorTier->prefix()) {
            throw new PermissionDeniedException('Cross-tier table access is forbidden.');
        }
    }

    private function resolveModuleName(string $tableName, ?string $moduleName): string
    {
        if ($moduleName !== null && trim($moduleName) !== '') {
            return trim($moduleName);
        }
        $stripped = preg_replace('/^[a-z][a-z0-9]{0,6}_(?:mod|core)_/', '', $tableName) ?? $tableName;

        return preg_replace('/_records$/', '', $stripped) ?? $stripped;
    }

    private function quoteSafeTable(string $tableName): string
    {
        if (preg_match('/[\r\n]/', $tableName) === 1) {
            throw new InvalidArgumentException(sprintf('Invalid table identifier "%s".', $tableName));
        }

        return SqlIdentifierValidator::quote($tableName);
    }
}
