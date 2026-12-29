<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Contracts\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Support\Contracts\Domain\Repository\ContractHoursBudgetRepositoryInterface;
use PDO;

/**
 * SQL repository for contract service hours budgets and work time billing persistence.
 *
 * @package App\Modules\Workspace\Support\Contracts\Infrastructure\Repository
 */
final readonly class SqlContractHoursBudgetRepository implements ContractHoursBudgetRepositoryInterface
{
    private const string WORK_TIME_SUFFIX = 'mod_work_time_records';
    private const string CONTRACTS_SUFFIX = 'mod_contracts_records';
    private const string COL_DURATION_HOURS = 'duration_hours';
    private const string COL_CONTRACT_ID = 'contract_id';
    private const string COL_SPECIAL_ACCESS = 'special_access';

    public function __construct(
        private PDO $pdo
    ) {
    }

    /** {@inheritdoc} */
    public function runInTransaction(callable $callback): mixed
    {
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        $committed = false;

        try {
            $result = $callback();
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $committed = true;

            return $result;
        } finally {
            if ($startedTx && !$committed && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    /** {@inheritdoc} */
    public function findWorkTimeEntry(string $prefix, int $workTimeId): ?array
    {
        return $this->fetchRow($this->sanitizePrefix($prefix) . self::WORK_TIME_SUFFIX, $workTimeId);
    }

    /** {@inheritdoc} */
    public function findContract(string $prefix, int $contractId, bool $forUpdate = false): ?array
    {
        $row = $this->fetchRow($this->sanitizePrefix($prefix) . self::CONTRACTS_SUFFIX, $contractId, $forUpdate);
        if ($row === null || !$this->isContractActive($row)) {
            return null;
        }

        return $row;
    }

    /** {@inheritdoc} */
    public function getWorkTypeBillingMultiplier(string $prefix, string $workType): float
    {
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $this->sanitizePrefix($prefix));

        return $semantics->getMetaFloat('work_time_type', $workType, 'billing_multiplier', 1.00);
    }

    /** {@inheritdoc} */
    public function getDefaultOvertimeHourlyRate(string $prefix): float
    {
        return RuntimeSettingResolver::getFloat(
            'contracts.default_overtime_hourly_rate',
            $this->pdo,
            $this->sanitizePrefix($prefix),
            0.00
        );
    }

    /** {@inheritdoc} */
    public function resolveContractIdFromTicket(string $prefix, int $ticketId): int
    {
        $tckTable = $this->sanitizePrefix($prefix) . 'mod_tickets_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tckTable, self::COL_CONTRACT_ID)) {
            return 0;
        }
        $where = '`id` = :id';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tckTable, self::COL_SPECIAL_ACCESS)) {
            $where .= ' AND `special_access` = 1';
        }
        $quotedTable = SqlIdentifierValidator::quote($tckTable);
        $stmt = $this->pdo->prepare("SELECT `contract_id` FROM {$quotedTable} WHERE {$where} LIMIT 1");
        $stmt->execute([':id' => $ticketId]);

        return (int) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function sumPriorBillableHours(
        string $prefix,
        int $contractId,
        int $excludeEntryId,
        ?string $referenceDate = null,
        ?string $cycleStart = null,
        ?string $cycleEnd = null
    ): float {
        $wtTable = $this->sanitizePrefix($prefix) . self::WORK_TIME_SUFFIX;
        if (
            !SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, self::COL_DURATION_HOURS)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, self::COL_CONTRACT_ID)
        ) {
            return 0.0;
        }

        $where = ['`contract_id` = :cid', '`is_billable` = 1'];
        $params = [':cid' => $contractId];
        $this->appendActiveWorkTimeFilters($wtTable, $where);
        $dateCol = $this->resolveWorkDateColumn($wtTable);
        $this->appendChronologicalPriorClause($dateCol, $excludeEntryId, $referenceDate, $where, $params);
        $this->appendBillingCycleClause($dateCol, $cycleStart, $cycleEnd, $where, $params);

        $quotedTable = SqlIdentifierValidator::quote($wtTable);
        $sql = sprintf(
            'SELECT COALESCE(SUM(`duration_hours`), 0) FROM %s WHERE %s',
            $quotedTable,
            implode(' AND ', $where)
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (float) $stmt->fetchColumn();
    }

    /** {@inheritdoc} */
    public function updateContractCycleHours(
        string $prefix,
        int $contractId,
        float $usedHours,
        float $remainingHours,
        float $overtimeHours
    ): void {
        $ctrTable = $this->sanitizePrefix($prefix) . self::CONTRACTS_SUFFIX;
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $ctrTable, 'used_hours_current_cycle')) {
            return;
        }
        $quotedTable = SqlIdentifierValidator::quote($ctrTable);
        $upd = $this->pdo->prepare(
            "UPDATE {$quotedTable}
             SET `used_hours_current_cycle` = :used,
                 `remaining_hours_current_cycle` = :rem,
                 `overtime_hours_current_cycle` = :over
             WHERE `id` = :id"
        );
        $upd->execute([
            ':used' => $usedHours,
            ':rem'  => $remainingHours,
            ':over' => $overtimeHours,
            ':id'   => $contractId,
        ]);
    }

    /** {@inheritdoc} */
    public function updateWorkTimeBilling(string $prefix, int $workTimeId, array $billing): void
    {
        $wtTable = $this->sanitizePrefix($prefix) . self::WORK_TIME_SUFFIX;
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, self::COL_DURATION_HOURS)) {
            return;
        }

        $sets = [
            '`duration_hours` = :dh',
            '`duration_minutes` = :dm',
            '`hourly_rate` = :rate',
            '`total_amount` = :total',
        ];
        $params = [
            ':dh'    => $billing[self::COL_DURATION_HOURS],
            ':dm'    => $billing['duration_minutes'],
            ':rate'  => $billing['hourly_rate'],
            ':total' => $billing['total_amount'],
            ':id'    => $workTimeId,
        ];

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'rate_multiplier')) {
            $sets[] = '`rate_multiplier` = :mult';
            $params[':mult'] = $billing['rate_multiplier'];
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'billing_status')) {
            $sets[] = '`billing_status` = :bstatus';
            $params[':bstatus'] = $billing['billing_status'];
        }
        if (
            $billing[self::COL_CONTRACT_ID] !== null
            && SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, self::COL_CONTRACT_ID)
        ) {
            $sets[] = '`contract_id` = COALESCE(`contract_id`, :cid)';
            $params[':cid'] = $billing[self::COL_CONTRACT_ID];
        }

        $where = '`id` = :id';
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, self::COL_SPECIAL_ACCESS)) {
            $where .= ' AND `special_access` = 1';
        }
        $quotedTable = SqlIdentifierValidator::quote($wtTable);
        $sql = sprintf('UPDATE %s SET %s WHERE %s', $quotedTable, implode(', ', $sets), $where);
        $this->pdo->prepare($sql)->execute($params);
    }

    /** {@inheritdoc} */
    public function recalculateTicketSpentHours(string $prefix, int $ticketId): void
    {
        $safePrefix = $this->sanitizePrefix($prefix);
        $wtTable = $safePrefix . self::WORK_TIME_SUFFIX;
        $tckTable = $safePrefix . 'mod_tickets_records';
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $tckTable, 'spent_hours')) {
            return;
        }

        $where = ['`ticket_id` = :tid'];
        $this->appendActiveWorkTimeFilters($wtTable, $where);
        $quotedWt = SqlIdentifierValidator::quote($wtTable);
        $stmt = $this->pdo->prepare(
            sprintf('SELECT COALESCE(SUM(`duration_hours`), 0) FROM %s WHERE %s', $quotedWt, implode(' AND ', $where))
        );
        $stmt->execute([':tid' => $ticketId]);
        $spent = round((float) $stmt->fetchColumn(), 2);

        $quotedTck = SqlIdentifierValidator::quote($tckTable);
        $this->pdo->prepare("UPDATE {$quotedTck} SET `spent_hours` = :s WHERE `id` = :id")
            ->execute([':s' => $spent, ':id' => $ticketId]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isContractActive(array $row): bool
    {
        if (isset($row[self::COL_SPECIAL_ACCESS]) && (int) $row[self::COL_SPECIAL_ACCESS] !== 1) {
            return false;
        }
        $status = strtolower(trim((string) ($row['contract_status'] ?? '')));

        return $status === '' || !in_array($status, ['cancelled', 'terminated', 'expired', 'inactive'], true);
    }

    /**
     * @param list<string> $where
     */
    private function appendActiveWorkTimeFilters(string $wtTable, array &$where): void
    {
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, self::COL_SPECIAL_ACCESS)) {
            $where[] = '`special_access` = 1';
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'status')) {
            $where[] = "(`status` IS NULL OR LOWER(`status`) NOT IN ('rejected', 'cancelled'))";
        }
    }

    private function resolveWorkDateColumn(string $wtTable): ?string
    {
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'work_date')) {
            return 'work_date';
        }

        return SqlTableSchemaHelper::hasColumn($this->pdo, $wtTable, 'start_date') ? 'start_date' : null;
    }

    /**
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private function appendChronologicalPriorClause(
        ?string $dateCol,
        int $excludeEntryId,
        ?string $referenceDate,
        array &$where,
        array &$params
    ): void {
        if ($excludeEntryId <= 0) {
            return;
        }
        $params[':exclude_id'] = $excludeEntryId;
        $trimmedDate = trim((string) ($referenceDate ?? ''));
        if ($dateCol === null || $trimmedDate === '') {
            $where[] = '`id` < :exclude_id';
            return;
        }

        $params[':work_date'] = $trimmedDate;
        $quotedCol = SqlIdentifierValidator::quote($dateCol);
        $where[] = sprintf(
            '((%1$s IS NULL AND `id` < :exclude_id) OR %1$s < :work_date '
            . 'OR (%1$s = :work_date AND `id` < :exclude_id))',
            $quotedCol
        );
    }

    /**
     * @param list<string>         $where
     * @param array<string, mixed> $params
     */
    private function appendBillingCycleClause(
        ?string $dateCol,
        ?string $cycleStart,
        ?string $cycleEnd,
        array &$where,
        array &$params
    ): void {
        if ($dateCol === null || $cycleStart === null || $cycleEnd === null) {
            return;
        }
        $params[':cycle_start'] = $cycleStart;
        $params[':cycle_end'] = $cycleEnd;
        $quotedCol = SqlIdentifierValidator::quote($dateCol);
        $where[] = sprintf('(%1$s IS NULL OR (%1$s >= :cycle_start AND %1$s <= :cycle_end))', $quotedCol);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRow(string $table, int $id, bool $forUpdate = false): ?array
    {
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
        if ($cols === []) {
            return null;
        }
        $quotedCols = array_map(static fn(string $c): string => SqlIdentifierValidator::quote($c), $cols);
        $colSql = implode(', ', $quotedCols);
        $quotedTable = SqlIdentifierValidator::quote($table);
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lock = ($forUpdate && $this->pdo->inTransaction() && in_array($driver, ['mysql', 'pgsql'], true))
            ? ' FOR UPDATE'
            : '';
        $stmt = $this->pdo->prepare("SELECT {$colSql} FROM {$quotedTable} WHERE `id` = :id LIMIT 1{$lock}");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function sanitizePrefix(string $prefix): string
    {
        return AppTier::tryFromPrefix($prefix)?->prefix() ?? AppTier::workspace()->prefix();
    }
}
