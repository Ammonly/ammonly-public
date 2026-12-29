<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Support\Tickets\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Support\Contracts\Application\Service\SlaBusinessHoursCalculatorService;
use App\Modules\Workspace\Support\Tickets\Application\Service\TicketPendingTimerService;
use App\Modules\Workspace\Support\Tickets\Infrastructure\Repository\SqlTicketSlaLifecycleRepository;
use DateTimeImmutable;
use PDO;

/**
 * Background CRON Task (`ticket_pending_sla_monitor`) that evaluates expired pending timers
 * and refreshes SLA compliance statuses across active tier ticket tables resolved dynamically.
 *
 * @package App\Modules\Workspace\Support\Tickets\Application\Task
 */
final readonly class TicketPendingAndSlaMonitorTask implements CronTaskInterface
{
    public function __construct(
        private ?PDO $pdo = null,
    ) {
    }

    public function run(): string
    {
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (!$pdo instanceof PDO) {
            return 'Ticket Pending & SLA Monitor skipped: database connection unavailable.';
        }

        $repo = new SqlTicketSlaLifecycleRepository($pdo);
        $pendingService = new TicketPendingTimerService($pdo, $repo);
        $now = new DateTimeImmutable();

        $totalReminded = 0;
        $totalClosedSuccess = 0;
        $totalClosedUnsuccessful = 0;
        $totalSlaUpdated = 0;

        foreach ($this->resolveActiveTicketTables($pdo) as $prefix => $table) {
            if (SqlTableSchemaHelper::hasColumn($pdo, $table, 'pending_until')) {
                $res = $pendingService->processExpiredPendingTickets($table, $now);
                $totalReminded += count($res['reminded']);
                $totalClosedSuccess += count($res['auto_closed_success']);
                $totalClosedUnsuccessful += count($res['auto_closed_unsuccessful']);
            }
            if (SqlTableSchemaHelper::hasColumn($pdo, $table, 'resolution_due')
                && SqlTableSchemaHelper::hasColumn($pdo, $table, 'sla_status')
            ) {
                $calculator = new SlaBusinessHoursCalculatorService(null, $pdo, $prefix);
                $totalSlaUpdated += $this->refreshOpenTicketSlaStatuses(
                    $pdo,
                    $repo,
                    $prefix,
                    $table,
                    $calculator,
                    $now
                );
            }
        }

        return sprintf(
            'Ticket Monitor completed: reminded=%d, auto_closed_plus=%d, auto_closed_minus=%d, sla_updated=%d.',
            $totalReminded,
            $totalClosedSuccess,
            $totalClosedUnsuccessful,
            $totalSlaUpdated
        );
    }

    /** @return array<string, string> */
    private function resolveActiveTicketTables(PDO $pdo): array
    {
        $localTiers = \App\Core\Tier\Application\Service\LocalHostingTierResolver::resolveLocallyHostedTiers(
            $pdo,
            null,
            'mod_tickets_records'
        );
        $prefixes = array_map(static fn(AppTier $tier): string => $tier->prefix(), $localTiers);

        $tables = [];
        foreach (array_unique($prefixes) as $prefix) {
            $candidate = $prefix . 'mod_tickets_records';
            if (SqlTableSchemaHelper::getTableColumns($pdo, $candidate) !== []) {
                $tables[$prefix] = $candidate;
            }
        }

        return $tables;
    }

    private function refreshOpenTicketSlaStatuses(
        PDO $pdo,
        SqlTicketSlaLifecycleRepository $repo,
        string $prefix,
        string $table,
        SlaBusinessHoursCalculatorService $calculator,
        DateTimeImmutable $now,
    ): int {
        $semantics = new SqlPicklistSemanticsRepository($pdo, $prefix);
        $terminalStatuses = $semantics->getValuesByCategories('ticket_status', ['won', 'lost', 'cancelled']);
        $limit = RuntimeSettingResolver::getInt('tickets.sla_monitor_batch_limit', $pdo, $prefix, 2000);
        $rows = $repo->fetchOpenTicketsForSlaRefresh($table, $terminalStatuses, $limit);

        $updated = 0;
        foreach ($rows as $row) {
            $isPaused = (int) ($row['sla_is_paused'] ?? 0) === 1;
            $due = isset($row['resolution_due']) ? (string) $row['resolution_due'] : null;
            $newStatus = $calculator->evaluateSlaStatus($due, $isPaused, $now);
            if ($newStatus !== (string) ($row['sla_status'] ?? '')) {
                $repo->updateTicketSlaStatus($table, (int) $row['id'], $newStatus);
                $updated++;
            }
        }

        return $updated;
    }
}
