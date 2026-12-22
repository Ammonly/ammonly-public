<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Tickets\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Contracts\Application\Service\SlaBusinessHoursCalculatorService;
use App\Modules\User\Tickets\Infrastructure\Repository\SqlTicketSlaLifecycleRepository;
use DateTimeImmutable;
use PDO;

/**
 * Coordinates automatic SLA deadline calculation on ticket creation, SLA pause/resume
 * and pending timer defaults on status transitions, CSAT token issuance on resolution,
 * and automatic wakeup on customer comment or inbound email using `#19 Picklists` and `#8 Settings`.
 *
 * @package App\Modules\User\Tickets\Application\Service
 */
final readonly class TicketSlaAndPendingLifecycleService
{
    private const string IDENTIFIER_PATTERN = '/^\w+$/';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const string PICKLIST_TICKET_STATUS = 'ticket_status';
    private const string PICKLIST_TICKET_PRIORITY = 'ticket_priority';

    private SlaBusinessHoursCalculatorService $calculator;
    private SlaPauseLifecycleService $pauseService;
    private TicketCsatSurveyService $csatService;
    private SqlTicketSlaLifecycleRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?SlaBusinessHoursCalculatorService $calculator = null,
        ?SlaPauseLifecycleService $pauseService = null,
        ?TicketCsatSurveyService $csatService = null,
        ?SqlTicketSlaLifecycleRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlTicketSlaLifecycleRepository($this->pdo);
        $this->calculator = $calculator ?? new SlaBusinessHoursCalculatorService(null, $this->pdo);
        $this->pauseService = $pauseService
            ?? new SlaPauseLifecycleService($this->pdo, $this->calculator, $this->repository);
        $this->csatService = $csatService ?? new TicketCsatSurveyService($this->pdo);
    }

    /**
     * Calculates and persists `first_response_due` and `resolution_due` when a ticket is created.
     *
     * @param array<string, mixed> $data
     */
    public function onTicketCreated(string $tableName, int $ticketId, array $data): void
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $crmPrefix = AppTier::crm()->prefix();
        if (!preg_match(self::IDENTIFIER_PATTERN, $tableName)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'resolution_due')
            || (!empty($data['resolution_due']) && !empty($data['first_response_due']))
        ) {
            return;
        }

        $prefix = str_starts_with($tableName, $helpdeskPrefix) ? $helpdeskPrefix : $crmPrefix;
        $contractId = !empty($data['contract_id']) ? (int) $data['contract_id'] : 0;
        $defaultPriority = RuntimeSettingResolver::getString(
            'helpdesk_default_priority',
            $this->pdo,
            $prefix,
            'p3_medium'
        );
        $priority = !empty($data['priority']) ? (string) $data['priority'] : $defaultPriority;

        [$schedule, $calendar, $respMinutes, $resMinutes] = $this->resolveSlaParameters(
            $prefix,
            $contractId,
            $priority
        );

        $now = new DateTimeImmutable();
        $firstResponseDue = $this->calculator
            ->calculateDueDate($now, $respMinutes, $schedule, $calendar)
            ->format(self::DATETIME_FORMAT);
        $resolutionDue = $this->calculator
            ->calculateDueDate($now, $resMinutes, $schedule, $calendar)
            ->format(self::DATETIME_FORMAT);

        $this->repository->persistCreatedDeadlines(
            $tableName,
            $ticketId,
            $firstResponseDue,
            $resolutionDue,
            SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'sla_status')
        );
    }

    /**
     * Handles SLA pause/resume, default `pending_until`, CSAT token generation,
     * and auto-unlock when a ticket's `ticket_status` is updated.
     *
     * @param array<string, mixed> $oldRow
     * @param array<string, mixed> $newData
     */
    public function onTicketUpdated(string $tableName, int $ticketId, array $oldRow, array $newData): void
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $crmPrefix = AppTier::crm()->prefix();
        $oldStatus = (string) ($oldRow[self::PICKLIST_TICKET_STATUS] ?? '');
        $newStatus = isset($newData[self::PICKLIST_TICKET_STATUS])
            ? (string) $newData[self::PICKLIST_TICKET_STATUS]
            : $oldStatus;

        if (!preg_match(self::IDENTIFIER_PATTERN, $tableName) || $newStatus === '' || $newStatus === $oldStatus) {
            return;
        }

        $prefix = str_starts_with($tableName, $helpdeskPrefix) ? $helpdeskPrefix : $crmPrefix;
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $prefix);

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'sla_is_paused')) {
            $this->pauseService->handleStatusTransition($tableName, $ticketId, $newStatus);
        }

        $pendingStatuses = $semantics->getValuesByMetaFlag(self::PICKLIST_TICKET_STATUS, 'is_pending_timer', true);
        if (in_array($newStatus, $pendingStatuses, true)
            && empty($newData['pending_until'])
            && empty($oldRow['pending_until'])
            && SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'pending_until')
        ) {
            $defaultHours = max(
                1,
                RuntimeSettingResolver::getInt('helpdesk.pending_default_hours', $this->pdo, $prefix, maxBound: 8760)
            );
            $defaultUntil = (new DateTimeImmutable(sprintf('+%d hours', $defaultHours)))
                ->format(self::DATETIME_FORMAT);
            $this->repository->updatePendingUntil($tableName, $ticketId, $defaultUntil);
        }

        $wonStatuses = array_values(array_unique(array_merge(
            $semantics->getValuesByCategories(self::PICKLIST_TICKET_STATUS, ['won']),
            $semantics->getValuesByMetaFlag(self::PICKLIST_TICKET_STATUS, 'issues_csat', true)
        )));
        if (in_array($newStatus, $wonStatuses, true)) {
            $this->applyResolvedStatusEffects($tableName, $ticketId);
        }
    }

    /**
     * Automatically wakes up a waiting/pending ticket when a customer replies or an inbound email arrives.
     */
    public function onCustomerReplyOrInboundEmail(string $tableName, int $ticketId): void
    {
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $crmPrefix = AppTier::crm()->prefix();
        if (!preg_match(self::IDENTIFIER_PATTERN, $tableName)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, self::PICKLIST_TICKET_STATUS)
        ) {
            return;
        }

        $prefix = str_starts_with($tableName, $helpdeskPrefix) ? $helpdeskPrefix : $crmPrefix;
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $prefix);
        $wakeupStatuses = $semantics->getValuesByMetaFlag(self::PICKLIST_TICKET_STATUS, 'wakes_on_reply', true);
        $status = $this->repository->fetchTicketStatus($tableName, $ticketId);

        if (!in_array($status, $wakeupStatuses, true)) {
            return;
        }

        $targetStatus = $semantics->getMetaString(self::PICKLIST_TICKET_STATUS, $status, 'wakeup_target_status');
        if ($targetStatus === '') {
            $openStatuses = $semantics->getValuesByCategories(self::PICKLIST_TICKET_STATUS, ['open']);
            $targetStatus = $openStatuses[1] ?? ($openStatuses[0] ?? 'in_progress');
        }

        $this->repository->wakeUpTicket(
            $tableName,
            $ticketId,
            SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'pending_until'),
            $targetStatus
        );

        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'sla_is_paused')) {
            $this->pauseService->resumeClock($tableName, $ticketId);
        }
    }

    private function applyResolvedStatusEffects(string $tableName, int $ticketId): void
    {
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'csat_token')) {
            $this->csatService->ensureSurveyToken($tableName, $ticketId);
        }
        if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'is_locked')) {
            $this->repository->unlockResolvedTicket($tableName, $ticketId);
        }
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3: int}
     */
    private function resolveSlaParameters(string $prefix, int $contractId, string $priority): array
    {
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $prefix);
        $fallbackResp = max(
            1,
            RuntimeSettingResolver::getInt(
                'helpdesk.default_sla_response_minutes',
                $this->pdo,
                $prefix,
                maxBound: 525_600
            )
        );
        $fallbackRes = max(
            1,
            RuntimeSettingResolver::getInt(
                'helpdesk.default_sla_resolution_minutes',
                $this->pdo,
                $prefix,
                maxBound: 525_600
            )
        );
        $defaultResp = $semantics->getMetaInt(
            self::PICKLIST_TICKET_PRIORITY,
            $priority,
            'sla_response_minutes',
            $fallbackResp
        );
        $defaultRes = $semantics->getMetaInt(
            self::PICKLIST_TICKET_PRIORITY,
            $priority,
            'sla_resolution_minutes',
            $fallbackRes
        );

        $defaultSchedule = $this->calculator->getDefaultSchedule();
        $defaultCalendar = $this->calculator->getDefaultCalendarCode();

        $ctr = $this->repository->fetchContractRow($prefix . 'mod_contracts_records', $contractId);
        if ($ctr === null) {
            return [$defaultSchedule, $defaultCalendar, $defaultResp, $defaultRes];
        }

        $schedule = !empty($ctr['support_hours']) ? (string) $ctr['support_hours'] : $defaultSchedule;
        $calendar = !empty($ctr['holiday_calendar']) ? (string) $ctr['holiday_calendar'] : $defaultCalendar;
        $resp = !empty($ctr['sla_response_hours'])
            ? max(1, (int) round((float) $ctr['sla_response_hours'] * 60))
            : $defaultResp;
        $res = !empty($ctr['sla_resolution_hours'])
            ? max(1, (int) round((float) $ctr['sla_resolution_hours'] * 60))
            : $defaultRes;

        return [$schedule, $calendar, $resp, $res];
    }
}
