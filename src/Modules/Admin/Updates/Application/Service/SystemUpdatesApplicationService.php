<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\TierPhysicalTableSynchronizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Domain\Model\SystemPatchRecordDto;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Domain\Service\SystemSerialNumberGenerator;
use App\Core\Updater\Dto\StagedHotfixPreviewDto;
use App\Core\Updater\Dto\StagedUpdatePreviewDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Infrastructure\Repository\SqlSystemPatchRepository;
use App\Core\Updater\Infrastructure\Repository\SqlSystemVersionRepository;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Service\ChunkedUpdateUploadService;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use App\Core\Updater\Service\FileIntegrityVerifierService;
use App\Core\Updater\Service\HotfixManagerService;
use App\Core\Updater\Service\PostUpdateFinalizerService;
use App\Core\Updater\Service\PreUpdateCheckService;
use App\Core\Updater\Service\RemotePatchFetcherService;
use App\Core\Updater\Service\StagedPackageInspectorService;
use App\Core\Updater\Service\SystemVersionBaselineRepairService;
use App\Core\Updater\Service\TwoPhaseUpdateCoordinatorService;
use App\Core\Updater\Service\UpdateManagerService;
use App\Core\Updater\Service\UpdateReadinessDiagnosticsService;
use App\Core\Updater\Service\UpdateStatePersistenceService;
use App\Modules\Admin\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Admin\Updates\Infrastructure\Repository\SqlTierSerialNumberRepository;
use PDO;

/**
 * Application service orchestrating per-tier release updates (List 1) and manual versionless hotfixes (List 2).
 */
