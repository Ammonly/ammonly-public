<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Installer\Service\TierPhysicalTableSynchronizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Domain\Model\SystemPatchRecordDto;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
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
use App\Modules\Panel\Server\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Panel\Server\Updates\Infrastructure\Repository\SqlTierSerialNumberRepository;
use PDO;

/**
 * Application service orchestrating per-tier release updates (List 1) and manual versionless hotfixes (List 2).
 */
final class SystemUpdatesApplicationService implements SystemUpdatesServiceInterface
{
    private RemoteTierUpdatesProxyService $remoteProxy;

    public function __construct(
        private readonly string $projectRoot,
        private readonly ?PDO $pdo = null,
        private readonly ?PDO $schemaAdminPdo = null,
        private readonly SystemSerialNumberGenerator $serialGenerator = new SystemSerialNumberGenerator(),
        private readonly ?KeyRingInterface $keyRingOverride = null,
        private readonly bool $requireSignature = true,
        private readonly ?RemotePatchFetcherService $remoteFetcherOverride = null,
    ) {
        $this->remoteProxy = new RemoteTierUpdatesProxyService($this->projectRoot, $this->pdo);
    }

    public function withRemoteProxy(RemoteTierUpdatesProxyService $proxy): self
    {
        $clone = clone $this;
        $clone->remoteProxy = $proxy;
        return $clone;
    }
    public function getAllTierCards(): array
    {
        $cards = [];
        foreach ($this->remoteProxy->listInstalledTierTopologies() as $dto) {
            $tier = AppTier::tryFromProfile($dto->code) ?? AppTier::tryFromTierId($dto->tierId);
            if ($tier === null || $this->remoteProxy->shouldProxyOverClusterApi($tier, $dto)) {
                $cards[$dto->code] = $this->remoteProxy->buildCustomOrRemoteTierCard($dto);
                continue;
            }
            $repo = $this->createTierVersionRepo($tier);
            $latest = $repo?->findLatestInstalled();
            $history = $repo?->listHistory(1, 1);
            $cards[$tier->value] = [
                'tier' => $tier->value, 'name' => $dto->name !== '' ? $dto->name : $tier->displayName(),
                'prefix' => $tier->prefix(), 'icon' => $tier->iconClass(), 'current_version' => $latest?->version,
                'serial_number' => $this->resolveOrInitializeTierSerial($tier), 'installed_at' => $latest?->installedAt,
                'updates_count' => $history !== null ? $history['total'] : 0,
                'active_hotfixes_count' => $this->createTierPatchRepo($tier)?->countActivePatches() ?? 0,
                'topology_mode' => 'local', 'connection_status' => 'online',
            ];
        }
        return $cards;
    }

    public function getTierOverview(AppTier $tier): array
    {
        $dto = $this->remoteProxy->findTierTopology($tier);
        if ($this->remoteProxy->isTierUninstalled($tier, $dto)) {
            return $this->remoteProxy->buildOfflineOverview($tier, 'unpaired', 'Tier is not installed or paired.');
        }
        if ($this->remoteProxy->shouldProxyOverClusterApi($tier, $dto)) {
            return $this->remoteProxy->fetchRemoteOverview($tier);
        }

        $latest = $this->createTierVersionRepo($tier)?->findLatestInstalled();
        $activeHotfixes = $this->createTierPatchRepo($tier)?->countActivePatches() ?? 0;
        $serial = $this->resolveOrInitializeTierSerial($tier);
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $envReport = (new PreUpdateCheckService($this->projectRoot, '8.6.0', pdo: $effectivePdo))->checkEnvironment();
        $keyRing = $this->resolveKeyRingSafe();
        $activeKeyIds = [];
        foreach ($keyRing?->getAllKeys() ?? [] as $entry) {
            if ($entry->isActive() && !$entry->isRevoked()) {
                $activeKeyIds[] = $entry->keyId;
            }
        }
        $currentVer = $latest?->version;
        $diagnostics = (new UpdateReadinessDiagnosticsService(
            $this->projectRoot, $effectivePdo, $keyRing, $this->requireSignature
        ))->evaluate($tier, $currentVer ?? 'unknown', $activeHotfixes);

        return [
            'tier' => $tier->value, 'tier_id' => $tier->tierId(), 'tier_name' => $tier->displayName(),
            'tier_prefix' => $tier->prefix(), 'tier_icon' => $tier->iconClass(),
            'current_version' => $currentVer, 'current_epoch' => $latest !== null ? $latest->epoch : 0,
            'active_hotfixes_count' => $activeHotfixes, 'last_installed_at' => $latest?->installedAt,
            'last_applied_by' => $latest?->appliedBy, 'serial_number' => $serial,
            'serial_valid' => $serial !== '' && $this->serialGenerator->isValid($serial),
            'topology_mode' => 'local', 'connection_status' => 'online',
            'environment_report' => $envReport, 'diagnostics' => $diagnostics, 'signing_keys' => $activeKeyIds,
            'upload_limits' => [
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'post_max_size' => (string) ini_get('post_max_size'),
            ],
        ];
    }

