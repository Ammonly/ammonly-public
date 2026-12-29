<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Cron\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Application\Contract\CronActivityQueryServiceInterface;
use App\Core\Cron\Application\Dto\CronLogExecutionDto;
use App\Core\Cron\Application\Dto\CronUnlockDto;
use App\Core\Cron\Application\Dto\CronUnlockTimeoutDto;
use App\Core\Cron\Domain\Repository\CronRepositoryInterface;
use App\Core\Cron\Infrastructure\Repository\SqlCronRepository;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;

/**
 * Application orchestration service for CRON REST API task listing, locking, logging, cleanup, and telemetry.
 */
final readonly class CronExecutionApiService
{
    public function __construct(
        private CronRepositoryInterface $repository,
        private CronActivityQueryServiceInterface $activityQueryService,
    ) {
    }

    public static function fromSource(
        object $source,
        ?string $tablePrefix = null,
        ?CronActivityQueryServiceInterface $activityQueryService = null,
    ): self {
        if ($source instanceof self) {
            return $source;
        }
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $cleanPrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');

        if ($source instanceof PDO) {
            $repo = new SqlCronRepository($source, $cleanPrefix);
            $activity = $activityQueryService ?? new CronActivityQueryService($source, $cleanPrefix);

            return new self($repo, $activity);
        }
        if ($source instanceof CronRepositoryInterface) {
            $activity = $activityQueryService ?? new CronActivityQueryService(null, $cleanPrefix);

            return new self($source, $activity);
        }

        throw new InvalidArgumentException('Expected CronRepositoryInterface, PDO, or CronExecutionApiService.');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActiveTasks(): array
    {
        return $this->repository->listActiveTasks();
    }

    public function lockTask(int $jobId): bool
    {
        return $this->repository->lockTask($jobId);
    }

    public function unlockTask(int $jobId, CronUnlockDto $dto): bool
    {
        return $this->repository->unlockTask($jobId, $dto->status, $dto->durationMs, $dto->nextRunAt);
    }

    public function logExecution(CronLogExecutionDto $dto): bool
    {
        return $this->repository->logExecution(
            $dto->jobId,
            $dto->status,
            $dto->durationMs,
            $dto->memoryPeakBytes,
            $dto->outputLog,
            $dto->errorMessage
        );
    }

    public function unlockTimedOutTask(int $jobId, CronUnlockTimeoutDto $dto): bool
    {
        return CronTimeoutHandler::unlockViaRepository(
            $this->repository,
            $jobId,
            $dto->elapsed,
            $dto->timeoutSeconds
        );
    }

    public function cleanupExpiredSessions(int $lifetimeSeconds): int
    {
        return $this->repository->cleanupExpiredSessions($lifetimeSeconds);
    }

    public function cleanupLogs(int $retentionDays): int
    {
        return $this->repository->cleanupLogs($retentionDays);
    }

    /**
     * @return array<string, mixed>
     */
    public function getActivityPayload(int $jobId, string $range, string $chartType): array
    {
        return $this->activityQueryService->getActivityPayload($jobId, $range, $chartType);
    }
}
