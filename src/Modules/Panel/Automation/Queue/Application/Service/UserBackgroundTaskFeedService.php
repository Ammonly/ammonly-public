<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Queue\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Queue\Domain\Model\QueueJobExecutionResult;
use App\Modules\Panel\Automation\Queue\Infrastructure\Repository\SqlUserTaskQueueRepository;
use Exception;
use PDO;

/**
 * User-Scoped Background Task Queue Feed Service (`#20 automation_queue`).
 *
 * Exposes safe, non-secret task progress (`pending`, `running`, `queued_control_plane`,
 * `completed`, `failed`) and sanitized `result_url` actions strictly scoped to the authenticated user.
 */
final readonly class UserBackgroundTaskFeedService
{
    public const string STATUS_QUEUED_CONTROL_PLANE = 'queued_control_plane';

    private const array ACTIVE_STATUSES = [
        'pending',
        'running',
        'processing',
        self::STATUS_QUEUED_CONTROL_PLANE,
    ];

    private SqlUserTaskQueueRepository $repository;

    public function __construct(
        ?PDO $pdo = null,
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

    public function countActiveTasksForUser(int $userId): int
    {
        try {
            return $this->repository->countActiveTasksForUser($userId);
        } catch (Exception $e) {
            error_log('[UserBackgroundTaskFeedService] Failed counting active tasks: ' . $e->getMessage());

            return 0;
        }
    }

    /**
     * Lists recent user-owned background tasks ordered with active jobs first, never exposing raw `payload`.
     *
     * @return list<array<string, mixed>>
     */
    public function getRecentTasksForUser(int $userId, int $limit = 20): array
    {
        try {
            $rows = $this->repository->fetchRecentTasksForUser($userId, $limit);
            $items = [];
            foreach ($rows as $row) {
                $jobType = (string) ($row['job_type'] ?? '');
                if (in_array($jobType, SqlUserTaskQueueRepository::EXCLUDED_INTERNAL_JOB_TYPES, true)) {
                    continue;
                }
                $items[] = $this->formatTaskItem($row);
            }

            return $items;
        } catch (Exception $e) {
            error_log('[UserBackgroundTaskFeedService] Failed loading user tasks: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatTaskItem(array $row): array
    {
        $status = strtolower(trim((string) ($row['status'] ?? 'pending')));
        $jobType = strtolower(trim((string) ($row['job_type'] ?? 'task')));
        $progress = max(0, min(100, (int) ($row['progress_percent'] ?? 0)));
        if ($status === 'completed') {
            $progress = 100;
        }
        $rawResultUrl = isset($row['result_url']) && is_string($row['result_url']) ? $row['result_url'] : null;
        $resultUrl = QueueJobExecutionResult::sanitizeRelativeUrl($rawResultUrl);

        return [
            'id'               => (int) ($row['id'] ?? 0),
            'job_type'         => $jobType,
            'label'            => (string) ($row['label'] ?? ''),
            'status'           => $status,
            'is_active'        => in_array($status, self::ACTIVE_STATUSES, true),
            'progress_percent' => $progress,
            'processed_items'  => (int) ($row['processed_items'] ?? 0),
            'total_items'      => (int) ($row['total_items'] ?? 0),
            'error_message'    => isset($row['error_message']) && (string) $row['error_message'] !== ''
                ? mb_substr((string) $row['error_message'], 0, 240)
                : null,
            'result_url'       => $resultUrl,
            'is_download'      => $resultUrl !== null && str_starts_with($resultUrl, '/pdf/queue/download/'),
            'icon_class'       => $this->resolveJobIcon($jobType),
            'badge_color'      => $this->resolveStatusColor($status),
            'created_at'       => (string) ($row['created_at'] ?? ''),
            'completed_at'     => $row['completed_at'] ?? null,
            'failed_at'        => $row['failed_at'] ?? null,
        ];
    }

    private function resolveJobIcon(string $jobType): string
    {
        return match ($jobType) {
            'webmail_password_change' => 'bi-key-fill',
            'data_import'             => 'bi-file-earmark-arrow-up',
            'report_generation'       => 'bi-file-earmark-bar-graph',
            'pdf_export'              => 'bi-file-earmark-pdf',
            'bulk_action'             => 'bi-lightning-charge',
            'picklist_value_reassign' => 'bi-arrow-repeat',
            default                   => 'bi-gear-wide-connected',
        };
    }

    private function resolveStatusColor(string $status): string
    {
        return match ($status) {
            'completed'             => 'success',
            'running', 'processing' => 'primary',
            'failed'                => 'danger',
            'cancelled'             => 'secondary',
            default                 => 'warning',
        };
    }
}