    public function listHistory(AppTier $tier, int $page = 1, int $perPage = 25): array
    {
        $dto = $this->remoteProxy->findTierTopology($tier);
        if ($this->remoteProxy->isTierUninstalled($tier, $dto)) {
            return $this->emptyPage($page, $perPage);
        }
        if ($this->remoteProxy->shouldProxyOverClusterApi($tier, $dto)) {
            return $this->remoteProxy->fetchRemoteHistory($tier, $page, $perPage);
        }
        return $this->createTierVersionRepo($tier)?->listHistory($page, $perPage) ?? $this->emptyPage($page, $perPage);
    }

    public function findHistoryEntry(AppTier $tier, int $id): ?SystemVersionRecordDto
    {
        $dto = $this->remoteProxy->findTierTopology($tier);
        if ($this->remoteProxy->isTierUninstalled($tier, $dto)) {
            return null;
        }
        return $this->remoteProxy->shouldProxyOverClusterApi($tier, $dto)
            ? $this->remoteProxy->fetchRemoteHistoryDetail($tier, $id)
            : $this->createTierVersionRepo($tier)?->findById($id);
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
        $base = $this->remoteFetcherOverride ?? new RemotePatchFetcherService(
            $this->projectRoot,
            $this->resolveConfiguredAllowedPatchHosts(),
            RemotePatchFetcherService::MAX_RELEASE_BYTES
        );
        $fetched = $base->withMaxBytes(RemotePatchFetcherService::MAX_RELEASE_BYTES)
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
        $pdo = $this->schemaAdminPdo ?? $this->pdo;
        $keyRing = $this->resolveKeyRingOrThrow();
        $finalizer = $this->createFinalizer($pdo, $tier);
        if ($deferFinalize) {
            return (new TwoPhaseUpdateCoordinatorService(
                $this->projectRoot, $keyRing, $this->requireSignature, $pdo, $finalizer
            ))->prepareAndSwapFiles($stagingToken, $actorId, $appliedBy, $tier);
        }
        $res = (new UpdateManagerService(
            projectRoot: $this->projectRoot, keyRing: $keyRing, requireSignature: $this->requireSignature,
            pdo: $pdo, postUpdateFinalizer: $finalizer, requireDetachedEnvelope: false, targetTier: $tier
        ))->applyStagedToken($stagingToken, $actorId, $appliedBy, null, $tier);
        $res['tier'] = $tier->value;
        return $res;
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
        $pdo = $this->schemaAdminPdo ?? $this->pdo;
        return (new TwoPhaseUpdateCoordinatorService(
            $this->projectRoot, $this->resolveKeyRingOrThrow(), $this->requireSignature,
            $pdo, $this->createFinalizer($pdo, $tier)
        ))->finalizePendingUpdate($finalizeToken, $actorId, $tier);
    }

