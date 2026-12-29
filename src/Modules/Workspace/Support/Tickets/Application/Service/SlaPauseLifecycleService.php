<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Support\Contracts\Application\Service\SlaBusinessHoursCalculatorService;
use App\Modules\Workspace\Support\Tickets\Infrastructure\Repository\SqlTicketSlaLifecycleRepository;
use DateTimeImmutable;
use PDO;

/**
 * Manages SLA clock pausing and resuming on tickets when transitioning into or out of
 * customer-waiting/on-hold states defined in `#19 Picklists` (`*_core_picklist_value_records`).
 *
 * @package App\Modules\Workspace\Support\Tickets\Application\Service
 */
final readonly class SlaPauseLifecycleService
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private SlaBusinessHoursCalculatorService $calculator;
    private SqlTicketSlaLifecycleRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?SlaBusinessHoursCalculatorService $calculator = null,
        ?SqlTicketSlaLifecycleRepository $repository = null,
        ?string $tablePrefix = null,
    ) {
        $this->calculator = $calculator ?? new SlaBusinessHoursCalculatorService(null, $this->pdo, $tablePrefix);
        $this->repository = $repository ?? new SqlTicketSlaLifecycleRepository($this->pdo);
    }

    /**
     * Synchronizes SLA pause state whenever a ticket status changes.
     *
     * @return array{sla_is_paused: bool, sla_status: string, resolution_due: string|null, paused_total_seconds: int}
     */
    public function handleStatusTransition(
        string $tableName,
        int $ticketId,
        string $newStatus,
        ?DateTimeImmutable $now = null,
    ): array {
        $current = $now ?? new DateTimeImmutable();
        $prefix = $this->extractTablePrefix($tableName);
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $prefix);
        $pausable = array_values(array_unique(array_merge(
            $semantics->getValuesByCategories('ticket_status', ['on_hold']),
            $semantics->getValuesByMetaFlag('ticket_status', 'pauses_sla', true)
        )));

        if (in_array($newStatus, $pausable, true)) {
            return $this->pauseClock($tableName, $ticketId, $current);
        }

        return $this->resumeClock($tableName, $ticketId, $current);
    }

    /**
     * Pauses the SLA clock on a ticket if not already paused.
     *
     * @return array{sla_is_paused: bool, sla_status: string, resolution_due: string|null, paused_total_seconds: int}
     */
    public function pauseClock(string $tableName, int $ticketId, ?DateTimeImmutable $now = null): array
    {
        $current = $now ?? new DateTimeImmutable();
        $row = $this->repository->fetchTicketSlaRow($tableName, $ticketId);
        if ($row === null) {
            return [
                'sla_is_paused'        => false,
                'sla_status'           => 'within_sla',
                'resolution_due'       => null,
                'paused_total_seconds' => 0,
            ];
        }

        $alreadyPaused = (int) ($row['sla_is_paused'] ?? 0) === 1;
        $totalPaused = (int) ($row['sla_paused_total_seconds'] ?? 0);
        $resolutionDue = isset($row['resolution_due']) ? (string) $row['resolution_due'] : null;

        if (!$alreadyPaused) {
            $this->repository->markSlaPaused($tableName, $ticketId, $current->format(self::DATETIME_FORMAT));
        }

        return [
            'sla_is_paused'        => true,
            'sla_status'           => 'paused',
            'resolution_due'       => $resolutionDue,
            'paused_total_seconds' => $totalPaused,
        ];
    }

    /**
     * Resumes the SLA clock on a ticket and shifts `resolution_due` and `first_response_due`
     * forward by the exact elapsed business-seconds pause duration.
     *
     * @return array{sla_is_paused: bool, sla_status: string, resolution_due: string|null, paused_total_seconds: int}
     */
    public function resumeClock(
        string $tableName,
        int $ticketId,
        ?DateTimeImmutable $now = null,
        ?string $supportSchedule = null,
        ?string $calendarCode = null,
    ): array {
        $current = $now ?? new DateTimeImmutable();
        $row = $this->repository->fetchTicketSlaRow($tableName, $ticketId);
        if ($row === null) {
            return [
                'sla_is_paused'        => false,
                'sla_status'           => 'within_sla',
                'resolution_due'       => null,
                'paused_total_seconds' => 0,
            ];
        }

        $isPaused = (int) ($row['sla_is_paused'] ?? 0) === 1;
        $totalPaused = (int) ($row['sla_paused_total_seconds'] ?? 0);
        $resolutionDue = !empty($row['resolution_due']) ? (string) $row['resolution_due'] : null;
        $firstResponseDue = !empty($row['first_response_due']) ? (string) $row['first_response_due'] : null;

        if (!$isPaused) {
            return [
                'sla_is_paused'        => false,
                'sla_status'           => $this->calculator->evaluateSlaStatus($resolutionDue, false, $current),
                'resolution_due'       => $resolutionDue,
                'paused_total_seconds' => $totalPaused,
            ];
        }

        [$schedule, $calendar] = $this->resolveTicketScheduleAndCalendar(
            $tableName,
            $ticketId,
            $row,
            $supportSchedule,
            $calendarCode
        );
        $tz = $current->getTimezone();
        $pausedAtRaw = !empty($row['sla_paused_at']) ? (string) $row['sla_paused_at'] : null;
        $deltaSeconds = $pausedAtRaw !== null
            ? $this->calculator->calculateBusinessSecondsBetween(
                new DateTimeImmutable($pausedAtRaw, $tz),
                $current,
                $schedule,
                $calendar
            )
            : 0;

        $newTotalPaused = $totalPaused + $deltaSeconds;
        if ($resolutionDue !== null && $deltaSeconds > 0) {
            $resolutionDue = $this->calculator->shiftDueDateByPausedSeconds(
                new DateTimeImmutable($resolutionDue, $tz),
                $deltaSeconds,
                $schedule,
                $calendar
            )->format(self::DATETIME_FORMAT);
        }
        if ($firstResponseDue !== null && empty($row['first_response_at']) && $deltaSeconds > 0) {
            $firstResponseDue = $this->calculator->shiftDueDateByPausedSeconds(
                new DateTimeImmutable($firstResponseDue, $tz),
                $deltaSeconds,
                $schedule,
                $calendar
            )->format(self::DATETIME_FORMAT);
        }

        $newSlaStatus = $this->calculator->evaluateSlaStatus($resolutionDue, false, $current);
        $this->repository->markSlaResumed(
            $tableName,
            $ticketId,
            $newTotalPaused,
            $resolutionDue,
            $firstResponseDue,
            $newSlaStatus
        );

        return [
            'sla_is_paused'        => false,
            'sla_status'           => $newSlaStatus,
            'resolution_due'       => $resolutionDue,
            'paused_total_seconds' => $newTotalPaused,
        ];
    }

    /**
     * @param array<string, mixed> $slaRow
     * @return array{0: string, 1: string}
     */
    private function resolveTicketScheduleAndCalendar(
        string $tableName,
        int $ticketId,
        array $slaRow,
        ?string $supportSchedule,
        ?string $calendarCode,
    ): array {
        $explicitSchedule = $supportSchedule !== null ? trim($supportSchedule) : '';
        $explicitCalendar = $calendarCode !== null ? trim($calendarCode) : '';
        if ($explicitSchedule !== '' && $explicitCalendar !== '') {
            return [$explicitSchedule, $explicitCalendar];
        }

        [$contractSchedule, $contractCalendar] = $this->loadContractScheduleAndCalendar(
            $tableName,
            $ticketId,
            isset($slaRow['contract_id']) ? (int) $slaRow['contract_id'] : 0
        );

        return [
            $this->firstNonEmpty($explicitSchedule, $contractSchedule, $this->calculator->getDefaultSchedule()),
            $this->firstNonEmpty($explicitCalendar, $contractCalendar, $this->calculator->getDefaultCalendarCode()),
        ];
    }

    private function firstNonEmpty(string $primary, string $secondary, string $fallback): string
    {
        if ($primary !== '') {
            return $primary;
        }

        return $secondary !== '' ? $secondary : $fallback;
    }

    /** @return array{0: string, 1: string} */
    private function loadContractScheduleAndCalendar(string $tableName, int $ticketId, int $knownContractId): array
    {
        $contractId = $knownContractId;
        if ($contractId <= 0 && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'contract_id')) {
            $ticketRow = (new \App\Core\Engine\Application\Persistence\RecordSecurityRowReader())->fetch(
                $this->pdo,
                $tableName,
                $ticketId,
                ['contract_id']
            );
            $contractId = is_array($ticketRow) ? (int) ($ticketRow['contract_id'] ?? 0) : 0;
        }
        if ($contractId <= 0) {
            return ['', ''];
        }
        $prefix = $this->extractTablePrefix($tableName);
        $contract = $this->repository->fetchContractRow($prefix . 'mod_contracts_records', $contractId);
        if (!is_array($contract)) {
            return ['', ''];
        }

        return [
            trim((string) ($contract['support_hours'] ?? '')),
            trim((string) ($contract['holiday_calendar'] ?? '')),
        ];
    }

    private function extractTablePrefix(string $tableName): string
    {
        return \App\Core\Tier\Domain\Service\TierRegistry::extractTablePrefix($tableName)
            ?? AppTier::workspace()->prefix();
    }
}
