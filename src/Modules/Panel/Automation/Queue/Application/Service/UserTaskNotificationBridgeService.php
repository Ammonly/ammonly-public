<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Domain\Event\QueueJobFinishedEvent;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlUserTaskQueueRepository;
use Exception;
use PDO;

/**
 * Emits private topbar Bell notifications (`#1050 notifications`) when user-owned background tasks finish.
 */
final class UserTaskNotificationBridgeService
{
    public const array USER_FACING_JOB_TYPES = [
        'webmail_password_change',
        'data_import',
        'bulk_action',
        'picklist_value_reassign',
        'report_generation',
        'pdf_export',
    ];

    private readonly SqlUserTaskQueueRepository $repository;

    /** @var array<int, true> Deduplicates same-process event + direct bridge notifications per job ID. */
    private array $notifiedJobIds = [];

    public function __construct(
        PDO $pdo,
        AppTier|string|null $tierOrPrefix = null,
        ?SqlUserTaskQueueRepository $repository = null,
    ) {
        if ($tierOrPrefix instanceof AppTier) {
            $rawPrefix = $tierOrPrefix->prefix();
        } elseif (is_string($tierOrPrefix) && trim($tierOrPrefix) !== '') {
            $rawPrefix = $tierOrPrefix;
        } else {
            $rawPrefix = (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        }
        $cleanPrefix = SqlIdentifierValidator::assertIdentifier($rawPrefix);
        $this->repository = $repository ?? new SqlUserTaskQueueRepository($pdo, $cleanPrefix);
    }

    public static function isUserFacingJobType(string $jobType): bool
    {
        return in_array(strtolower(trim($jobType)), self::USER_FACING_JOB_TYPES, true);
    }

    public function notifyJobFinished(QueueJobFinishedEvent $event): int
    {
        $job = $event->job;
        if (!self::isUserFacingJobType($job->jobType)) {
            return 0;
        }
        if ($job->id > 0 && isset($this->notifiedJobIds[$job->id])) {
            return 0;
        }
        if ($job->id > 0) {
            $this->notifiedJobIds[$job->id] = true;
        }

        $ownerId = $job->owner > 0 ? $job->owner : $job->createdBy;
        $title = $event->succeeded
            ? sprintf('Task completed: %s', $job->label)
            : sprintf('Task failed: %s', $job->label);

        return $this->notifyTaskOutcome(
            $ownerId,
            $title,
            $event->summary,
            $event->succeeded,
            $event->resultUrl
        );
    }

    /**
     * Inserts a private unread bell notification for the task owner when the tier notifications table exists.
     */
    public function notifyTaskOutcome(
        int $ownerUserId,
        string $title,
        string $message,
        bool $succeeded,
        ?string $targetUrl = null,
    ): int {
        if ($ownerUserId <= 0) {
            return 0;
        }

        try {
            $now = gmdate('Y-m-d H:i:s');
            $safeUrl = QueueJobExecutionResult::sanitizeRelativeUrl($targetUrl);
            $ctaLabel = $this->resolveCtaLabel($safeUrl);

            return $this->repository->insertPrivateBellNotification([
                'title'          => mb_substr(trim($title), 0, 180),
                'type'           => $succeeded ? 'success' : 'danger',
                'display_mode'   => 'bell',
                'pill_text'      => $succeeded ? 'Task Completed' : 'Task Failed',
                'message'        => mb_substr(trim($message), 0, 500),
                'cta_label'      => $ctaLabel,
                'target_url'     => $safeUrl,
                'language_code'  => '*',
                'view_access'    => 'private',
                'is_read'        => 0,
                'status'         => 'active',
                'special_access' => 1,
                'owner'          => $ownerUserId,
                'created_by'     => $ownerUserId,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]);
        } catch (Exception $e) {
            error_log('[UserTaskNotificationBridgeService] Failed to emit notification: ' . $e->getMessage());

            return 0;
        }
    }

    private function resolveCtaLabel(?string $safeUrl): ?string
    {
        if ($safeUrl === null) {
            return null;
        }

        return str_starts_with($safeUrl, '/pdf/queue/download/') ? 'Download' : 'Open';
    }
}
