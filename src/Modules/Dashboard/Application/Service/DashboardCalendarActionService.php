<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dashboard\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Instance\Application\Service\InstanceContextManagerInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Dashboard\Application\Service\Query\CalendarEventQueryBuilder;
use App\Modules\Dashboard\Infrastructure\Repository\SqlDashboardCalendarRepository;
use Exception;
use PDO;

/**
 * Dashboard Calendar Action Service enforcing single-tier isolation, CBAC record permissions,
 * and `#19 calendar_status` semantics (`followup_preset_json` postpone presets).
 *
 * @package App\Modules\Dashboard\Application\Service
 */
final readonly class DashboardCalendarActionService implements DashboardCalendarActionServiceInterface
{
    private const string MODULE_CALENDAR = 'calendar';
    private const string PICKLIST_CALENDAR_STATUS = 'calendar_status';

    private CalendarEventQueryBuilder $queryBuilder;
    private SqlDashboardCalendarRepository $calendarRepository;
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        private ?InstanceContextManagerInterface $instanceContextManager = null,
        private ?PDO $userPdo = null,
        ?string $tablePrefix = null,
        ?CalendarEventQueryBuilder $queryBuilder = null,
        private ?PermissionGuard $permissionGuard = null,
        ?SqlDashboardCalendarRepository $calendarRepository = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix);
        $this->queryBuilder = $queryBuilder ?? new CalendarEventQueryBuilder($this->tablePrefix);
        $this->calendarRepository = $calendarRepository
            ?? new SqlDashboardCalendarRepository($this->tablePrefix, $this->queryBuilder);
    }

    /** {@inheritdoc} */
    public function getEventDetails(int $eventId, PermissionContext $context): ?array
    {
        $access = $this->resolveAuthorizedCalendarAccess($context);
        if ($access === null) {
            return null;
        }
        [$guard, $pdo, $calTable] = $access;

        $sql = $this->queryBuilder->buildEventDetailsSql($pdo, $calTable);
        $row = $this->fetchEventRow($pdo, $sql, $eventId);
        if ($row === null || !$guard->canRecord($context, ['module_name' => self::MODULE_CALENDAR] + $row, 'read')) {
            return null;
        }

        return $row;
    }

    /** {@inheritdoc} */
    public function completeEvent(int $eventId, PermissionContext $context): bool
    {
        $completedStatus = $this->resolveStatusByCategory('won', 'completed');

        return $this->updateEventStatus($eventId, $completedStatus, $context);
    }

    /** {@inheritdoc} */
    public function cancelEvent(int $eventId, PermissionContext $context): bool
    {
        $cancelledStatus = $this->resolveStatusByCategory('cancelled', 'cancelled');

        return $this->updateEventStatus($eventId, $cancelledStatus, $context);
    }

    /** {@inheritdoc} */
    public function postponeEvent(
        int $eventId,
        string $newStartDate,
        ?string $newEndDate,
        PermissionContext $context
    ): bool {
        $access = $this->resolveAuthorizedCalendarAccess($context);
        if ($access === null) {
            return false;
        }
        [$guard, $pdo, $calTable] = $access;
        if (
            !$guard->canAction($context, 'edit', self::MODULE_CALENDAR)
            || !$guard->canAction($context, 'create', self::MODULE_CALENDAR)
        ) {
            return false;
        }

        return $this->executePostponeTransaction(
            $guard,
            $pdo,
            SqlIdentifierValidator::quote($calTable),
            $eventId,
            $newStartDate,
            $newEndDate,
            $context
        );
    }

    private function executePostponeTransaction(
        PermissionGuard $guard,
        PDO $pdo,
        string $quotedTable,
        int $eventId,
        string $newStartDate,
        ?string $newEndDate,
        PermissionContext $context
    ): bool {
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            $original = $this->calendarRepository->fetchSourceEventForPostpone($pdo, $quotedTable, $eventId);
            if (
                $original === null
                || !$guard->canRecord($context, ['module_name' => self::MODULE_CALENDAR] + $original, 'edit')
            ) {
                if ($startedTx && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                return false;
            }

            $postponedStatus = $this->resolveStatusByCategory('on_hold', 'postponed');
            $plannedStatus = $this->resolveStatusByCategory('open', 'planned');
            $updated = $this->calendarRepository->updateEventStatusById(
                $pdo,
                $quotedTable,
                $eventId,
                $postponedStatus,
                $postponedStatus
            );
            $inserted = $updated && $this->calendarRepository->insertPostponedChildEvent(
                $pdo,
                $quotedTable,
                $eventId,
                $original,
                ['start' => $newStartDate, 'end' => $newEndDate ?? $newStartDate, 'status' => $plannedStatus],
                $context
            );

            if ($startedTx && $pdo->inTransaction()) {
                $inserted ? $pdo->commit() : $pdo->rollBack();
            }

            return $inserted;
        } catch (Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[DashboardCalendarActionService] postponeEvent failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Updates status of a calendar event after verifying view, action, and record-level edit permissions.
     */
    public function updateEventStatus(int $eventId, string $status, PermissionContext $context): bool
    {
        $access = $this->resolveAuthorizedCalendarAccess($context);
        if ($access === null || !$access[0]->canAction($context, 'edit', self::MODULE_CALENDAR)) {
            return false;
        }
        [$guard, $pdo, $calTable] = $access;
        $quotedTable = SqlIdentifierValidator::quote($calTable);

        try {
            $ownershipRow = $this->calendarRepository->fetchEventOwnershipRow($pdo, $quotedTable, $eventId);
            if (
                $ownershipRow !== null
                && $guard->canRecord($context, ['module_name' => self::MODULE_CALENDAR] + $ownershipRow, 'edit')
            ) {
                return $this->calendarRepository->updateEventStatusById($pdo, $quotedTable, $eventId, $status);
            }
        } catch (Exception $e) {
            error_log('[DashboardCalendarActionService] updateEventStatus failed: ' . $e->getMessage());
        }

        return false;
    }

    /**
     * Resolves postpone preset minute offsets from `#19 calendar_status` (`followup_preset_json`).
     *
     * @return array<string, int>
     */
    public function resolvePostponePresets(): array
    {
        $semantics = new SqlPicklistSemanticsRepository($this->resolveActivePdo(), $this->tablePrefix);
        $postponedOpt = $semantics->getOptionSemantics(self::PICKLIST_CALENDAR_STATUS, 'postponed');

        return self::extractPresetOffsets($postponedOpt['followup_preset']['presets'] ?? null);
    }

    /**
     * Loads bootstrap postpone preset offsets from `config/engine/picklist_defaults.php`.
     *
     * @return array<string, int>
     */
    public static function loadDefaultPostponePresets(): array
    {
        $semantics = new SqlPicklistSemanticsRepository(null, AppTier::crm()->prefix());
        $postponedOpt = $semantics->getOptionSemantics(self::PICKLIST_CALENDAR_STATUS, 'postponed');

        return self::extractPresetOffsets($postponedOpt['followup_preset']['presets'] ?? null);
    }

    private function resolveStatusByCategory(string $category, string $fallback): string
    {
        $semantics = new SqlPicklistSemanticsRepository($this->resolveActivePdo(), $this->tablePrefix);
        $values = $semantics->getValuesByCategories(self::PICKLIST_CALENDAR_STATUS, [$category]);

        return $values[0] ?? $fallback;
    }

    /** @return array<string, int> */
    private static function extractPresetOffsets(mixed $rawPresets): array
    {
        if (!is_array($rawPresets)) {
            return [];
        }
        $map = [];
        foreach ($rawPresets as $key => $cfg) {
            if (is_array($cfg) && isset($cfg['offset_minutes']) && is_numeric($cfg['offset_minutes'])) {
                $map[(string) $key] = (int) $cfg['offset_minutes'];
            } elseif (is_numeric($cfg)) {
                $map[(string) $key] = (int) $cfg;
            }
        }

        return $map;
    }

    /** @return array{0: PermissionGuard, 1: PDO, 2: string}|null */
    private function resolveAuthorizedCalendarAccess(PermissionContext $context): ?array
    {
        if ($this->permissionGuard === null || !$this->permissionGuard->canView($context, self::MODULE_CALENDAR)) {
            return null;
        }
        $pdo = $this->resolveActivePdo();
        $calTable = $this->queryBuilder->resolveTableName($pdo, 'mod_calendar_records');

        return $calTable !== null ? [$this->permissionGuard, $pdo, $calTable] : null;
    }

    /** @return array<string, mixed>|null */
    private function fetchEventRow(PDO $pdo, string $sql, int $eventId): ?array
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->bindValue(':id', $eventId, PDO::PARAM_INT);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $row['process_name'] = trim((string) ($row['process_name'] ?? ''));
            $row['subprocess_name'] = trim((string) ($row['subprocess_name'] ?? ''));
            $row['attendees_parsed'] = $this->parseEventAttendees($row['attendees'] ?? null);

            return $row;
        } catch (Exception $e) {
            error_log('[DashboardCalendarActionService] fetchEventRow failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<int|string, mixed>|null */
    private function parseEventAttendees(mixed $attendees): ?array
    {
        if (is_string($attendees) && $attendees !== '') {
            $decoded = json_decode($attendees, true);

            return is_array($decoded) ? $decoded : null;
        }

        return is_array($attendees) ? $attendees : null;
    }

    private function resolveActivePdo(): PDO
    {
        if (
            $this->instanceContextManager !== null
            && $this->instanceContextManager->isRemote()
            && $this->userPdo !== null
        ) {
            return $this->userPdo;
        }

        return $this->pdo;
    }
}
