<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Exception\UpdaterException;

/**
 * Manages an atomic maintenance mode lock file with non-blocking flock() and TTL expiration.
 */
final class MaintenanceModeLockService
{
    public const string ENV_LOCK_DIR = 'AMMONLY_MAINTENANCE_LOCK_DIR';
    private const string STORAGE_SUBPATH = '/storage/';
    private const int LOCK_DIR_MODE = 0750;
    private const int LOCK_FILE_MODE = 0640;

    private readonly string $lockFilePath;
    private readonly string $mutexFilePath;

    /** @var resource|null */
    private mixed $lockHandle = null;

    private string $heldTargetVersion = 'unknown';
    private int $heldAcquiredAt = 0;

    public function __construct(
        private readonly string $projectRoot,
        private readonly int $defaultTtlSeconds = 120,
    ) {
        $base = self::resolveLockDirectory($this->projectRoot);
        $this->lockFilePath = $base . '/maintenance.lock';
        $this->mutexFilePath = $base . '/maintenance.lock.mutex';
    }

    private static function resolveLockDirectory(string $projectRoot): string
    {
        $normRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');
        $rawOverride = $_ENV[self::ENV_LOCK_DIR]
            ?? $_SERVER[self::ENV_LOCK_DIR]
            ?? (getenv(self::ENV_LOCK_DIR) ?: '');
        $override = is_string($rawOverride) ? rtrim(str_replace('\\', '/', trim($rawOverride)), '/') : '';
        if (self::isSafeLockDirectoryOverride($override, $normRoot, $projectRoot)) {
            return $override;
        }

        return $normRoot . '/storage/updates';
    }

    private static function isSafeLockDirectoryOverride(
        string $override,
        string $normRoot,
        string $projectRoot,
    ): bool {
        if (
            $override === ''
            || str_contains($override, "\0")
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $override) === 1
            || is_link($override)
        ) {
            return false;
        }

        $realRootRaw = realpath($projectRoot);
        $realRoot = is_string($realRootRaw) ? rtrim(str_replace('\\', '/', $realRootRaw), '/') : '';
        $matchesPrefix = str_starts_with($override, $normRoot . self::STORAGE_SUBPATH)
            || ($realRoot !== '' && str_starts_with($override, $realRoot . self::STORAGE_SUBPATH));
        if (!$matchesPrefix || $realRoot === '' || !file_exists($override)) {
            return $matchesPrefix;
        }

        $realOverrideRaw = realpath($override);

