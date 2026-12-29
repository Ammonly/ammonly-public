<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionMode;
use App\Modules\Panel\Automation\Workflows\Domain\Repository\WorkflowRepositoryInterface;
use DomainException;
use Exception;

/**
 * Drains DMZ webhook and email-click events buffered by `public/w/gate.php` (`storage/runtime/ingest/event_*.json`)
 * into `WorkflowDagEngine` and purges expired anti-replay `consumed_*.lock` markers.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service
 */
final readonly class GatekeeperIngestDrainService
{
    public const int DEFAULT_BATCH_LIMIT = 200;
    public const int DEFAULT_LOCK_RETENTION_SECONDS = 604800; // 7 days

    public function __construct(
        private ?WorkflowDagEngine $workflowEngine = null,
        private ?string $ingestDir = null,
        private ?WorkflowRepositoryInterface $workflowRepo = null,
    ) {
    }

    /**
     * Processes buffered `event_*.json` files and removes expired `consumed_*.lock` markers.
     *
     * @return array{processed: int, failed: int, locks_purged: int}
     */
    public function drainAndCleanup(
        int $batchLimit = self::DEFAULT_BATCH_LIMIT,
        int $lockRetentionSeconds = self::DEFAULT_LOCK_RETENTION_SECONDS,
        ?int $now = null,
    ): array {
        $dir = $this->resolveIngestDir();
        if (!is_dir($dir)) {
            return ['processed' => 0, 'failed' => 0, 'locks_purged' => 0];
        }

        $processed = 0;
        $failed = 0;
        $eventFiles = glob($dir . '/event_*.json') ?: [];
        sort($eventFiles, SORT_STRING);
        $batch = array_slice($eventFiles, 0, max(1, $batchLimit));

        foreach ($batch as $filePath) {
            if ($this->processEventFile($dir, $filePath)) {
                ++$processed;
            } else {
                ++$failed;
            }
        }

        $locksPurged = $this->purgeExpiredReplayLocks($dir, max(60, $lockRetentionSeconds), $now ?? time());

        return [
            'processed'    => $processed,
            'failed'       => $failed,
            'locks_purged' => $locksPurged,
        ];
    }

    private function processEventFile(string $dir, string $filePath): bool
    {
        $safePath = SafeStoragePathResolver::resolve($dir, basename($filePath));
        $payload = $safePath !== null ? $this->readEventPayload($safePath) : null;
        if ($safePath === null || $payload === null) {
            return false;
        }

        try {
            $this->dispatchWorkflowIfTargeted($payload);
            $this->safeUnlink($safePath);

            return true;
        } catch (Exception $e) {
            error_log('[GatekeeperIngestDrainService] workflow dispatch failed: ' . $e->getMessage());
            $this->quarantineFailedEvent($dir, $safePath);

            return false;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readEventPayload(string $safePath): ?array
    {
        if (!is_file($safePath) || !is_readable($safePath)) {
            return null;
        }
        $raw = file_get_contents($safePath);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded) || !is_array($decoded['payload'] ?? null)) {
            $this->safeUnlink($safePath);

            return null;
        }

        return $decoded['payload'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function dispatchWorkflowIfTargeted(array $payload): void
    {
        $workflowId = isset($payload['wid']) && is_numeric($payload['wid']) ? (int) $payload['wid'] : 0;
        if ($workflowId <= 0 || $this->workflowEngine === null || $this->workflowRepo === null) {
            return;
        }
        $workflow = $this->workflowRepo->findById($workflowId);
        if (
            $workflow === null
            || !$workflow->isActive
            || $workflow->specialAccess !== 1
            || $workflow->executionMode === WorkflowExecutionMode::Disabled->value
            || $workflow->triggerType !== 'external_hook'
        ) {
            return;
        }
        $recordId = isset($payload['rid']) && is_numeric($payload['rid']) && (int) $payload['rid'] > 0
            ? (int) $payload['rid']
            : null;
        $hookCtx = new PermissionContext(0, '127.0.0.1', false, true);
        $result = $this->workflowEngine->executeExternalHook($workflow, $recordId, $payload, $hookCtx);
        if (in_array($result['status'], ['failed', 'blocked_by_guard'], true)) {
            $fallback = sprintf('External hook workflow #%d failed with status %s.', $workflowId, $result['status']);
            $errText = is_string($result['error'] ?? null) && trim($result['error']) !== ''
                ? $result['error']
                : $fallback;
            throw new DomainException($errText);
        }
    }

    private function purgeExpiredReplayLocks(string $dir, int $retentionSeconds, int $now): int
    {
        $purged = 0;
        $lockFiles = glob($dir . '/consumed_*.lock') ?: [];
        foreach ($lockFiles as $lockPath) {
            $safeLock = SafeStoragePathResolver::resolve($dir, basename($lockPath));
            if ($safeLock === null || !is_readable($safeLock)) {
                continue;
            }
            $raw = file_get_contents($safeLock);
            $rawTs = is_string($raw) ? trim($raw) : '';
            $mtime = filemtime($safeLock);
            $fallbackTs = $mtime !== false ? $mtime : 0;
            $createdAt = ctype_digit($rawTs) ? (int) $rawTs : $fallbackTs;
            if ($createdAt > 0 && ($now - $createdAt) > $retentionSeconds && $this->safeUnlink($safeLock)) {
                ++$purged;
            }
        }

        return $purged;
    }

    private function quarantineFailedEvent(string $dir, string $safePath): void
    {
        $failedDir = $dir . DIRECTORY_SEPARATOR . 'failed';
        if (!is_dir($failedDir)) {
            mkdir($failedDir, 0750, true);
        }
        $target = SafeStoragePathResolver::resolveWritable($failedDir, basename($safePath));
        if ($target !== null && is_file($safePath) && rename($safePath, $target)) {
            return;
        }
        $this->safeUnlink($safePath);
    }

    private function safeUnlink(string $safePath): bool
    {
        return is_file($safePath) && !is_link($safePath) && unlink($safePath);
    }

    private function resolveIngestDir(): string
    {
        if ($this->ingestDir !== null && trim($this->ingestDir) !== '') {
            return rtrim(trim($this->ingestDir), '/\\');
        }

        $envDir = trim((string) (getenv('AMMONLY_GATE_INGEST_DIR') ?: ($_ENV['AMMONLY_GATE_INGEST_DIR'] ?? '')));
        if ($envDir !== '') {
            return rtrim($envDir, '/\\');
        }

        return dirname(__DIR__, 7) . '/storage/runtime/ingest';
    }
}
