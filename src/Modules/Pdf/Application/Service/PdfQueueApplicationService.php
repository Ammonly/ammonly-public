<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Pdf\Domain\Repository\PdfQueueRepositoryInterface;

/**
 * Application service for asynchronous batch PDF generation jobs (enqueue, status and archive lookup).
 */
final readonly class PdfQueueApplicationService
{
    public function __construct(private PdfQueueRepositoryInterface $queueRepository)
    {
    }

    /**
     * Enqueues an already authorized batch PDF generation job and returns its queue ID.
     *
     * @param list<int> $recordIds
     */
    public function enqueueBatch(
        int $templateId,
        string $module,
        array $recordIds,
        int $createdBy,
        int $actorTierId
    ): int {
        return $this->queueRepository->enqueue(
            $templateId,
            $module,
            $recordIds,
            count($recordIds),
            $createdBy,
            $actorTierId
        );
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
