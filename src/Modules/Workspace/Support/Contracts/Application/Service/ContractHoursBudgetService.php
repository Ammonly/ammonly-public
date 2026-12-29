<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Contracts\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Support\Contracts\Domain\Repository\ContractHoursBudgetRepositoryInterface;
use App\Modules\Workspace\Support\Contracts\Infrastructure\Repository\SqlContractHoursBudgetRepository;
use PDO;

/**
 * Recalculates contract service hours budget (`included_hours`, `used_hours_current_cycle`,
 * `remaining_hours_current_cycle`, `overtime_hours_current_cycle`) and work time entry billing
 * amounts (`hourly_rate * rate_multiplier * duration_hours`) across CRM and Helpdesk.
 *
 * @package App\Modules\Workspace\Support\Contracts\Application\Service
 */
final readonly class ContractHoursBudgetService
{
    private const string STATUS_UNBILLED = 'unbilled';

    private ContractHoursBudgetRepositoryInterface $repository;
    private ContractBillingCycleResolver $cycleResolver;

    public function __construct(
        ContractHoursBudgetRepositoryInterface|PDO $repository,
        ?ContractBillingCycleResolver $cycleResolver = null,
    ) {
        $this->repository = $repository instanceof PDO
            ? new SqlContractHoursBudgetRepository($repository)
            : $repository;
        $this->cycleResolver = $cycleResolver ?? new ContractBillingCycleResolver();
    }

    /**
     * Calculates duration, multiplier, hourly rate, and total net amount for a work time entry,
     * then updates the linked ticket's `spent_hours` and the contract's hours budget atomically.
     *
     * @return array{
     *   duration_hours: float,
     *   hourly_rate: float,
     *   rate_multiplier: float,
     *   total_amount: float,
     *   billing_status: string
     * }
     */
    public function recalculateWorkTimeAndBudget(int $workTimeId, ?string $tierPrefix = null): array
    {
        $prefix = $this->resolveEffectivePrefix($tierPrefix);

        return $this->repository->runInTransaction(
            fn(): array => $this->executeWorkTimeRecalculation($workTimeId, $prefix)
        );
    }

    /**
     * Recalculates a contract's cycle hours and persists the updated values.
     *
     * @return array{
     *   included_hours: float,
     *   used_hours: float,
     *   remaining_hours: float,
     *   overtime_hours: float,
     *   within_included_package: bool,
     *   entry_overtime_hours: float
     * }
     */
    public function recalculateContractBudget(
        int $contractId,
        ?string $tierPrefix = null,
        int $currentEntryId = 0,
        float $currentEntryHours = 0.0,
        bool $currentEntryBillable = true,
        ?string $referenceDate = null,
    ): array {
        $prefix = $this->resolveEffectivePrefix($tierPrefix);
        $contract = $this->repository->findContract($prefix, $contractId, true);
        $includedHours = (float) ($contract['included_hours'] ?? 0.0);
        [$cycleStart, $cycleEnd] = $this->cycleResolver->resolve($contract, $referenceDate);

        $priorUsed = $this->repository->sumPriorBillableHours(
            $prefix,
            $contractId,
            $currentEntryId,
            $referenceDate,
            $cycleStart,
            $cycleEnd
        );

        $totalUsed = round($priorUsed + ($currentEntryBillable ? $currentEntryHours : 0.0), 2);
        $remaining = max(0.0, round($includedHours - $totalUsed, 2));
        $overtime = max(0.0, round($totalUsed - $includedHours, 2));

        $priorRemaining = max(0.0, $includedHours - $priorUsed);
        $entryOvertime = $currentEntryBillable ? max(0.0, round($currentEntryHours - $priorRemaining, 2)) : 0.0;
        $withinPackage = $includedHours > 0.0 && $entryOvertime <= 0.0;

        if ($contract !== null) {
            $this->repository->updateContractCycleHours($prefix, $contractId, $totalUsed, $remaining, $overtime);
        }

        return [
            'included_hours'          => $includedHours,
            'used_hours'              => $totalUsed,
            'remaining_hours'         => $remaining,
            'overtime_hours'          => $overtime,
            'within_included_package' => $withinPackage,
            'entry_overtime_hours'    => $entryOvertime,
        ];
    }

    /**
     * @return array{
     *   duration_hours: float,
     *   hourly_rate: float,
     *   rate_multiplier: float,
     *   total_amount: float,
     *   billing_status: string
     * }
     */
    private function executeWorkTimeRecalculation(int $workTimeId, string $prefix): array
    {
        $entry = $this->repository->findWorkTimeEntry($prefix, $workTimeId);
        if ($entry === null || !$this->isEntryEligibleForRecalculation($entry)) {
            return $this->emptyCalculationResult();
        }

        $durationHours = $this->resolveDurationHours($entry);
        $durationMinutes = (int) round($durationHours * 60);
        $workType = (string) ($entry['work_time_type'] ?? 'work');
        $multiplier = isset($entry['rate_multiplier']) && (float) $entry['rate_multiplier'] > 0
            ? (float) $entry['rate_multiplier']
            : $this->repository->getWorkTypeBillingMultiplier($prefix, $workType);

        $ticketId = !empty($entry['ticket_id']) ? (int) $entry['ticket_id'] : 0;
        $rawContractId = !empty($entry['contract_id']) ? (int) $entry['contract_id'] : 0;
        if ($rawContractId <= 0 && $ticketId > 0) {
            $rawContractId = $this->repository->resolveContractIdFromTicket($prefix, $ticketId);
        }

        $contract = $rawContractId > 0 ? $this->repository->findContract($prefix, $rawContractId, true) : null;
        $activeContractId = $contract !== null ? $rawContractId : 0;
        $hourlyRate = $this->resolveHourlyRate($entry, $contract, $prefix);
        $isBillable = (int) ($entry['is_billable'] ?? 1) === 1 && !$this->isEntryRejected($entry);
        $referenceDate = $this->extractEntryReferenceDate($entry);

        $budgetSummary = $activeContractId > 0
            ? $this->recalculateContractBudget(
                $activeContractId,
                $prefix,
                $workTimeId,
                $durationHours,
                $isBillable,
                $referenceDate
            )
            : null;

        [$billingStatus, $totalAmount] = $this->resolveBillingOutcome(
            $entry,
            $isBillable,
            $activeContractId,
            $budgetSummary,
            $durationHours,
            $hourlyRate,
            $multiplier
        );

        $this->repository->updateWorkTimeBilling($prefix, $workTimeId, [
            'contract_id'      => $activeContractId > 0 ? $activeContractId : null,
            'duration_hours'   => $durationHours,
            'duration_minutes' => $durationMinutes,
            'hourly_rate'      => $hourlyRate,
            'rate_multiplier'  => $multiplier,
            'total_amount'     => $totalAmount,
            'billing_status'   => $billingStatus,
        ]);

        if ($ticketId > 0) {
            $this->repository->recalculateTicketSpentHours($prefix, $ticketId);
        }

        return [
            'duration_hours'  => $durationHours,
            'hourly_rate'     => $hourlyRate,
            'rate_multiplier' => $multiplier,
            'total_amount'    => $totalAmount,
            'billing_status'  => $billingStatus,
        ];
    }

    private function resolveEffectivePrefix(?string $tierPrefix): string
    {
        return ($tierPrefix !== null && TierRegistry::isValidPrefix($tierPrefix))
            ? $tierPrefix
            : AppTier::workspace()->prefix();
    }

    /** @param array<string, mixed> $entry */
    private function isEntryEligibleForRecalculation(array $entry): bool
    {
        return !isset($entry['special_access']) || (int) $entry['special_access'] === 1;
    }

    /** @param array<string, mixed> $entry */
    private function isEntryRejected(array $entry): bool
    {
        $status = strtolower(trim((string) ($entry['status'] ?? '')));

        return in_array($status, ['rejected', 'cancelled'], true);
    }

    /**
     * @param array<string, mixed>      $entry
     * @param array<string, mixed>|null $contract
     */
    private function resolveHourlyRate(array $entry, ?array $contract, string $prefix): float
    {
        if (isset($entry['hourly_rate']) && (float) $entry['hourly_rate'] > 0) {
            return (float) $entry['hourly_rate'];
        }

        return (float) ($contract['hourly_rate_overtime'] ?? $this->repository->getDefaultOvertimeHourlyRate($prefix));
    }

    /** @param array<string, mixed> $entry */
    private function extractEntryReferenceDate(array $entry): ?string
    {
        $raw = trim((string) ($entry['work_date'] ?? ($entry['start_date'] ?? '')));

        return $raw !== '' ? $raw : null;
    }

    /**
     * @return array{
     *   duration_hours: float,
     *   hourly_rate: float,
     *   rate_multiplier: float,
     *   total_amount: float,
     *   billing_status: string
     * }
     */
    private function emptyCalculationResult(): array
    {
        return [
            'duration_hours'  => 0.0,
            'hourly_rate'     => 0.0,
            'rate_multiplier' => 1.0,
            'total_amount'    => 0.0,
            'billing_status'  => self::STATUS_UNBILLED,
        ];
    }

    /**
     * @param array<string, mixed>      $entry
     * @param array<string, mixed>|null $budgetSummary
     * @return array{0: string, 1: float}
     */
    private function resolveBillingOutcome(
        array $entry,
        bool $isBillable,
        int $contractId,
        ?array $budgetSummary,
        float $durationHours,
        float $hourlyRate,
        float $multiplier
    ): array {
        if (!$isBillable) {
            return ['non_billable', 0.0];
        }
        if ($budgetSummary !== null && (bool) $budgetSummary['within_included_package']) {
            return ['included_in_contract', 0.0];
        }

        $status = $contractId > 0 ? 'overtime_billable' : (string) ($entry['billing_status'] ?? self::STATUS_UNBILLED);
        $billableHours = $budgetSummary !== null ? (float) $budgetSummary['entry_overtime_hours'] : $durationHours;

        return [$status, round($billableHours * $hourlyRate * $multiplier, 2)];
    }

    /** @param array<string, mixed> $entry */
    private function resolveDurationHours(array $entry): float
    {
        $explicit = (float) ($entry['duration_hours'] ?? 0.0);
        if ($explicit > 0.0) {
            return round($explicit, 2);
        }
        $start = !empty($entry['start_date']) ? strtotime((string) $entry['start_date']) : false;
        $end = !empty($entry['end_date']) ? strtotime((string) $entry['end_date']) : false;
        if ($start !== false && $end !== false && $end > $start) {
            return round(($end - $start) / 3600, 2);
        }

        return 0.0;
    }
}
