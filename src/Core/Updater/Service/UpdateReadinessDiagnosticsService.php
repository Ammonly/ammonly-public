<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use Exception;
use PDO;
use RuntimeException;
use Yiisoft\Files\FileHelper;

/**
 * Evaluates 6 high-signal updater readiness diagnostics for a target tier (`tuf_keyring`, `db_ddl_engine`,
 * `update_lock_queue`, `integrity_baseline`, `disk_backup_space`, `filesystem_and_transport`).
 *
 * @phpstan-type DiagnosticItem array{
 *     key: string,
 *     label_key: string,
 *     status: 'ok'|'warning'|'fail',
 *     value: string,
 *     detail_key: string
 * }
 */
final readonly class UpdateReadinessDiagnosticsService
{
    private const string STATUS_OK = 'ok';
    private const string STATUS_WARNING = 'warning';
    private const string STATUS_FAIL = 'fail';
    private const int MIN_FAIL_DISK_BYTES = 52_428_800;
    private const int RECOMMENDED_DISK_BYTES = 268_435_456;

    /** @var list<string> */
    private const array STORAGE_DIRS = ['storage/updates', 'storage/backups', 'storage/cache'];

    /** @var list<string> */
    private const array CODE_DIRS = ['src', 'public', 'config', 'profiles', 'resources', 'vendor'];

    public function __construct(
        private string $projectRoot,
        private ?PDO $pdo = null,
        private ?KeyRingInterface $keyRing = null,
        private bool $requireSignature = true,
        private string $minPhpVersion = '8.6.0',
    ) {
    }

    /**
     * @return array{
     *     overall_status: 'ok'|'warning'|'fail',
     *     passed: bool,
     *     items: list<DiagnosticItem>
     * }
     */
    public function evaluate(
        AppTier $tier,
        string $currentVersion = SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION,
        int $activeHotfixes = 0,
    ): array {
        $items = [
            $this->checkTufKeyring(),
            $this->checkDatabaseAndDdl($tier),
            $this->checkLockAndFinalizeQueue(),
            $this->checkBaselineAndHotfixes($tier, $currentVersion, $activeHotfixes),
            $this->checkDiskAndBackupSpace(),
            $this->checkFilesystemAndTransport(),
        ];

        $overall = self::STATUS_OK;
        foreach ($items as $item) {
            if ($item['status'] === self::STATUS_FAIL) {
                $overall = self::STATUS_FAIL;
                break;
            }
            if ($item['status'] === self::STATUS_WARNING) {
                $overall = self::STATUS_WARNING;
            }
        }

        return [
            'overall_status' => $overall,
            'passed'         => $overall !== self::STATUS_FAIL,
            'items'          => $items,
        ];
    }

    /** @return DiagnosticItem */
    private function checkTufKeyring(): array
    {
        [$activeCount, $roles, $usableCount] = $this->collectActiveValidKeys();
        if (extension_loaded('zip') && !$this->requireSignature && $activeCount === 0) {
            return $this->item(
                'tuf_keyring', 'diag_tuf_keyring_title', self::STATUS_WARNING, 'Unsigned dev mode', 'diag_tuf_warn'
            );
        }
        if (!extension_loaded('zip') || $activeCount === 0 || $usableCount === 0) {
            $val = $activeCount === 0 ? '0 active keys' : 'Crypto/ZIP missing';

            return $this->item('tuf_keyring', 'diag_tuf_keyring_title', self::STATUS_FAIL, $val, 'diag_tuf_fail');
        }
        $val = sprintf('%d active (%s)', $usableCount, implode(', ', $roles));

        return $this->item('tuf_keyring', 'diag_tuf_keyring_title', self::STATUS_OK, $val, 'diag_tuf_ok');
    }

    /** @return array{0: int, 1: list<string>, 2: int} */
    private function collectActiveValidKeys(): array
    {
        $count = 0;
        $usable = 0;
        $roles = [];
        foreach ($this->keyRing?->getAllKeys() ?? [] as $entry) {
            if ($entry->isActive() && !$entry->isRevoked() && $entry->isTimeValid()) {
                $count++;
                $roles[$entry->role] = $entry->role;
                if ($this->isAlgorithmSupportedInRuntime($entry->algorithm)) {
                    $usable++;
                }
            }
        }

        return [$count, array_values($roles), $usable];
    }

    private function isAlgorithmSupportedInRuntime(string $algorithm): bool
    {
        $alg = strtolower(trim($algorithm));

        return $alg === 'ed25519' ? extension_loaded('sodium') : extension_loaded('openssl');
    }

    /** @return DiagnosticItem */
    private function checkDatabaseAndDdl(AppTier $tier): array
    {
        if ($this->pdo === null) {
            return $this->item(
                'db_ddl_engine', 'diag_db_ddl_title', self::STATUS_WARNING, 'Offline / No PDO', 'diag_db_ddl_warn'
            );
        }
        [$engineOk, $engineLabel] = $this->inspectDatabaseVersion($this->pdo);
        if (!$engineOk) {
            return $this->item(
                'db_ddl_engine', 'diag_db_ddl_title', self::STATUS_FAIL, $engineLabel, 'diag_db_ddl_fail'
            );
        }
        $tablesReady = $this->hasTierUpdaterTables($this->pdo, $tier->prefix());
        $status = $tablesReady ? self::STATUS_OK : self::STATUS_WARNING;
        $detail = $tablesReady ? 'diag_db_ddl_ok' : 'diag_db_ddl_warn';

        return $this->item('db_ddl_engine', 'diag_db_ddl_title', $status, $engineLabel, $detail);
    }

    /** @return array{0: bool, 1: string} */
    private function inspectDatabaseVersion(PDO $pdo): array
    {
        $driver = strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        if ($driver !== 'mysql') {
            return [true, strtoupper($driver) . ' (connected)'];
        }
        try {
            $stmt = $pdo->query('SELECT VERSION()');
            $raw = $stmt !== false ? trim((string) $stmt->fetchColumn()) : '';
        } catch (Exception) {
            return [false, 'Query failed'];
        }
        $isMaria = stripos($raw, 'mariadb') !== false;
        $numVer = preg_match('/\d+\.\d+(?:\.\d+)?/', $raw, $m) === 1 ? $m[0] : '0.0.0';
        $ok = $raw === '' || version_compare($numVer, $isMaria ? '10.6.0' : '8.0.0', '>=');
        $label = ($isMaria ? 'MariaDB ' : 'MySQL ') . $numVer;

        return [$ok, $raw !== '' ? $label : 'MySQL connected'];
    }

    private function hasTierUpdaterTables(PDO $pdo, string $prefix): bool
    {
        $ready = true;
        foreach ([$prefix . 'core_system_version', $prefix . 'core_system_patches'] as $table) {
            if (!SqlIdentifierValidator::isValid($table)) {
                $ready = false;
                break;
            }
            try {
                $qTable = SqlIdentifierValidator::quote($table);
                if ($pdo->query("SELECT 1 FROM {$qTable} LIMIT 1") === false) {
                    $ready = false;
                    break;
                }
            } catch (Exception $e) {
                error_log('[UpdateReadinessDiagnosticsService] Table probe notice: ' . $e->getMessage());
                $ready = false;
                break;
            }
        }

        return $ready;
    }

    /** @return DiagnosticItem */
    private function checkLockAndFinalizeQueue(): array
    {
        $locked = (new MaintenanceModeLockService($this->projectRoot))->isActive();
        if ($locked) {
            return $this->item(
                'update_lock_queue', 'diag_update_lock_title', self::STATUS_FAIL, 'Locked', 'diag_update_lock_fail'
            );
        }
        $pending = $this->countActivePendingFinalizeTokens();
        if ($pending > 0) {
            $val = sprintf('%d pending Phase B', $pending);

            return $this->item(
                'update_lock_queue', 'diag_update_lock_title', self::STATUS_WARNING, $val, 'diag_update_lock_warn'
            );
        }

        return $this->item(
            'update_lock_queue', 'diag_update_lock_title', self::STATUS_OK, 'Unlocked · Idle', 'diag_update_lock_ok'
        );
    }

    private function countActivePendingFinalizeTokens(): int
    {
        $dir = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/storage/updates';
        if (!is_dir($dir)) {
            return 0;
        }
        $globPattern = $dir . '/pending_finalize_*.json';
        $files = AtomicFileWriter::invokeFilesystem(static fn(): array|false => glob($globPattern));
        $now = time();
        $active = 0;
        foreach (is_array($files) ? $files : [] as $file) {
            $raw = (!is_link($file) && is_file($file))
                ? AtomicFileWriter::invokeFilesystem(static fn(): string|false => file_get_contents($file))
                : false;
            $data = is_string($raw) && json_validate($raw) ? json_decode($raw, true) : null;
            if (is_array($data) && (int) ($data['expires_at'] ?? 0) >= $now) {
                $active++;
            }
        }

        return $active;
    }

    /** @return DiagnosticItem */
    private function checkBaselineAndHotfixes(AppTier $tier, string $currentVersion, int $activeHotfixes): array
    {
        $manifest = (new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier))
            ->loadInstalledManifest();
        $ver = $manifest !== null ? $manifest->version : $currentVersion;
        $mode = $manifest !== null ? 'manifest' : 'seed';
        $val = $activeHotfixes > 0
            ? sprintf('v%s (+%d hotfix)', $ver, $activeHotfixes)
            : sprintf('v%s (%s)', $ver, $mode);
        $detail = $manifest !== null ? 'diag_integrity_manifest_ok' : 'diag_integrity_seed_ok';

        return $this->item('integrity_baseline', 'diag_integrity_title', self::STATUS_OK, $val, $detail);
    }

    /** @return DiagnosticItem */
    private function checkDiskAndBackupSpace(): array
    {
        $backupsWritable = $this->ensureWritableDir('storage/backups') && $this->ensureWritableDir('storage/updates');
        $freeBytes = AtomicFileWriter::invokeFilesystem(fn(): float|false => disk_free_space($this->projectRoot));
        if (!$backupsWritable || ($freeBytes !== false && $freeBytes < self::MIN_FAIL_DISK_BYTES)) {
            $val = !$backupsWritable ? 'storage/backups RO' : $this->formatBytes((int) $freeBytes);

            return $this->item('disk_backup_space', 'diag_disk_space_title', self::STATUS_FAIL, $val, 'diag_disk_fail');
        }
        $val = $freeBytes !== false ? $this->formatBytes((int) $freeBytes) . ' free' : 'Writable';
        $isTight = $freeBytes !== false && $freeBytes < self::RECOMMENDED_DISK_BYTES;
        $status = $isTight ? self::STATUS_WARNING : self::STATUS_OK;
        $detail = $isTight ? 'diag_disk_warn' : 'diag_disk_ok';

        return $this->item('disk_backup_space', 'diag_disk_space_title', $status, $val, $detail);
    }

    /** @return DiagnosticItem */
    private function checkFilesystemAndTransport(): array
    {
        $phpOk = version_compare(PHP_VERSION, $this->minPhpVersion, '>=');
        $storageOk = array_all(self::STORAGE_DIRS, fn(string $rel): bool => $this->ensureWritableDir($rel));
        if (!$phpOk || !$storageOk) {
            $val = !$phpOk ? 'PHP ' . PHP_VERSION : 'storage/* read-only';

            return $this->item(
                'filesystem_and_transport', 'diag_fs_transport_title', self::STATUS_FAIL, $val, 'diag_fs_fail'
            );
        }
        $codeOk = $this->areCodeDirectoriesWritable();
        $maxUpload = trim((string) ini_get('upload_max_filesize')) ?: 'auto';
        $val = $codeOk ? sprintf('Writable · %s / 4M', $maxUpload) : 'Read-only · CLI mode';
        $status = $codeOk ? self::STATUS_OK : self::STATUS_WARNING;
        $detail = $codeOk ? 'diag_fs_ok' : 'diag_fs_ro_container';

        return $this->item('filesystem_and_transport', 'diag_fs_transport_title', $status, $val, $detail);
    }

    private function ensureWritableDir(string $relDir): bool
    {
        $full = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/' . ltrim($relDir, '/');
        if (!is_dir($full)) {
            try {
                FileHelper::ensureDirectory($full);
            } catch (RuntimeException) {
                return false;
            }
        }

        return is_dir($full) && is_writable($full);
    }

    private function areCodeDirectoriesWritable(): bool
    {
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/');
        $rootWritable = is_dir($root) && is_writable($root);
        foreach (self::CODE_DIRS as $dir) {
            $full = $root . '/' . $dir;
            if (is_dir($full) && !is_writable($full)) {
                return false;
            }
            if (!file_exists($full) && in_array($dir, ['src', 'public'], true) && !$rootWritable) {
                return false;
            }
        }

        return true;
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes >= 1_073_741_824
            ? round($bytes / 1_073_741_824, 1) . ' GiB'
            : round($bytes / 1_048_576, 1) . ' MiB';
    }

    /**
     * @param 'ok'|'warning'|'fail' $status
     * @return DiagnosticItem
     */
    private function item(string $key, string $labelKey, string $status, string $value, string $detailKey): array
    {
        return [
            'key'        => $key,
            'label_key'  => $labelKey,
            'status'     => $status,
            'value'      => $value,
            'detail_key' => $detailKey,
        ];
    }
}
