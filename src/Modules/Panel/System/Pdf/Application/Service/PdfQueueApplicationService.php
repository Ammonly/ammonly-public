<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Queue\Domain\Repository\QueueRepositoryInterface;
use App\Modules\Panel\System\Pdf\Application\Handler\PdfBatchExportJobHandler;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfQueueRepositoryInterface;

/**
 * Application service for asynchronous batch PDF generation jobs.
 *
 * Persists batch archive metadata in `PdfQueueRepositoryInterface` and dispatches
 * execution through the unified background task queue (`#20 automation_queue`) when available.
 */
final readonly class PdfQueueApplicationService
{
    public function __construct(
        private PdfQueueRepositoryInterface $queueRepository,
        private ?QueueRepositoryInterface $taskQueueRepository = null,
    ) {
    }

    /**
     * Enqueues an already authorized batch PDF generation job and returns its PDF batch queue ID.
     *
     * @param list<int> $recordIds
     */
    public function enqueueBatch(
        int $templateId,
        string $module,
        array $recordIds,
        int $createdBy,
        int $actorTierId,
    ): int {
        $totalCount = count($recordIds);
        $pdfQueueId = $this->queueRepository->enqueue(
            $templateId,
            $module,
            $recordIds,
            $totalCount,
            $createdBy,
            $actorTierId
        );

        if ($pdfQueueId > 0 && $this->taskQueueRepository !== null) {
            $actorId = max(1, $createdBy);
            $this->taskQueueRepository->enqueue(
                PdfBatchExportJobHandler::JOB_TYPE,
                sprintf('PDF export %s (%d records)', $module, $totalCount),
                [
                    'pdf_queue_id'  => $pdfQueueId,
                    'template_id'   => $templateId,
                    'module_name'   => $module,
                    'record_ids'    => $recordIds,
                    'user_id'       => $actorId,
                    'actor_tier_id' => max(1, $actorTierId),
                ],
                $actorId,
                $actorId
            );
        }

        return $pdfQueueId;
    }

    /** @return array<string, mixed>|null */
    public function findJob(int $queueId): ?array
    {
        return $this->queueRepository->findById($queueId);
    }

    /** @return array<string, mixed>|null */
    public function findJobByDownloadHash(string $downloadHash): ?array
    {
        return $this->queueRepository->findByDownloadHash($downloadHash);
    }
}
