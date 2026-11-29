<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;

/**
 * Manages an atomic maintenance mode lock file with non-blocking flock() and TTL expiration.
 *
 * Prevents concurrent platform updates via a persistent exclusive non-blocking kernel mutex
 * while exposing readable JSON metadata for HTTP maintenance middleware.
 *
 * @package App\Core\Updater\Service
 */
final class MaintenanceModeLockService
{
    private readonly string $lockFilePath;
    private readonly string $mutexFilePath;

    /** @var resource|null */
    private mixed $lockHandle = null;

    private string $heldTargetVersion = 'unknown';
    private int $heldAcquiredAt = 0;

    /**
     * MaintenanceModeLockService constructor.
     *
     * @param string $projectRoot Application root directory.
     * @param int $defaultTtlSeconds Default lock time-to-live in seconds before auto-expiry.
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly int $defaultTtlSeconds = 120,
    ) {
        $base = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/storage/updates';
        $this->lockFilePath = $base . '/maintenance.lock';
        $this->mutexFilePath = $base . '/maintenance.lock.mutex';
    }

    public function __destruct()
    {
        $this->releaseMutexHandle();
    }

    /**
     * Acquires an exclusive non-blocking maintenance lock for the target version.
     *
     * @param string $targetVersion Target version being installed.
     * @param int|null $ttlSeconds Optional custom TTL in seconds.
     * @param int|null $nowTimestamp Optional current UNIX timestamp for deterministic testing.
     * @throws UpdaterException If another update already holds the lock or lock cannot be written.
     */
    public function acquire(string $targetVersion, ?int $ttlSeconds = null, ?int $nowTimestamp = null): void
    {
        if ($this->lockHandle !== null) {
            throw new UpdaterException('Maintenance lock is already held by the current update process.');
        }

        AtomicFileWriter::ensureSafeDirectory(dirname($this->lockFilePath), 0700);
        if (is_link($this->lockFilePath) || is_link($this->mutexFilePath)) {
            throw new UpdaterException('Refusing to acquire maintenance lock over symlinked lock file.');
        }

        $handle = $this->openPersistentMutexHandle();
        $wouldBlock = 0;
        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);
            throw new UpdaterException('Concurrent update rejected: maintenance lock is already active.');
        }

        $this->lockHandle = $handle;
        $now = $nowTimestamp ?? time();
        $this->heldTargetVersion = $targetVersion;
        $this->heldAcquiredAt = $now;
        $ttl = max(5, $ttlSeconds ?? $this->defaultTtlSeconds);
        $payload = [
            'target_version' => $targetVersion,
            'acquired_at'    => $now,
            'expires_at'     => $now + $ttl,
            'retry_after'    => min(30, $ttl),
        ];

        try {
            AtomicFileWriter::writeAtomically(
                $this->lockFilePath,
                (string) json_encode($payload, JSON_PRETTY_PRINT),
                0600
            );
        } catch (UpdaterException $e) {
            $this->releaseMutexHandle();
            throw new UpdaterException(
                'Failed to atomically activate maintenance lock file: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    /**
     * Extends `expires_at` heartbeat while an in-progress update advances through pipeline stages.
     */
    public function refreshHeartbeat(?int $ttlSeconds = null, ?int $nowTimestamp = null): void
    {
        if (!is_resource($this->lockHandle)) {
            return;
        }
        $now = $nowTimestamp ?? time();
        $ttl = max(5, $ttlSeconds ?? $this->defaultTtlSeconds);
        $payload = [
            'target_version' => $this->heldTargetVersion,
            'acquired_at'    => $this->heldAcquiredAt > 0 ? $this->heldAcquiredAt : $now,
            'expires_at'     => $now + $ttl,
            'retry_after'    => min(30, $ttl),
        ];
        AtomicFileWriter::writeAtomically(
            $this->lockFilePath,
            (string) json_encode($payload, JSON_PRETTY_PRINT),
            0600
        );
    }

    /**
     * Releases the maintenance metadata lock file and kernel mutex without unlinking the persistent mutex inode.
     */
    public function release(): void
    {
        if (is_resource($this->lockHandle)) {
            AtomicFileWriter::unlinkQuietly($this->lockFilePath);
            $this->releaseMutexHandle();

            return;
        }

        if (is_link($this->mutexFilePath) || !is_file($this->mutexFilePath)) {
            AtomicFileWriter::unlinkQuietly($this->lockFilePath);

            return;
        }

        $mutexPath = $this->mutexFilePath;
        $probeHandle = AtomicFileWriter::invokeFilesystem(
            static fn (): mixed => fopen($mutexPath, 'c+b')
        );
        if (!is_resource($probeHandle)) {
            return;
        }

        try {
            $wouldBlock = 0;
            if (flock($probeHandle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                AtomicFileWriter::unlinkQuietly($this->lockFilePath);
                flock($probeHandle, LOCK_UN);
            }
        } finally {
            fclose($probeHandle);
        }
    }

    /**
     * Checks passively whether the maintenance lock metadata is currently active and has not expired.
     *
     * Never unlinks lock or mutex files so passive HTTP readers cannot break an active updater's mutual exclusion.
     *
     * @param int|null $nowTimestamp Optional current UNIX timestamp for deterministic testing.
     */
    public function isActive(?int $nowTimestamp = null): bool
    {
        $data = $this->readLockData();
        if ($data === null) {
            return false;
        }
        if ($nowTimestamp !== null) {
            return $nowTimestamp <= $data['expires_at'];
        }

        return match (true) {
            is_resource($this->lockHandle) => true,
            !is_link($this->mutexFilePath) && is_file($this->mutexFilePath) => $this->isMutexHeldByLiveProcess(),
            default => time() <= $data['expires_at'],
        };
    }

    private function isMutexHeldByLiveProcess(): bool
    {
        $mutexPath = $this->mutexFilePath;
        $probe = AtomicFileWriter::invokeFilesystem(static fn (): mixed => fopen($mutexPath, 'rb'));
        if (!is_resource($probe)) {
            return false;
        }
        try {
            $wouldBlock = 0;
            if (flock($probe, LOCK_SH | LOCK_NB, $wouldBlock)) {
                flock($probe, LOCK_UN);

                return false;
            }

            return true;
        } finally {
            fclose($probe);
        }
    }

    /**
     * Reads and parses the current maintenance lock metadata.
     *
     * @return array{target_version: string, acquired_at: int, expires_at: int, retry_after: int}|null
     */
    public function readLockData(): ?array
    {
        if (is_link($this->lockFilePath) || !is_file($this->lockFilePath) || !is_readable($this->lockFilePath)) {
            return null;
        }

        $lockPath = $this->lockFilePath;
        $content = AtomicFileWriter::invokeFilesystem(
            static fn (): string|false => file_get_contents($lockPath)
        );
        /** @var array<string, mixed>|null $decoded */
        $decoded = is_string($content) && trim($content) !== '' ? json_decode($content, true) : null;
        if (!is_array($decoded) || !isset($decoded['expires_at']) || !is_numeric($decoded['expires_at'])) {
            return null;
        }

        return [
            'target_version' => (string) ($decoded['target_version'] ?? 'unknown'),
            'acquired_at' => (int) ($decoded['acquired_at'] ?? 0),
            'expires_at' => (int) $decoded['expires_at'],
            'retry_after' => (int) ($decoded['retry_after'] ?? 5),
        ];
    }

    public function getLockFilePath(): string
    {
        return $this->lockFilePath;
    }

    /**
     * @return resource
     * @throws UpdaterException
     */
    private function openPersistentMutexHandle()
    {
        $mutexPath = $this->mutexFilePath;
        $previousUmask = umask(0077);
        try {
            $handle = AtomicFileWriter::invokeFilesystem(
                static fn (): mixed => fopen($mutexPath, 'c+b')
            );
        } finally {
            umask($previousUmask);
        }

        if (!is_resource($handle)) {
            throw new UpdaterException(sprintf('Unable to open maintenance mutex file: %s', $mutexPath));
        }

        AtomicFileWriter::invokeFilesystem(static fn (): bool => chmod($mutexPath, 0600));

        return $handle;
    }

    private function releaseMutexHandle(): void
    {
        if (is_resource($this->lockHandle)) {
            $handle = $this->lockHandle;
            AtomicFileWriter::invokeFilesystem(static fn (): bool => flock($handle, LOCK_UN));
            AtomicFileWriter::invokeFilesystem(static fn (): bool => fclose($handle));
        }
        $this->lockHandle = null;
    }
}