    public function discardStagedPackage(AppTier $tier, string $stagingToken, int $actorId): bool
    {
        return (new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier))
            ->discardStagedToken($stagingToken, $actorId);
    }

    public function listHotfixes(AppTier $tier, int $page = 1, int $perPage = 25): array
    {
        $dto = $this->remoteProxy->findTierTopology($tier);
        if ($this->remoteProxy->isTierUninstalled($tier, $dto)) {
            return $this->emptyPage($page, $perPage);
        }
        if ($this->remoteProxy->shouldProxyOverClusterApi($tier, $dto)) {
            return $this->remoteProxy->fetchRemoteHotfixes($tier, $page, $perPage);
        }
        return $this->createTierPatchRepo($tier)?->listPatches($page, $perPage) ?? $this->emptyPage($page, $perPage);
    }

    /** @return array{items: list<never>, total: int, page: int, per_page: int} */
    private function emptyPage(int $page, int $perPage): array
    {
        return ['items' => [], 'total' => 0, 'page' => max(1, $page), 'per_page' => min(100, max(1, $perPage))];
    }

    public function findHotfixEntry(AppTier $tier, int $id): ?SystemPatchRecordDto
    {
        $dto = $this->remoteProxy->findTierTopology($tier);
        if ($this->remoteProxy->isTierUninstalled($tier, $dto)) {
            return null;
        }
        return $this->remoteProxy->shouldProxyOverClusterApi($tier, $dto)
            ? $this->remoteProxy->fetchRemoteHotfixDetail($tier, $id)
            : $this->createTierPatchRepo($tier)?->findById($id);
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
        $dto = $this->remoteProxy->findTierTopology($tier);
        if ($this->remoteProxy->isTierUninstalled($tier, $dto)) {
            return ['passed' => false, 'tier' => $tier->value, 'error' => 'Tier is not installed or paired.'];
        }
        if ($this->remoteProxy->shouldProxyOverClusterApi($tier, $dto)) {
            return $this->remoteProxy->verifyRemoteIntegrity($tier);
        }
        return (new FileIntegrityVerifierService(
            $this->projectRoot,
            $this->schemaAdminPdo ?? $this->pdo,
            keyRing: $this->resolveKeyRingSafe(),
            requireSignedBaseline: $this->requireSignature
        ))->verify($tier);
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
        $pdo = $this->schemaAdminPdo ?? $this->pdo;
        return new HotfixManagerService(
            projectRoot: $this->projectRoot, keyRing: $this->resolveKeyRingOrThrow(), pdo: $pdo,
            requireSignature: $this->requireSignature,
            postUpdateFinalizer: $this->createFinalizer($pdo, $tier), targetTier: $tier
        );
    }

    private function createFinalizer(?PDO $pdo, AppTier $tier): ?PostUpdateFinalizerService
    {
        return $pdo !== null ? new PostUpdateFinalizerService(
            projectRoot: $this->projectRoot, pdo: $pdo,
            schemaSynchronizer: new DeclarativeSchemaSynchronizer($pdo, $this->projectRoot),
            tierSynchronizer: new TierPhysicalTableSynchronizer(), publishModuleAssets: true, profile: $tier->value
        ) : null;
    }

    /** @return list<string> */
    private function resolveConfiguredAllowedPatchHosts(): array
    {
        return $this->createTierPatchRepo(AppTier::from('panel'))?->resolveAllowedRemoteHosts() ?? [];
    }

    private function createTierVersionRepo(AppTier $tier): ?SqlSystemVersionRepository
    {
        $pdo = $this->schemaAdminPdo ?? $this->pdo;
        $verTable = $tier->prefix() . 'core_system_version';
        if ($pdo === null || SqlTableSchemaHelper::getTableColumns($pdo, $verTable) === []) {
            return null;
        }
        if (!SystemVersionBaselineRepairService::hasInitialInstallRow($pdo, $verTable)) {
            (new SystemVersionBaselineRepairService())
                ->ensureInitialInstallBaseline($pdo, $this->projectRoot, $tier->prefix(), $tier->value);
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
        $keyRing = $this->resolveKeyRingSafe();
        if ($this->requireSignature && ($keyRing === null || $keyRing->getAllKeys() === [])) {
            throw new UpdaterException(
                'Trusted Ed25519 release keyring (config/updater/keyring.json) is missing or contains no active keys.'
            );
        }
        return $keyRing;
    }
}
