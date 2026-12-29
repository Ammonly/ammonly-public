<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Contracts\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for contract service hours budgets and work time billing calculations.
 *
 * @package App\Modules\Workspace\Support\Contracts\Domain\Repository
 */
interface ContractHoursBudgetRepositoryInterface
{
    /**
     * Executes a callback inside a database transaction, rolling back on any Throwable.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed;

    /**
     * Fetches a work time record by primary key for the given tier prefix.
     *
     * @return array<string, mixed>|null
     */
    public function findWorkTimeEntry(string $prefix, int $workTimeId): ?array;

    /**
     * Fetches a contract record by primary key for the given tier prefix.
     *
     * @return array<string, mixed>|null
     */
    public function findContract(string $prefix, int $contractId, bool $forUpdate = false): ?array;

    /**
     * Resolves the billing multiplier for a work time type from picklist semantics.
     */
    public function getWorkTypeBillingMultiplier(string $prefix, string $workType): float;

    /**
     * Resolves the default overtime hourly rate from runtime settings.
     */
    public function getDefaultOvertimeHourlyRate(string $prefix): float;

    /**
     * Resolves the contract ID linked to a ticket when available.
     */
    public function resolveContractIdFromTicket(string $prefix, int $ticketId): int;

    /**
     * Sums chronological prior billable active work time hours within the active billing cycle.
     */
    public function sumPriorBillableHours(
        string $prefix,
        int $contractId,
        int $excludeEntryId,
        ?string $referenceDate = null,
        ?string $cycleStart = null,
        ?string $cycleEnd = null
    ): float;

    /**
     * Persists recalculated cycle hours on a contract record.
     */
    public function updateContractCycleHours(
        string $prefix,
        int $contractId,
        float $usedHours,
        float $remainingHours,
        float $overtimeHours
    ): void;

    /**
     * Persists recalculated duration, rate, multiplier, amount, and billing status on a work time entry.
     *
     * @param array{
     *     contract_id: int|null,
     *     duration_hours: float,
     *     duration_minutes: int,
     *     hourly_rate: float,
     *     rate_multiplier: float,
     *     total_amount: float,
     *     billing_status: string
     * } $billing
     */
    public function updateWorkTimeBilling(string $prefix, int $workTimeId, array $billing): void;

    /**
     * Recalculates and updates `spent_hours` on a ticket from non-deleted work time entries.
     */
    public function recalculateTicketSpentHours(string $prefix, int $ticketId): void;
}
