<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Contract\SyncTargetHandlerInterface;

/**
 * Unified Strategy Registry routing record sync events across specialized handlers and generic Engine profiles.
 *
 * Shared by `SyncApiController`, `SyncQueueProcessor`, `SyncQueueWorkerTask`, and `SyncRecordLifecycleListener`
 * so retry workers execute identically to foreground API calls.
 *
 * @package App\Core\Sync\Application\Service
 */
final class SyncHandlerRegistry implements SyncOrchestratorServiceInterface
{
    /** @var list<SyncTargetHandlerInterface> */
    private array $handlers = [];

    /**
     * @param iterable<SyncTargetHandlerInterface> $handlers
     */
    public function __construct(
        iterable $handlers = [],
        private readonly ?SyncOrchestratorServiceInterface $fallbackOrchestrator = null,
    ) {
        foreach ($handlers as $handler) {
            $this->register($handler);
        }
    }

    public function register(SyncTargetHandlerInterface $handler): void
    {
        $this->handlers[] = $handler;
    }

    public function hasSpecializedHandler(string $sourceTier, string $moduleName, string $operation = 'update'): bool
    {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($sourceTier, $moduleName, $operation)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function syncRecord(
        string $sourceTier,
        string $sourceModule,
        int $recordId,
        ?int $profileId = null,
        string $operation = 'update'
    ): array {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($sourceTier, $sourceModule, $operation)) {
                return $handler->sync($sourceTier, $sourceModule, $recordId, $profileId, $operation);
            }
        }

        if ($this->fallbackOrchestrator !== null) {
            return $this->fallbackOrchestrator->syncRecord(
                $sourceTier,
                $sourceModule,
                $recordId,
                $profileId,
                $operation
            );
        }

        return ['status' => 'skipped', 'reason' => 'No synchronization handler registered'];
    }

    /** @return array<string, mixed> */
    public function retrySync(int $auditId): array
    {
        if ($this->fallbackOrchestrator !== null) {
            return $this->fallbackOrchestrator->retrySync($auditId);
        }

        return ['status' => 'failed', 'error' => 'Sync orchestrator is unavailable for audit retry'];
    }
}