final readonly class SystemUpdatesApplicationService implements SystemUpdatesServiceInterface
{
    public function __construct(
        private string $projectRoot,
        private ?PDO $pdo = null,
        private ?PDO $schemaAdminPdo = null,
        private SystemSerialNumberGenerator $serialGenerator = new SystemSerialNumberGenerator(),
        private ?KeyRingInterface $keyRingOverride = null,
        private bool $requireSignature = true,
        private ?RemotePatchFetcherService $remoteFetcherOverride = null,
    ) {
    }

    public function getAllTierCards(): array
    {
        $cards = [];
        $baseVer = SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
        foreach (AppTier::cases() as $tier) {
            $repo = $this->createTierVersionRepo($tier);
            $patchRepo = $this->createTierPatchRepo($tier);
            $latest = $repo?->findLatestInstalled();
            $history = $repo?->listHistory(1, 1);
            $cards[$tier->value] = [
                'tier'                  => $tier->value,
                'name'                  => $tier->displayName(),
                'prefix'                => $tier->prefix(),
                'icon'                  => $tier->iconClass(),
                'current_version'       => $latest !== null ? $latest->version : $baseVer,
                'serial_number'         => $this->resolveOrInitializeTierSerial($tier),
                'installed_at'          => $latest?->installedAt,
                'updates_count'         => $history !== null ? $history['total'] : 0,
                'active_hotfixes_count' => $patchRepo !== null ? $patchRepo->countActivePatches() : 0,
            ];
        }

        return $cards;
    }

    public function getTierOverview(AppTier $tier): array
    {
        $latest = $this->createTierVersionRepo($tier)?->findLatestInstalled();
        $patchRepo = $this->createTierPatchRepo($tier);
        $activeHotfixes = $patchRepo !== null ? $patchRepo->countActivePatches() : 0;
        $serial = $this->resolveOrInitializeTierSerial($tier);
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $envReport = (new PreUpdateCheckService($this->projectRoot, '8.4.0', pdo: $effectivePdo))->checkEnvironment();
        $keyRing = $this->resolveKeyRingSafe();
        $activeKeyIds = [];
        foreach ($keyRing?->getAllKeys() ?? [] as $entry) {
            if ($entry->isActive() && !$entry->isRevoked()) {
                $activeKeyIds[] = $entry->keyId;
            }
        }
        $currentVer = $latest !== null ? $latest->version : SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION;
        $diagnostics = (new UpdateReadinessDiagnosticsService(
            $this->projectRoot, $effectivePdo, $keyRing, $this->requireSignature
        ))->evaluate($tier, $currentVer, $activeHotfixes);

        return [
            'tier'                  => $tier->value,
            'tier_id'               => $tier->tierId(),
            'tier_name'             => $tier->displayName(),
            'tier_prefix'           => $tier->prefix(),
            'tier_icon'             => $tier->iconClass(),
            'current_version'       => $currentVer,
            'current_epoch'         => $latest !== null ? $latest->epoch : 1,
            'active_hotfixes_count' => $activeHotfixes,
            'last_installed_at'     => $latest?->installedAt,
            'last_applied_by'       => $latest?->appliedBy,
            'serial_number'         => $serial,
            'serial_valid'          => $this->serialGenerator->isValid($serial),
            'environment_report'    => $envReport,
            'diagnostics'           => $diagnostics,
            'signing_keys'          => $activeKeyIds,
            'upload_limits'         => [
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'post_max_size'       => (string) ini_get('post_max_size'),
            ],
        ];
    }

    public function listHistory(AppTier $tier, int $page = 1, int $perPage = 25): array
    {
        $repo = $this->createTierVersionRepo($tier);

        return $repo !== null
            ? $repo->listHistory($page, $perPage)
            : ['items' => [], 'total' => 0, 'page' => max(1, $page), 'per_page' => min(100, max(1, $perPage))];
    }

    public function findHistoryEntry(AppTier $tier, int $id): ?SystemVersionRecordDto
    {
        return $this->createTierVersionRepo($tier)?->findById($id);
    }

    public function inspectUploadedPackage(
        AppTier $tier, string $uploadedZipPath, string $clientFilename, int $actorId,
    ): StagedUpdatePreviewDto {
        return $this->createPackageInspector($tier)
            ->inspectUploadedArchive($uploadedZipPath, $clientFilename, $actorId, $tier);
    }

    public function inspectRemoteReleaseUrl(
        AppTier $tier, string $url, int $actorId, ?string $expectedSha256 = null,
    ): StagedUpdatePreviewDto {
        $baseFetcher = $this->remoteFetcherOverride ?? new RemotePatchFetcherService(
            $this->projectRoot,
            $this->resolveConfiguredAllowedPatchHosts(),
            RemotePatchFetcherService::MAX_RELEASE_BYTES
        );
        $fetched = $baseFetcher->withMaxBytes(RemotePatchFetcherService::MAX_RELEASE_BYTES)
            ->fetchToTempArchive($url, $expectedSha256);
        try {
            return $this->createPackageInspector($tier)->inspectUploadedArchive(
                $fetched['temp_path'], $fetched['filename'], $actorId, $tier, 'remote_url', $fetched['sanitized_url']
            );
        } finally {
            if (is_file($fetched['temp_path'])) {
                @unlink($fetched['temp_path']);
            }
        }
    }

    public function applyStagedUpdate(
        AppTier $tier, string $stagingToken, int $actorId, string $appliedBy, bool $deferFinalize = false,
    ): array {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $keyRing = $this->resolveKeyRingOrThrow();
        $finalizer = $this->createFinalizer($effectivePdo, $tier);
        if ($deferFinalize) {
            return (new TwoPhaseUpdateCoordinatorService(
                $this->projectRoot, $keyRing, $this->requireSignature, $effectivePdo, $finalizer
            ))->prepareAndSwapFiles($stagingToken, $actorId, $appliedBy, $tier);
        }
        $manager = new UpdateManagerService(
            projectRoot: $this->projectRoot, keyRing: $keyRing, requireSignature: $this->requireSignature,
            pdo: $effectivePdo, postUpdateFinalizer: $finalizer, requireDetachedEnvelope: false, targetTier: $tier
        );
        $result = $manager->applyStagedToken($stagingToken, $actorId, $appliedBy, null, $tier);
        $result['tier'] = $tier->value;

        return $result;
    }

    public function appendAndInspectChunk(
        AppTier $tier, string $uploadId, int $chunkIndex, int $totalChunks,
        string $clientFilename, string $chunkTempPath, int $actorId,
    ): array {
        $chunkRes = (new ChunkedUpdateUploadService($this->projectRoot))->appendChunkFromFile(
            $uploadId, $chunkIndex, $totalChunks, $clientFilename, $actorId, $chunkTempPath
        );
        if (!$chunkRes['complete'] || $chunkRes['assembled_path'] === null) {
            return $chunkRes;
        }
        $assembledPath = $chunkRes['assembled_path'];
        try {
            $preview = $this->inspectUploadedPackage($tier, $assembledPath, $clientFilename, $actorId);

            return array_merge($preview->toArray(), ['complete' => true, 'upload_id' => $chunkRes['upload_id']]);
        } finally {
            if (is_file($assembledPath)) {
                @unlink($assembledPath);
            }
        }
    }

    public function finalizeStagedUpdate(AppTier $tier, string $finalizeToken, int $actorId): array
    {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;

        return (new TwoPhaseUpdateCoordinatorService(
            $this->projectRoot, $this->resolveKeyRingOrThrow(), $this->requireSignature,
            $effectivePdo, $this->createFinalizer($effectivePdo, $tier)
        ))->finalizePendingUpdate($finalizeToken, $actorId, $tier);
    }

    public function discardStagedPackage(AppTier $tier, string $stagingToken, int $actorId): bool
    {
        return (new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier))
            ->discardStagedToken($stagingToken, $actorId);
    }

    public function listHotfixes(AppTier $tier, int $page = 1, int $perPage = 25): array
    {
        $repo = $this->createTierPatchRepo($tier);

        return $repo !== null
            ? $repo->listPatches($page, $perPage)
            : ['items' => [], 'total' => 0, 'page' => max(1, $page), 'per_page' => min(100, max(1, $perPage))];
    }

    public function findHotfixEntry(AppTier $tier, int $id): ?SystemPatchRecordDto
    {
        return $this->createTierPatchRepo($tier)?->findById($id);
    }

    public function inspectUploadedHotfix(
        AppTier $tier, string $uploadedZipPath, string $clientFilename, int $actorId,
    ): StagedHotfixPreviewDto {
        return $this->createHotfixManager($tier)
            ->inspectArchive($uploadedZipPath, $clientFilename, $actorId, 'manual_zip', $clientFilename, $tier);
    }

    public function inspectRemoteHotfixUrl(
        AppTier $tier, string $url, int $actorId, ?string $expectedSha256 = null,
    ): StagedHotfixPreviewDto {
        $fetcher = $this->remoteFetcherOverride
            ?? new RemotePatchFetcherService($this->projectRoot, $this->resolveConfiguredAllowedPatchHosts());
        $fetched = $fetcher->fetchToTempArchive($url, $expectedSha256);
        try {
            return $this->createHotfixManager($tier)->inspectArchive(
                $fetched['temp_path'], $fetched['filename'], $actorId, 'remote_url', $fetched['sanitized_url'], $tier
            );
        } finally {
            if (is_file($fetched['temp_path'])) {
                @unlink($fetched['temp_path']);
            }
        }
    }

    public function applyStagedHotfix(AppTier $tier, string $stagingToken, int $actorId, string $appliedBy): array
    {
        $result = $this->createHotfixManager($tier)->applyStagedToken($stagingToken, $actorId, $appliedBy, $tier);
        $result['tier'] = $tier->value;

        return $result;
    }

    public function verifyIntegrity(AppTier $tier): array
    {
        return (new FileIntegrityVerifierService($this->projectRoot, $this->schemaAdminPdo ?? $this->pdo))
            ->verify($tier);
    }

    private function createPackageInspector(AppTier $tier): StagedPackageInspectorService
    {
        return new StagedPackageInspectorService(
            projectRoot: $this->projectRoot, keyRing: $this->resolveKeyRingOrThrow(),
            pdo: $this->schemaAdminPdo ?? $this->pdo, requireSignature: $this->requireSignature, targetTier: $tier
        );
    }

    private function createHotfixManager(AppTier $tier): HotfixManagerService
    {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;

        return new HotfixManagerService(
            projectRoot: $this->projectRoot, keyRing: $this->resolveKeyRingOrThrow(), pdo: $effectivePdo,
            requireSignature: $this->requireSignature,
            postUpdateFinalizer: $this->createFinalizer($effectivePdo, $tier), targetTier: $tier
        );
    }

    private function createFinalizer(?PDO $effectivePdo, AppTier $tier): ?PostUpdateFinalizerService
    {
        return $effectivePdo !== null
            ? new PostUpdateFinalizerService(
                projectRoot: $this->projectRoot, pdo: $effectivePdo,
                schemaSynchronizer: new DeclarativeSchemaSynchronizer($effectivePdo, $this->projectRoot),
                tierSynchronizer: new TierPhysicalTableSynchronizer(), publishModuleAssets: true, profile: $tier->value
            )
            : null;
    }

    /** @return list<string> */
    private function resolveConfiguredAllowedPatchHosts(): array
    {
        return $this->createTierPatchRepo(AppTier::from('panel'))?->resolveAllowedRemoteHosts() ?? [];
    }

    private function createTierVersionRepo(AppTier $tier): ?SqlSystemVersionRepository
    {
        $pdo = $this->schemaAdminPdo ?? $this->pdo;
        if ($pdo === null) {
            return null;
        }
        $verTable = $tier->prefix() . 'core_system_version';
        if (!SystemVersionBaselineRepairService::hasInitialInstallRow($pdo, $verTable)) {
            (new SystemVersionBaselineRepairService())->ensureInitialInstallBaseline(
                $pdo, $this->projectRoot, $tier->prefix(), $tier->value
            );
        }

        return new SqlSystemVersionRepository($pdo, $tier->prefix());
    }

    private function createTierPatchRepo(AppTier $tier): ?SqlSystemPatchRepository
    {
        $pdo = $this->schemaAdminPdo ?? $this->pdo;

        return $pdo !== null ? new SqlSystemPatchRepository($pdo, $tier->prefix()) : null;
    }

    private function resolveOrInitializeTierSerial(AppTier $tier): string
    {
        return (new SqlTierSerialNumberRepository($this->schemaAdminPdo ?? $this->pdo, $this->serialGenerator))
            ->resolveOrCreate($tier);
    }

    private function resolveKeyRingSafe(): ?KeyRingInterface
    {
        if ($this->keyRingOverride !== null) {
            return $this->keyRingOverride;
        }
        $path = $this->projectRoot . '/config/updater/keyring.json';
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $raw = (string) file_get_contents($path);
        $decoded = json_validate($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? JsonFileKeyRing::fromArray($decoded) : null;
    }

    private function resolveKeyRingOrThrow(): ?KeyRingInterface
    {
        if (!$this->requireSignature) {
            return $this->resolveKeyRingSafe();
        }
        $keyRing = $this->resolveKeyRingSafe();
        if ($keyRing === null || $keyRing->getAllKeys() === []) {
            throw new UpdaterException(
                'Trusted Ed25519 release keyring (config/updater/keyring.json) is missing or contains no active keys.'
            );
        }

        return $keyRing;
    }
}
