<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Calendar\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Calendar\Infrastructure\Repository\SqlCalendarStatusSupervisorRepository;
use DateTimeImmutable;
use DateTimeInterface;
use PDO;

/**
 * Calendar Event Status Lifecycle Supervisor Background Task.
 *
 * Delegates all SQL queries to `SqlCalendarStatusSupervisorRepository`, dynamically resolving
 * open, in-progress, overdue, and terminal statuses via `#19 SqlPicklistSemanticsRepository`
 * and honoring `#65` scheduled workflow configuration for `calendar`.
 *
 * @package App\Modules\Workspace\Desk\Calendar\Application\Task
 */
final readonly class CalendarStatusSupervisorTask implements CronTaskInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        private ?DateTimeInterface $referenceTime = null,
        private ?SqlCalendarStatusSupervisorRepository $repository = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    /**
     * {@inheritdoc}
     */
    public function run(): string
    {
        $repo = $this->resolveRepository();
        $tableName = $this->tablePrefix . 'mod_calendar_records';
        if ($repo === null || !$repo->tableExists($tableName)) {
            return $repo === null
                ? 'Calendar status supervision skipped: No database connection available.'
                : sprintf('Calendar status supervision skipped: Table "%s" does not exist in this tier.', $tableName);
        }

        $lifecycle = $repo->resolveLifecycleConfig($this->tablePrefix);
        if (!$lifecycle['enabled']) {
            return 'Calendar status supervision skipped: Calendar scheduled workflow is inactive.';
        }

        $nowStr = ($this->referenceTime ?? new DateTimeImmutable())->format('Y-m-d H:i:s');
        $inProgressCount = $repo->transitionToInProgress(
            $tableName,
            $lifecycle['status_field'],
            $nowStr,
            $lifecycle['planned_statuses'],
            $lifecycle['in_progress_status']
        );
        $overdueCount = $repo->transitionToOverdue(
            $tableName,
            $lifecycle['status_field'],
            $nowStr,
            $lifecycle['open_non_overdue_statuses'],
            $lifecycle['overdue_status']
        );

        return sprintf(
            'Calendar status supervision completed: %d transitioned to %s, %d to %s.',
            $inProgressCount,
            $lifecycle['in_progress_status'],
            $overdueCount,
            $lifecycle['overdue_status']
        );
    }

    private function resolveRepository(): ?SqlCalendarStatusSupervisorRepository
    {
        if ($this->repository !== null) {
            return $this->repository;
        }
        $pdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();

        return $pdo instanceof PDO ? new SqlCalendarStatusSupervisorRepository($pdo) : null;
    }
}
