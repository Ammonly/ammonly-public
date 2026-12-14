<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Dav\Application\Task;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Dav\Application\Service\DavAccountResolver;
use App\Modules\Dav\Application\Service\DavCalendarSyncService;
use App\Modules\Dav\Application\Service\DavContactSyncService;
use App\Modules\Dav\Application\Service\DavQueueDispatcher;
use Exception;
use PDO;

/**
 * Background DAV Push Queue Worker CRON Task.
 *
 * Implements CronTaskInterface to process asynchronous CalDAV & CardDAV push jobs.
 *
 * @package App\Modules\Dav\Application\Task
 */
final readonly class ProcessDavQueueTask extends AbstractDavTask
{
    /**
     * ProcessDavQueueTask constructor.
     *
     * @param PDO|null $pdo Optional PDO database connection instance.
     * @param DavCalendarSyncService|null $calendarSync Calendar synchronization service.
     * @param DavContactSyncService|null $contactSync Contact synchronization service.
     * @param DavAccountResolver|null $accountResolver Account resolver service.
     * @param string|null $tablePrefix Table prefix (resolves dynamically if null).
     * @param int $maxJobsPerRun Batch size per cron execution.
     */
    public function __construct(
        ?PDO $pdo = null,
        ?DavCalendarSyncService $calendarSync = null,
        ?DavContactSyncService $contactSync = null,
        ?DavAccountResolver $accountResolver = null,
        ?string $tablePrefix = null,
        private int $maxJobsPerRun = 25
    ) {
        parent::__construct($pdo, $calendarSync, $contactSync, $accountResolver, $tablePrefix);
    }

    /**
     * {@inheritdoc}
     */
    public function run(): string
    {
        $tier = AppTier::tryFromPrefix($this->tablePrefix);
        if ($tier !== null && !$tier->hasCapability('dav')) {
            return 'DAV push queue worker skipped: Module is only active for the CRM tier.';
        }

        $pdo = $this->resolvePdo();
        $calendarSync = $this->resolveCalendarSync($pdo);
        $contactSync = $this->resolveContactSync($pdo);
        $accountResolver = $this->resolveAccountResolver($pdo);

        $jobs = $this->fetchPendingJobs($pdo);
        if (empty($jobs)) {
            return 'DAV push queue worker: No pending jobs.';
        }

        $successCount = 0;
        $failCount = 0;

        foreach ($jobs as $job) {
            $jobId = (int) $job['id'];
            $jobType = (string) $job['job_type'];
            $payload = json_decode((string) $job['payload'], true) ?: [];

            if (!$this->markJobRunning($pdo, $jobId)) {
                continue;
            }

            try {
                $this->executeJob($jobType, $payload, $accountResolver, $calendarSync, $contactSync);
                $this->markJobCompleted($pdo, $jobId);
                $successCount++;
            } catch (Exception $e) {
                $attempts = (int) $job['attempts'];
                $maxAttempts = (int) $job['max_attempts'];
                $this->markJobFailed($pdo, $jobId, $attempts, $maxAttempts, $e->getMessage());
                $failCount++;
            }
        }

        return sprintf(
            'DAV push queue worker completed %d jobs (%d succeeded, %d failed).',
            count($jobs),
            $successCount,
            $failCount
        );
    }

    /**
     * Executes a single queue job payload.
     *
     * @param string $jobType Type identifier of the job.
     * @param array<string, mixed> $payload Job payload array.
     * @param DavAccountResolver $accountResolver User account resolver.
     * @param DavCalendarSyncService $calendarSync Calendar service.
     * @param DavContactSyncService $contactSync Contact service.
     * @return void
     */
    private function executeJob(
        string $jobType,
        array $payload,
        DavAccountResolver $accountResolver,
        DavCalendarSyncService $calendarSync,
        DavContactSyncService $contactSync
    ): void {
        $userId = (int) ($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            return;
        }
        $account = $accountResolver->resolveByUserId($userId);

        if ($account === null) {
            // User does not have a DAV mailbox configured, mark completed as no-op.
            return;
        }

        $entityId = (int) ($payload['entity_id'] ?? 0);
        $action = (string) ($payload['action'] ?? 'update');
        $snapshot = is_array($payload['snapshot'] ?? null) ? $payload['snapshot'] : [];

        if ($jobType === DavQueueDispatcher::JOB_CALENDAR_PUSH) {
            $calendarSync->pushEvent($entityId, $action, $account, $snapshot);
        } elseif ($jobType === DavQueueDispatcher::JOB_CONTACT_PUSH) {
            $contactSync->pushContact($entityId, $action, $account, $snapshot);
        }
    }

    /**
     * Fetches pending DAV jobs from database.
     *
     * @param PDO $pdo PDO connection.
     * @return array<int, array<string, mixed>> List of pending job records.
     */
    private function fetchPendingJobs(PDO $pdo): array
    {
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $sql = sprintf(
            'SELECT `id`, `job_type`, `payload`, `attempts`, `max_attempts` FROM %s '
            . 'WHERE `job_type` IN (:cal_push, :con_push) AND `status` = \'pending\' '
            . 'ORDER BY `id` ASC LIMIT %d',
            $table,
            $this->maxJobsPerRun
        );

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':cal_push' => DavQueueDispatcher::JOB_CALENDAR_PUSH,
            ':con_push' => DavQueueDispatcher::JOB_CONTACT_PUSH,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Atomically claims a pending job as running.
     */
    private function markJobRunning(PDO $pdo, int $jobId): bool
    {
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $sql = sprintf(
            'UPDATE %s SET `status` = \'running\', `started_at` = CURRENT_TIMESTAMP, '
            . '`heartbeat_at` = CURRENT_TIMESTAMP WHERE `id` = :id AND `status` = \'pending\'',
            $table
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $jobId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Marks job status as completed.
     *
     * @param PDO $pdo PDO connection.
     * @param int $jobId Job ID.
     * @return void
     */
    private function markJobCompleted(PDO $pdo, int $jobId): void
    {
        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $sql = sprintf(
            'UPDATE %s SET `status` = \'completed\', `progress_percent` = 100, `processed_items` = 1, '
            . '`completed_at` = CURRENT_TIMESTAMP WHERE `id` = :id',
            $table
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $jobId]);
    }

    /**
     * Marks job status as failed or increments attempts.
     *
     * @param PDO $pdo PDO connection.
     * @param int $jobId Job ID.
     * @param int $currentAttempts Current attempt count.
     * @param int $maxAttempts Maximum allowed attempts.
     * @param string $errorMessage Encountered error text.
     * @return void
     */
    private function markJobFailed(
        PDO $pdo,
        int $jobId,
        int $currentAttempts,
        int $maxAttempts,
        string $errorMessage
    ): void {
        $nextAttempts = $currentAttempts + 1;
        $status = ($nextAttempts >= $maxAttempts) ? 'failed' : 'pending';
        $failedAtClause = ($status === 'failed') ? '`failed_at` = CURRENT_TIMESTAMP,' : '';

        $table = \App\Core\Database\Security\SqlIdentifierValidator::quote($this->tablePrefix . 'mod_queue_records');
        $sql = sprintf(
            'UPDATE %s SET `status` = :status, `attempts` = :attempts, %s `error_message` = :err WHERE `id` = :id',
            $table,
            $failedAtClause
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':status' => $status,
            ':attempts' => $nextAttempts,
            ':err' => substr($errorMessage, 0, 1000),
            ':id' => $jobId,
        ]);
    }
}
