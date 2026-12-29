<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Storage\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Path\SafeStoragePathResolver;
use App\Core\Storage\Domain\Repository\TierFileStorageRepositoryInterface;
use App\Core\Storage\Infrastructure\Repository\SqlTierFileStorageRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Filesystem\SafeDirectory;
use PDO;

/**
 * Isolated per-tier and per-type file storage and action audit logging service.
 *
 * Manages physical directories under `storage/tiers/{tier}/{pdf|zip|csv|xlsx|image}/`
 * and delegates action audit and supervised file download persistence strictly scoped to the active tier.
 *
 * @package App\Core\Storage\Application\Service
 */
final readonly class TierFileStorageService
{
    public const array ALLOWED_FILE_TYPES = ['pdf', 'zip', 'csv', 'xlsx', 'image'];
    private const string DEFAULT_IP_ADDRESS = '0.0.0.0';

    private ?PDO $pdo;
    private ?TierFileStorageRepositoryInterface $repository;

    public function __construct(
        PDO|TierFileStorageRepositoryInterface|null $pdo = null,
        private ?string $baseStorageRoot = null,
        private ?TierPrefixResolver $tierResolver = null,
    ) {
        $this->pdo = $pdo instanceof PDO ? $pdo : null;
        $this->repository = $pdo instanceof PDO
            ? new SqlTierFileStorageRepository($pdo)
            : $pdo;
    }

    public function hasDatabase(): bool
    {
        return $this->repository !== null;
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
        if ($this->repository === null) {
            return 0;
        }
        $meta = $this->normalizeActionAuditMeta($auditMeta);

        return $this->repository->insertActionAuditRecord(
            $tier->prefix(),
            $tier->tierId(),
            $moduleName,
            $actionName,
            $recordIds,
            $meta
        );
    }

    /** @return array<string, mixed>|null */
    public function findByDownloadHash(string $hash, ?AppTier $tier = null): ?array
    {
        if ($this->repository === null || preg_match('/^[a-f\d]{64}$/i', $hash) !== 1) {
            return null;
        }
        $effectiveTier = $tier ?? $this->resolveActiveTier();

        return $this->repository->findByDownloadHash($effectiveTier->prefix(), $hash);
    }

    /**
     * Atomically records a file download event inside a `SELECT ... FOR UPDATE` transaction.
     *
     * @return array<string, mixed>|null
     */
    public function recordDownload(string $hash, int $userId, ?AppTier $tier = null): ?array
    {
        if ($this->repository === null || preg_match('/^[a-f\d]{64}$/i', $hash) !== 1) {
            return null;
        }
        $effectiveTier = $tier ?? $this->resolveActiveTier();

        return $this->repository->recordDownloadAtomically($effectiveTier->prefix(), $hash, $userId);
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
        $raw = $this->baseStorageRoot ?? (dirname(__DIR__, 5) . '/storage/tiers');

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
