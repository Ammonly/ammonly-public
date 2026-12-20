<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Storage\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use Error;
use Exception;
use PDO;

/**
 * Isolated per-tier and per-type file storage and action audit logging service.
 *
 * Manages physical directories under `storage/tiers/{panel|helpdesk|crm|shop}/{pdf|zip|csv|xlsx|image}/`
 * and tracks action executions and supervised file downloads in `{prefix}logs_audit_actions_records`
 * inside `SELECT ... FOR UPDATE` transactions strictly scoped to the active tier.
 *
 * @package App\Core\Storage\Application\Service
 */
final readonly class TierFileStorageService
{
    public const array ALLOWED_FILE_TYPES = ['pdf', 'zip', 'csv', 'xlsx', 'image'];
    private const string DEFAULT_IP_ADDRESS = '0.0.0.0';
    private const string AUDIT_SELECT_COLS = '`id`, `module_name`, `action_name`, `record_ids_json`, '
        . '`file_type`, `filename`, `physical_path`, `download_hash`, `is_downloaded`, `download_count`, '
        . '`downloaded_by_users`, `last_downloaded_at`, `actor_id`, `actor_tier_id`';
    private const string AUDIT_INSERT_COLS = '`module_name`, `action_name`, `record_ids_json`, `file_type`, '
        . '`filename`, `physical_path`, `download_hash`, `is_downloaded`, `download_count`, '
        . '`downloaded_by_users`, `actor_id`, `actor_tier_id`, `ip_address`, `request_id`';

    public function __construct(
        private ?PDO $pdo = null,
        private ?string $baseStorageRoot = null,
        private ?TierPrefixResolver $tierResolver = null,
    ) {
    }

    public function hasDatabase(): bool
    {
        return $this->pdo !== null;
    }

    /** Resolves and ensures the physical storage directory for a given tier and file type. */
    public function resolveDirectory(AppTier $tier, string $fileType): string
    {
        $normalizedType = $this->normalizeFileType($fileType);
        $dir = $this->resolveRootDirectory() . '/' . $tier->value . '/' . $normalizedType;
        if (!is_dir($dir)) {
            SafeDirectory::ensure($dir, 0775);
        }

        return $dir;
    }

    /** Generates a cryptographically random 64-character hex download hash. */
    public function generateDownloadHash(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Stores generated file content in the per-tier storage directory and logs the action in audit records.
     *
     * @return array{download_hash: string, physical_path: string, filename: string, file_type: string}
     */
    public function storeGeneratedFile(
        AppTier $tier,
        string $fileType,
        string $filename,
        string $content,
        string $moduleName,
        string $actionName,
        mixed ...$auditOptions
    ): array {
        $normalizedType = $this->normalizeFileType($fileType);
        $hash = $this->generateDownloadHash();
        $safeFilename = $this->sanitizeFilename($filename, $normalizedType);
        $physicalPath = $this->resolveDirectory($tier, $normalizedType) . '/' . $hash . '_' . $safeFilename;

        if (file_put_contents($physicalPath, $content) === false) {
            throw new \DomainException(sprintf("Failed to write stored file '%s'.", $safeFilename));
        }

        $rawRecords = $auditOptions['recordIds'] ?? ($auditOptions[0] ?? []);
        $recordIds = is_array($rawRecords) ? array_values(array_map('intval', $rawRecords)) : [];
        $rawActor = $auditOptions['actorId'] ?? ($auditOptions[1] ?? null);
        $rawIp = $auditOptions['ipAddress'] ?? ($auditOptions[2] ?? self::DEFAULT_IP_ADDRESS);
        $rawReqId = $auditOptions['requestId'] ?? ($auditOptions[3] ?? null);

        $this->logActionExecution(
            $tier,
            $moduleName,
            $actionName,
            $recordIds,
            fileType: $normalizedType,
            filename: $safeFilename,
            physicalPath: $physicalPath,
            downloadHash: $hash,
            actorId: is_int($rawActor) ? $rawActor : null,
            ipAddress: is_string($rawIp) ? $rawIp : self::DEFAULT_IP_ADDRESS,
            requestId: is_string($rawReqId) ? $rawReqId : null
        );

        return [
            'download_hash' => $hash,
            'physical_path' => $physicalPath,
            'filename'      => $safeFilename,
            'file_type'     => $normalizedType,
        ];
    }

    /** @param list<int> $recordIds */
    public function logActionExecution(
        AppTier $tier,
        string $moduleName,
        string $actionName,
        array $recordIds = [],
        mixed ...$auditMeta
    ): int {
        if ($this->pdo === null) {
            return 0;
        }
        $meta = $this->normalizeActionAuditMeta($auditMeta);
        $quotedTable = SqlIdentifierValidator::quote($tier->prefix() . 'logs_audit_actions_records');
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$quotedTable} (" . self::AUDIT_INSERT_COLS . ') '
                . 'VALUES (:mod, :act, :rids, :ftype, :fname, :path, :hash, 0, 0, :users, :actor, :tier, :ip, :req)'
            );
            $stmt->execute([
                ':mod'   => $moduleName,
                ':act'   => $actionName,
                ':rids'  => json_encode(array_values(array_map('intval', $recordIds)), JSON_THROW_ON_ERROR),
                ':ftype' => $meta['file_type'],
                ':fname' => $meta['filename'],
                ':path'  => $meta['physical_path'],
                ':hash'  => $meta['download_hash'],
                ':users' => '[]',
                ':actor' => $meta['actor_id'],
                ':tier'  => $tier->tierId(),
                ':ip'    => $meta['ip_address'],
                ':req'   => $meta['request_id'],
            ]);

            return (int) $this->pdo->lastInsertId();
        } catch (Exception $e) {
            error_log('Failed to log action execution: ' . $e->getMessage());

            return 0;
        }
    }

    /** @return array<string, mixed>|null */
    public function findByDownloadHash(string $hash, ?AppTier $tier = null): ?array
    {
        if ($this->pdo === null || preg_match('/^[a-f\d]{64}$/i', $hash) !== 1) {
            return null;
        }
        $effectiveTier = $tier ?? $this->resolveActiveTier();
        $quotedTable = SqlIdentifierValidator::quote($effectiveTier->prefix() . 'logs_audit_actions_records');

        try {
            $stmt = $this->pdo->prepare(
                'SELECT ' . self::AUDIT_SELECT_COLS . " FROM {$quotedTable} WHERE `download_hash` = :hash LIMIT 1"
            );
            $stmt->execute([':hash' => $hash]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $row['tier_prefix'] = $effectiveTier->prefix();

                return $row;
            }
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return null;
    }

    /**
     * Atomically records a file download event inside a `SELECT ... FOR UPDATE` transaction.
     *
     * @return array<string, mixed>|null
     */
    public function recordDownload(string $hash, int $userId, ?AppTier $tier = null): ?array
    {
        if ($this->pdo === null || preg_match('/^[a-f\d]{64}$/i', $hash) !== 1) {
            return null;
        }

        $effectiveTier = $tier ?? $this->resolveActiveTier();
        $prefix = SqlIdentifierValidator::assertIdentifier($effectiveTier->prefix(), 'table_prefix');
        $quotedTable = SqlIdentifierValidator::quote($prefix . 'logs_audit_actions_records');
        $driver = $this->resolvePdoDriver();
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $row = $this->lockAndUpdateDownloadRow($quotedTable, $prefix, $hash, $userId, $driver);
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $row;
        } catch (Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            error_log('Failed to record file download: ' . $e->getMessage());

            return null;
        } catch (Error $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    private function lockAndUpdateDownloadRow(
        string $quotedTable,
        string $prefix,
        string $hash,
        int $userId,
        string $driver
    ): ?array {
        if ($this->pdo === null) {
            return null;
        }
        $forUpdate = $driver === 'mysql' ? ' FOR UPDATE' : '';
        $tsExpr = $driver === 'sqlite' ? 'CURRENT_TIMESTAMP' : 'NOW(6)';
        $selectStmt = $this->pdo->prepare(
            'SELECT ' . self::AUDIT_SELECT_COLS
            . " FROM {$quotedTable} WHERE `download_hash` = :hash LIMIT 1{$forUpdate}"
        );
        $selectStmt->execute([':hash' => $hash]);
        $row = $selectStmt->fetch(PDO::FETCH_ASSOC);
        $selectStmt->closeCursor();
        if (!is_array($row)) {
            return null;
        }

        $row['tier_prefix'] = $prefix;
        $decoded = json_decode((string) ($row['downloaded_by_users'] ?? '[]'), true);
        $users = is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
        if ($userId > 0 && !in_array($userId, $users, true)) {
            $users[] = $userId;
        }
        $usersJson = json_encode($users, JSON_THROW_ON_ERROR);
        $newCount = ((int) ($row['download_count'] ?? 0)) + 1;

        $updateStmt = $this->pdo->prepare(
            "UPDATE {$quotedTable} SET `is_downloaded` = 1, `download_count` = :cnt, "
            . "`downloaded_by_users` = :users, `last_downloaded_at` = {$tsExpr} WHERE `id` = :id"
        );
        $updateStmt->execute([':cnt' => $newCount, ':users' => $usersJson, ':id' => (int) $row['id']]);
        $row['is_downloaded'] = 1;
        $row['download_count'] = $newCount;
        $row['downloaded_by_users'] = $usersJson;

        return $row;
    }

    private function resolvePdoDriver(): string
    {
        if ($this->pdo === null) {
            return '';
        }
        try {
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            return is_string($driver) ? strtolower($driver) : '';
        } catch (Exception $e) {
            error_log('[TierFileStorageService] Failed to detect PDO driver: ' . $e->getMessage());
            return '';
        }
    }

    /** Resolves a verified physical file path strictly scoped to the specified or active tier. */
    public function resolveSafePhysicalPath(string $rawPath, ?AppTier $tier = null): ?string
    {
        $normalizedRaw = str_replace('\\', '/', trim($rawPath));
        if ($normalizedRaw === '' || str_contains($rawPath, "\0") || str_contains($normalizedRaw, '..')) {
            return null;
        }
        $root = $this->resolveRootDirectory();
        if ($tier !== null) {
            $tierBase = $root . '/' . $tier->value;
            $relative = $this->extractStorageRelativePath($normalizedRaw, $tierBase);
            return $relative !== null ? SafeStoragePathResolver::resolve($tierBase, $relative) : null;
        }
        return $this->resolveActiveTierOrRootFlatPath($normalizedRaw, $root, $this->resolveActiveTier());
    }

    private function resolveActiveTierOrRootFlatPath(string $normalizedRaw, string $root, AppTier $activeTier): ?string
    {
        $resolvedInTier = $this->tryResolveInsideActiveTier($normalizedRaw, $root, $activeTier);
        if ($resolvedInTier !== null) {
            return $resolvedInTier;
        }
        $relativeToRoot = $this->extractStorageRelativePath($normalizedRaw, $root);
        $rootFirstSeg = $relativeToRoot !== null ? explode('/', $relativeToRoot, 2)[0] : '';
        $pathTier = $rootFirstSeg !== '' ? AppTier::tryFrom($rootFirstSeg) : null;
        return ($relativeToRoot !== null && ($pathTier === null || $pathTier === $activeTier))
            ? SafeStoragePathResolver::resolve($root, $relativeToRoot)
            : null;
    }

    private function tryResolveInsideActiveTier(string $normalizedRaw, string $root, AppTier $activeTier): ?string
    {
        $activeBase = $root . '/' . $activeTier->value;
        $inActiveTier = $this->extractStorageRelativePath($normalizedRaw, $activeBase);
        if ($inActiveTier === null) {
            return null;
        }
        $segTier = AppTier::tryFrom(explode('/', $inActiveTier, 2)[0]);
        return ($segTier === null || $segTier === $activeTier)
            ? SafeStoragePathResolver::resolve($activeBase, $inActiveTier)
            : null;
    }

    private function resolveActiveTier(): AppTier
    {
        return ($this->tierResolver ?? new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
    }

    private function resolveRootDirectory(): string
    {
        $raw = $this->baseStorageRoot ?? (dirname(__DIR__, 4) . '/storage/tiers');
        return rtrim(str_replace('\\', '/', $raw), '/');
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return array{
     *     file_type: string|null, filename: string|null, physical_path: string|null,
     *     download_hash: string|null, actor_id: int|null, ip_address: string, request_id: string|null
     * }
     */
    private function normalizeActionAuditMeta(array $raw): array
    {
        $rawType = $raw['fileType'] ?? ($raw[0] ?? null);
        $rawName = $raw['filename'] ?? ($raw[1] ?? null);
        $rawPath = $raw['physicalPath'] ?? ($raw[2] ?? null);
        $rawHash = $raw['downloadHash'] ?? ($raw[3] ?? null);
        $rawActor = $raw['actorId'] ?? ($raw[4] ?? null);
        $rawIp = $raw['ipAddress'] ?? ($raw[5] ?? self::DEFAULT_IP_ADDRESS);
        $rawReq = $raw['requestId'] ?? ($raw[6] ?? null);
        return [
            'file_type'     => is_string($rawType) ? $this->normalizeFileType($rawType) : null,
            'filename'      => is_string($rawName) ? $rawName : null,
            'physical_path' => is_string($rawPath) ? $rawPath : null,
            'download_hash' => is_string($rawHash) ? $rawHash : null,
            'actor_id'      => is_int($rawActor) ? $rawActor : null,
            'ip_address'    => is_string($rawIp) && $rawIp !== '' ? $rawIp : self::DEFAULT_IP_ADDRESS,
            'request_id'    => is_string($rawReq) ? $rawReq : null,
        ];
    }

    private function extractStorageRelativePath(string $normalizedRaw, string $scopeBase): ?string
    {
        if (str_starts_with($normalizedRaw, $scopeBase . '/')) {
            return substr($normalizedRaw, strlen($scopeBase) + 1);
        }
        $isAbsolute = str_starts_with($normalizedRaw, '/') || preg_match('/^[a-zA-Z]:\//', $normalizedRaw) === 1;
        return $isAbsolute ? null : $normalizedRaw;
    }

    private function normalizeFileType(string $fileType): string
    {
        $lower = strtolower(trim($fileType));
        return in_array($lower, self::ALLOWED_FILE_TYPES, true) ? $lower : 'pdf';
    }

    private function sanitizeFilename(string $filename, string $fallbackExt): string
    {
        $clean = trim(preg_replace('/[^\w.\-]/', '_', basename($filename)) ?? '', '._-');
        return $clean !== '' ? $clean : ('document.' . $fallbackExt);
    }
}