        return is_string($realOverrideRaw)
            && str_starts_with(rtrim(str_replace('\\', '/', $realOverrideRaw), '/'), $realRoot . self::STORAGE_SUBPATH);
    }

    public function __destruct()
    {
        $this->releaseMutexHandle();
    }

    /**
     * Acquires an exclusive non-blocking maintenance lock for the target version.
     *
     * @throws UpdaterException If another update already holds the lock or lock cannot be written.
     */
    public function acquire(
        string $targetVersion,
        ?int $ttlSeconds = null,
        ?int $nowTimestamp = null,
        bool $allowPhaseTransitionTakeover = false,
    ): void {
        if ($this->lockHandle !== null) {
            throw new UpdaterException('Maintenance lock is already held by the current update process.');
        }
        AtomicFileWriter::ensureSafeDirectory(dirname($this->lockFilePath), self::LOCK_DIR_MODE);
        self::ensureRuntimeGroupReadable(dirname($this->lockFilePath));
        if (is_link($this->lockFilePath) || is_link($this->mutexFilePath)) {
            throw new UpdaterException('Refusing to acquire maintenance lock over symlinked lock file.');
        }

        $handle = $this->openPersistentMutexHandle();
        $wouldBlock = 0;
        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);
            throw new UpdaterException('Concurrent update rejected: maintenance lock is already active.');
        }

        $now = $nowTimestamp ?? time();
        $existing = $this->readLockData();
        if (
            !$allowPhaseTransitionTakeover
            && $existing !== null
            && $existing['phase_transition']
            && $now <= $existing['expires_at']
        ) {
            AtomicFileWriter::invokeFilesystem(static fn (): bool => flock($handle, LOCK_UN));
            fclose($handle);
            throw new UpdaterException('Concurrent update rejected: two-phase update transition lock is active.');
        }

        $this->lockHandle = $handle;
        $this->heldTargetVersion = $targetVersion;
        $this->heldAcquiredAt = $now;
        $ttl = max(5, $ttlSeconds ?? $this->defaultTtlSeconds);
        $payload = [
            'target_version'   => $targetVersion,
            'acquired_at'      => $now,
            'expires_at'       => $now + $ttl,
            'retry_after'      => min(30, $ttl),
            'phase_transition' => false,
        ];

        try {
            AtomicFileWriter::writeAtomically(
                $this->lockFilePath,
                (string) json_encode($payload, JSON_PRETTY_PRINT),
                self::LOCK_FILE_MODE
            );
            self::ensureRuntimeGroupReadable($this->lockFilePath);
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
            self::LOCK_FILE_MODE
        );
        self::ensureRuntimeGroupReadable($this->lockFilePath);
    }

    /**
     * Releases the process-scoped flock mutex while keeping maintenance mode active with a TTL
     * across separate HTTP requests between Phase A (file swap) and Phase B (schema finalize).
     */
    public function holdForPhaseTransition(int $ttlSeconds, ?int $nowTimestamp = null): void
    {
        if (!is_resource($this->lockHandle)) {
            return;
        }
        $now = $nowTimestamp ?? time();
        $ttl = max(5, $ttlSeconds);
        $payload = [
            'target_version'   => $this->heldTargetVersion,
            'acquired_at'      => $this->heldAcquiredAt > 0 ? $this->heldAcquiredAt : $now,
            'expires_at'       => $now + $ttl,
            'retry_after'      => min(30, $ttl),
            'phase_transition' => true,
        ];
        AtomicFileWriter::writeAtomically(
            $this->lockFilePath,
            (string) json_encode($payload, JSON_PRETTY_PRINT),
            self::LOCK_FILE_MODE
        );
        self::ensureRuntimeGroupReadable($this->lockFilePath);
        $this->releaseMutexHandle();
    }

    /**
     * Releases the maintenance metadata lock file and kernel mutex without unlinking the persistent mutex inode.
     */
    public function release(bool $forceReleasePhaseTransition = false): void
    {
        if (is_resource($this->lockHandle)) {
            AtomicFileWriter::unlinkQuietly($this->lockFilePath);
            $this->releaseMutexHandle();

            return;
        }
        if (!$this->canUnlinkPhaseTransitionLock($forceReleasePhaseTransition)) {
            return;
        }
        if (is_link($this->mutexFilePath) || !is_file($this->mutexFilePath)) {
            AtomicFileWriter::unlinkQuietly($this->lockFilePath);

            return;
        }

        $mutexPath = $this->mutexFilePath;
        $probeHandle = AtomicFileWriter::invokeFilesystem(static fn (): mixed => fopen($mutexPath, 'c+b'));
        if (is_resource($probeHandle)) {
            try {
                $wouldBlock = 0;
                if (flock($probeHandle, LOCK_EX | LOCK_NB, $wouldBlock)
                    && $this->canUnlinkPhaseTransitionLock($forceReleasePhaseTransition)
                ) {
                    AtomicFileWriter::unlinkQuietly($this->lockFilePath);
                    flock($probeHandle, LOCK_UN);
                }
            } finally {
                fclose($probeHandle);
            }
        }
    }

    /** @phpstan-impure */
    private function canUnlinkPhaseTransitionLock(bool $forceReleasePhaseTransition): bool
    {
        if ($forceReleasePhaseTransition) {
            return true;
        }
        $existing = $this->readLockData();

        return $existing === null || !$existing['phase_transition'] || time() > $existing['expires_at'];
    }

    /** Checks passively whether the maintenance lock metadata is currently active and has not expired. */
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
            $data['phase_transition'] && time() <= $data['expires_at'] => true,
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
     * @return array{
     *     target_version: string, acquired_at: int, expires_at: int, retry_after: int, phase_transition: bool
     * }|null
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
            'phase_transition' => !empty($decoded['phase_transition']),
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
        $previousUmask = umask(0027);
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

        AtomicFileWriter::invokeFilesystem(static fn (): bool => chmod($mutexPath, self::LOCK_FILE_MODE));
        self::ensureRuntimeGroupReadable($mutexPath);

        return $handle;
    }

    private static function ensureRuntimeGroupReadable(string $path): void
    {
        if (
            DIRECTORY_SEPARATOR !== '/'
            || is_link($path)
            || !function_exists('posix_geteuid')
            || posix_geteuid() !== 0
            || !function_exists('posix_getgrnam')
        ) {
            return;
        }
        $group = posix_getgrnam('www-data');
        if (is_array($group)) {
            $gid = $group['gid'];
            AtomicFileWriter::invokeFilesystem(static fn (): bool => chgrp($path, $gid));
        }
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
