<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Modules\Workspace\Support\Tickets\Infrastructure\Repository\SqlTicketSlaLifecycleRepository;
use DateTimeImmutable;
use PDO;

/**
 * Evaluates and processes tickets in pending states with a wakeup timer (`pending_until`)
 * resolved from `#19 Picklists` (`is_pending_timer`, `expired_target_status`, `expired_resolution_code`,
 * and `wakeup_target_status` metadata) and `#8 Settings` (`helpdesk.sla_monitor_batch_limit`).
 *
 * @package App\Modules\Workspace\Support\Tickets\Application\Service
 */
final readonly class TicketPendingTimerService
{
    private const string PICKLIST_STATUS = 'ticket_status';
    private const string PICKLIST_PENDING_ACTION = 'ticket_pending_action';
    private const array UNSUCCESSFUL_CATEGORIES = ['lost', 'cancelled'];

    private SqlTicketSlaLifecycleRepository $repository;

    public function __construct(
        private PDO $pdo,
        ?SqlTicketSlaLifecycleRepository $repository = null,
    ) {
        $this->repository = $repository ?? new SqlTicketSlaLifecycleRepository($this->pdo);
    }

    /**
     * Processes all expired pending tickets in the given physical table.
     *
     * @return array{
     *     reminded: array<int, int>,
     *     auto_closed_success: array<int, int>,
     *     auto_closed_unsuccessful: array<int, int>
     * }
     */
    public function processExpiredPendingTickets(
        ?string $tableName = null,
        ?DateTimeImmutable $now = null,
    ): array {
        $resolvedTable = $tableName ?? AppTier::workspace()->moduleTable('tickets');
        if (!preg_match('/^\w+$/', $resolvedTable)) {
            return ['reminded' => [], 'auto_closed_success' => [], 'auto_closed_unsuccessful' => []];
        }

        $prefix = TierRegistry::extractTablePrefix($resolvedTable) ?? AppTier::workspace()->prefix();
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $prefix);
        $pendingStatuses = $semantics->getValuesByMetaFlag(self::PICKLIST_STATUS, 'is_pending_timer', true);
        $batchLimit = RuntimeSettingResolver::getInt('tickets.sla_monitor_batch_limit', $this->pdo, $prefix, 2000);

        $current = $now ?? new DateTimeImmutable();
        $nowStr = $current->format('Y-m-d H:i:s');
        $rows = $this->repository->fetchExpiredPendingTickets($resolvedTable, $nowStr, $pendingStatuses, $batchLimit);

        $reminded = [];
        $closedSuccess = [];
        $closedUnsuccessful = [];

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $status = (string) ($row[self::PICKLIST_STATUS] ?? '');
            $action = (string) ($row['pending_auto_action'] ?? '');
            [$targetStatus, $resolutionCode, $wakeupStatus] = $this->resolveExpirationTransition(
                $semantics,
                $status,
                $action
            );

            if ($targetStatus !== '') {
                $this->repository->closeExpiredPendingTicket(
                    $resolvedTable,
                    $id,
                    $resolutionCode,
                    $nowStr,
                    $targetStatus
                );
                if ($this->isUnsuccessfulOutcome($semantics, $targetStatus, $resolutionCode)) {
                    $closedUnsuccessful[] = $id;
                } else {
                    $closedSuccess[] = $id;
                }
            } else {
                $this->repository->wakeExpiredPendingTicket($resolvedTable, $id, $nowStr, $wakeupStatus);
                $reminded[] = $id;
            }
        }

        return [
            'reminded'                 => $reminded,
            'auto_closed_success'      => $closedSuccess,
            'auto_closed_unsuccessful' => $closedUnsuccessful,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function resolveExpirationTransition(
        SqlPicklistSemanticsRepository $semantics,
        string $status,
        string $action,
    ): array {
        $targetStatus = $semantics->getMetaString(self::PICKLIST_STATUS, $status, 'expired_target_status');
        $resolutionCode = $semantics->getMetaString(self::PICKLIST_STATUS, $status, 'expired_resolution_code');
        $wakeupStatus = $semantics->getMetaString(self::PICKLIST_STATUS, $status, 'wakeup_target_status');

        if ($targetStatus === '' && $action !== '') {
            $targetStatus = $semantics->getMetaString(self::PICKLIST_PENDING_ACTION, $action, 'expired_target_status');
            $resolutionCode = $semantics->getMetaString(
                self::PICKLIST_PENDING_ACTION,
                $action,
                'expired_resolution_code'
            );
            $wakeupStatus = $wakeupStatus !== ''
                ? $wakeupStatus
                : $semantics->getMetaString(self::PICKLIST_PENDING_ACTION, $action, 'wakeup_target_status');
        }

        if ($wakeupStatus === '') {
            $openStatuses = $semantics->getValuesByCategories(self::PICKLIST_STATUS, ['open']);
            $wakeupStatus = $openStatuses[1] ?? ($openStatuses[0] ?? 'verification');
        }

        return [$targetStatus, $resolutionCode, $wakeupStatus];
    }

    private function isUnsuccessfulOutcome(
        SqlPicklistSemanticsRepository $semantics,
        string $targetStatus,
        string $resolutionCode,
    ): bool {
        $targetMeta = $semantics->getOptionSemantics(self::PICKLIST_STATUS, $targetStatus);
        $category = strtolower((string) ($targetMeta['stage_category'] ?? ''));
        if (in_array($category, self::UNSUCCESSFUL_CATEGORIES, true)) {
            return true;
        }
        $resMeta = $semantics->getOptionSemantics('resolution_code', $resolutionCode);

        return in_array(strtolower((string) ($resMeta['stage_category'] ?? '')), self::UNSUCCESSFUL_CATEGORIES, true);
    }
}
