<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Engine\Domain\Model\Support\ModuleMetadataHydrator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlUserTaskQueueRepository;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowTicketSupportRepositoryInterface;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowTicketSupportRepository;
use App\Modules\Workspace\Desk\Emails\Application\Service\Scanner\EmailEntityMatcher;
use App\Modules\Workspace\Support\Tickets\Application\Service\SlaPauseLifecycleService;
use DateTimeImmutable;
use Exception;
use PDO;

/** Handles workflow actions for Pending Timers, SLA Pause/Resume, Ticket Locking, Round-Robin, and Comments. */
final readonly class WorkflowDelayAndSlaActionHandler
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const array ALLOWED_NOTIFICATION_TYPES = [
        'info', 'promo', 'success', 'warning', 'danger', 'security', 'mention', 'workflow',
    ];
    private const array VALID_DISPLAY_MODES = ['banner', 'bell', 'both'];
    private const array VALID_VIEW_ACCESS = ['private', 'public', 'authenticated', 'guest'];

    private ?PDO $pdo;
    private ?WorkflowTicketSupportRepositoryInterface $ticketSupportRepo;
    private string $tablePrefix;

    public function __construct(
        PDO|WorkflowTicketSupportRepositoryInterface|null $pdo = null,
        ?string $tablePrefix = null,
        private ?SlaPauseLifecycleService $slaPauseService = null,
        ?WorkflowTicketSupportRepositoryInterface $ticketSupportRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $fallbackRepo = $this->pdo !== null
            ? new SqlWorkflowTicketSupportRepository($this->pdo, $this->tablePrefix)
            : null;
        $passedRepo = $pdo instanceof WorkflowTicketSupportRepositoryInterface ? $pdo : $fallbackRepo;
        $this->ticketSupportRepo = $ticketSupportRepo ?? $passedRepo;
    }

    /** @param array<string, mixed> $params */
    public function executeActionSetPendingTimer(
        WorkflowExecutionContext $execContext,
        array $params,
        ?Workflow $workflow = null,
    ): WorkflowExecutionContext {
        unset($workflow);
        $pendingStatus = (string) ($params['pending_status'] ?? 'pending_reminder');
        $offsetHours = max(1, (int) ($params['offset_hours'] ?? 24));
        $pendingUntil = (new DateTimeImmutable())->modify("+{$offsetHours} hours")->format(self::DATETIME_FORMAT);
        $ticketId = $this->resolveTicketId($execContext);
        if ($this->ticketSupportRepo !== null && $ticketId > 0) {
            $this->ticketSupportRepo->schedulePendingTimer($ticketId, $pendingStatus, $pendingUntil);
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'ticket_status' => $pendingStatus,
            'pending_until' => $pendingUntil,
        ]));
    }

    /** @param array<string, mixed> $params */
    public function executeActionPauseResumeSla(
        WorkflowExecutionContext $execContext,
        array $params,
        ?Workflow $workflow = null,
    ): WorkflowExecutionContext {
        unset($workflow);
        $shouldPause = strtolower(trim((string) ($params['mode'] ?? 'pause'))) !== 'resume';
        $now = ($params['_now'] ?? null) instanceof DateTimeImmutable ? $params['_now'] : new DateTimeImmutable();
        $ticketId = $this->resolveTicketId($execContext);
        $tableName = $this->tablePrefix . 'mod_tickets_records';
        if (!$execContext->dryRun && $this->pdo !== null && $ticketId > 0) {
            return $this->applyPersistedSlaTransition($execContext, $tableName, $ticketId, $shouldPause, $now, $params);
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'sla_is_paused' => $shouldPause ? 1 : 0,
            'sla_paused_at' => $shouldPause ? $now->format(self::DATETIME_FORMAT) : null,
        ]));
    }

    /** @param array<string, mixed> $params */
    private function applyPersistedSlaTransition(
        WorkflowExecutionContext $execContext,
        string $tableName,
        int $ticketId,
        bool $shouldPause,
        DateTimeImmutable $now,
        array $params,
    ): WorkflowExecutionContext {
        assert($this->pdo !== null);
        $nowFormatted = $now->format(self::DATETIME_FORMAT);
        try {
            $hasFullSla = $this->slaPauseService !== null
                || SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'sla_paused_total_seconds');
            if ($hasFullSla) {
                return $this->delegateSlaLifecycleTransition(
                    $execContext,
                    $tableName,
                    $ticketId,
                    $shouldPause,
                    $now,
                    $params
                );
            }
            $mod = (new ModuleMetadataHydrator())->hydrateFromRow([
                'id' => 0, 'type' => 'crud', 'name' => 'tickets', 'table_name' => $tableName,
            ]);
            (new UniversalPersistenceManager($this->pdo, null, $this->tablePrefix))->update(
                $mod,
                $ticketId,
                ['sla_is_paused' => $shouldPause ? 1 : 0, 'sla_paused_at' => $shouldPause ? $nowFormatted : null],
                []
            );
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'sla_is_paused' => $shouldPause ? 1 : 0,
            'sla_paused_at' => $shouldPause ? $nowFormatted : null,
        ]));
    }

    /** @param array<string, mixed> $params */
    private function delegateSlaLifecycleTransition(
        WorkflowExecutionContext $execContext,
        string $tableName,
        int $ticketId,
        bool $shouldPause,
        DateTimeImmutable $now,
        array $params,
    ): WorkflowExecutionContext {
        assert($this->pdo !== null);
        $svc = $this->slaPauseService ?? new SlaPauseLifecycleService($this->pdo, null, null, $this->tablePrefix);
        $schedule = isset($params['support_schedule']) ? (string) $params['support_schedule'] : null;
        $calendar = isset($params['calendar_code']) ? (string) $params['calendar_code'] : null;
        $state = $shouldPause
            ? $svc->pauseClock($tableName, $ticketId, $now)
            : $svc->resumeClock($tableName, $ticketId, $now, $schedule, $calendar);
        $pausedAt = $state['sla_is_paused']
            ? ($execContext->currentData['sla_paused_at'] ?? $now->format(self::DATETIME_FORMAT))
            : null;
        $extra = $state['resolution_due'] !== null ? ['resolution_due' => $state['resolution_due']] : [];

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'sla_is_paused'            => $state['sla_is_paused'] ? 1 : 0,
            'sla_paused_at'            => $pausedAt,
            'sla_status'               => $state['sla_status'],
            'sla_paused_total_seconds' => $state['paused_total_seconds'],
        ] + $extra));
    }

    /** @param array<string, mixed> $params */
    public function executeActionLockTicket(
        WorkflowExecutionContext $execContext,
        array $params,
        ?Workflow $workflow = null,
    ): WorkflowExecutionContext {
        unset($workflow);
        $lock = (bool) ($params['lock'] ?? true);
        $ownerId = (int) ($execContext->currentData['owner'] ?? 1);
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $ticketId = $this->resolveTicketId($execContext);
        if ($this->ticketSupportRepo !== null && $ticketId > 0) {
            $this->ticketSupportRepo->setTicketLockState($ticketId, $lock, $ownerId, $now);
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'is_locked' => $lock ? 1 : 0,
            'locked_by' => $lock ? $ownerId : null,
            'locked_at' => $lock ? $now : null,
        ]));
    }

    /** Assigns the ticket to the active agent with the fewest open tickets. */
    public function executeActionAssignRoundRobin(WorkflowExecutionContext $execContext): WorkflowExecutionContext
    {
        $ticketId = $this->resolveTicketId($execContext);
        if ($this->ticketSupportRepo === null || $ticketId <= 0) {
            return $execContext;
        }
        $assignedUserId = $this->ticketSupportRepo->assignLeastLoadedAgent($ticketId);
        if ($assignedUserId === null || $assignedUserId <= 0) {
            return $execContext;
        }

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'owner' => $assignedUserId,
        ]));
    }

    /** @param array<string, mixed> $params */
    public function executeActionCreateComment(
        WorkflowExecutionContext $execContext,
        array $params,
    ): WorkflowExecutionContext {
        $rawBody = trim((string) ($params['body'] ?? ($params['comment_body'] ?? '')));
        $body = $rawBody !== '' ? trim(HtmlSanitizerService::sanitize($rawBody)) : '';
        $targetId = $this->resolveTicketId($execContext);
        if ($body === '' || $this->ticketSupportRepo === null || $targetId <= 0) {
            return $execContext;
        }
        $targetModule = isset($execContext->currentData['ticket_id']) ? 'tickets' : $execContext->moduleName;
        $actorId = max(1, (int) ($execContext->actorUserId ?? 1));
        $this->ticketSupportRepo->appendSanitizedComment($targetModule, $targetId, $actorId, $body);

        return $execContext;
    }

    /** @param array<string, mixed> $params */
    public function executeNodeDelayTimer(
        WorkflowExecutionContext $execContext,
        array $params,
    ): WorkflowExecutionContext {
        $amount = max(1, (int) ($params['delay_amount'] ?? ($params['offset_hours'] ?? 1)));
        $unit = (string) ($params['delay_unit'] ?? 'hours');
        $modifier = match ($unit) {
            'minutes' => "+{$amount} minutes",
            'days'    => "+{$amount} days",
            default   => "+{$amount} hours",
        };
        $resumeAt = (new DateTimeImmutable())->modify($modifier)->format(self::DATETIME_FORMAT);

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'workflow_resume_at' => $resumeAt,
        ]));
    }

    /** @param array<string, mixed> $params */
    public function executeActionAppendEmailToTicket(
        WorkflowExecutionContext $execContext,
        array $params = [],
    ): WorkflowExecutionContext {
        if ($this->pdo === null || $this->ticketSupportRepo === null) {
            return $execContext;
        }
        $ticketId = (new EmailEntityMatcher($this->pdo, $this->tablePrefix))->resolveAuthorizedWorkflowTicketId(
            $this->resolveTicketId($execContext),
            (int) ($execContext->currentData['candidate_ticket_id'] ?? 0),
            $execContext->currentData,
            $params
        );
        if ($ticketId <= 0) {
            return $execContext;
        }
        $activeContext = $execContext->withCurrentData(array_merge($execContext->currentData, [
            'ticket_id' => $ticketId,
        ]));
        $body = trim((string) ($activeContext->currentData['body_text']
            ?? ($activeContext->currentData['body_html'] ?? '')));
        if ($body !== '') {
            $this->executeActionCreateComment($activeContext, ['body' => $body]);
        }
        $emailId = $activeContext->moduleName === 'emails' ? (int) $activeContext->recordId : 0;
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        $hasFullSla = $this->ticketSupportRepo->reopenTicketFromCustomerReply($ticketId, $emailId, $now);
        if ($hasFullSla) {
            try {
                $svc = $this->slaPauseService
                    ?? new SlaPauseLifecycleService($this->pdo, null, null, $this->tablePrefix);
                $svc->resumeClock($this->tablePrefix . 'mod_tickets_records', $ticketId);
            } catch (Exception $e) {
                error_log($e->getMessage());
            }
        }

        return $activeContext;
    }

    /** @param array<string, mixed> $params */
    public function executeActionSendNotification(
        WorkflowExecutionContext $execContext,
        array $params,
    ): WorkflowExecutionContext {
        if ($this->pdo === null) {
            return $execContext;
        }
        $ownerId = max(1, (int) ($params['recipient_user_id'] ?? ($execContext->currentData['owner'] ?? 1)));
        $creatorId = max(1, (int) ($execContext->currentData['created_by'] ?? $ownerId));
        $title = mb_substr(trim((string) ($params['title'] ?? ($params['value'] ?? 'Workflow Alert'))), 0, 180);
        $message = mb_substr(trim((string) ($params['message'] ?? ($params['body'] ?? $title))), 0, 500);
        $rawType = strtolower(trim((string) ($params['type'] ?? 'workflow')));
        $rawMode = strtolower(trim((string) ($params['display_mode'] ?? 'bell')));
        $rawAccess = strtolower(trim((string) ($params['view_access'] ?? 'private')));
        $targetUrl = QueueJobExecutionResult::sanitizeRelativeUrl(
            isset($params['target_url']) && is_string($params['target_url']) ? $params['target_url'] : null
        );
        $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        try {
            $repo = new SqlUserTaskQueueRepository($this->pdo, $this->tablePrefix);
            $repo->insertPrivateBellNotification([
                'title'          => $title !== '' ? $title : 'Workflow Alert',
                'type'           => in_array($rawType, self::ALLOWED_NOTIFICATION_TYPES, true) ? $rawType : 'workflow',
                'display_mode'   => in_array($rawMode, self::VALID_DISPLAY_MODES, true) ? $rawMode : 'bell',
                'pill_text'      => 'Workflow',
                'message'        => $message,
                'target_url'     => $targetUrl,
                'language_code'  => '*',
                'is_read'        => 0,
                'status'         => 'active',
                'special_access' => 1,
                'view_access'    => in_array($rawAccess, self::VALID_VIEW_ACCESS, true) ? $rawAccess : 'private',
                'owner'          => $ownerId,
                'created_by'     => $creatorId,
                'user_id'        => $ownerId,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $execContext;
    }

    private function resolveTicketId(WorkflowExecutionContext $execContext): int
    {
        if (isset($execContext->currentData['ticket_id']) && (int) $execContext->currentData['ticket_id'] > 0) {
            return (int) $execContext->currentData['ticket_id'];
        }

        return (int) ($execContext->recordId ?? 0);
    }
}
