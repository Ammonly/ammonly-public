<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Installer\Service\TierPhysicalTableSynchronizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Contract\KeyRingInterface;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
use App\Core\Updater\Domain\Repository\SystemVersionRepositoryInterface;
use App\Core\Updater\Domain\Service\SystemSerialNumberGenerator;
use App\Core\Updater\Dto\StagedUpdatePreviewDto;
use App\Core\Updater\Exception\UpdaterException;
use App\Core\Updater\Infrastructure\Repository\SqlSystemVersionRepository;
use App\Core\Updater\Security\KeyRing\JsonFileKeyRing;
use App\Core\Updater\Service\DeclarativeSchemaSynchronizer;
use App\Core\Updater\Service\ChunkedUpdateUploadService;
use App\Core\Updater\Service\PostUpdateFinalizerService;
use App\Core\Updater\Service\PreUpdateCheckService;
use App\Core\Updater\Service\StagedPackageInspectorService;
use App\Core\Updater\Service\TwoPhaseUpdateCoordinatorService;
use App\Core\Updater\Service\UpdateManagerService;
use App\Core\Updater\Service\UpdateStatePersistenceService;
use App\Modules\Admin\Updates\Domain\Contract\SystemUpdatesServiceInterface;
use App\Modules\Admin\Updates\Infrastructure\Repository\SqlTierSerialNumberRepository;
use PDO;

/**
 * Application service orchestrating per-tier manual ZIP inspection, atomic installation, serial numbers, and history.
 *
 * @package App\Modules\Admin\Updates\Application\Service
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
    ) {
    }

    public function getAllTierCards(): array
    {
        $cards = [];
        foreach (AppTier::cases() as $tier) {
            $repo = $this->createTierVersionRepo($tier);
            $latest = $repo?->findLatestInstalled();
            $history = $repo?->listHistory(1, 1);
            $cards[$tier->value] = [
                'tier'            => $tier->value,
                'name'            => $tier->displayName(),
                'prefix'          => $tier->prefix(),
                'icon'            => $tier->iconClass(),
                'current_version' => $latest !== null
                    ? $latest->version
                    : SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION,
                'serial_number'   => $this->resolveOrInitializeTierSerial($tier),
                'installed_at'    => $latest?->installedAt,
                'updates_count'   => $history !== null ? $history['total'] : 0,
            ];
        }

        return $cards;
    }

    public function getTierOverview(AppTier $tier): array
    {
        $repo = $this->createTierVersionRepo($tier);
        $latest = $repo?->findLatestInstalled();
        $serial = $this->resolveOrInitializeTierSerial($tier);
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $checker = new PreUpdateCheckService($this->projectRoot, '8.4.0', pdo: $effectivePdo);
        $envReport = $checker->checkEnvironment();
        $keyRing = $this->resolveKeyRingSafe();
        $activeKeyIds = [];
        if ($keyRing !== null) {
            foreach ($keyRing->getAllKeys() as $entry) {
                if ($entry->isActive() && !$entry->isRevoked()) {
                    $activeKeyIds[] = $entry->keyId;
                }
            }
        }

        return [
            'tier'               => $tier->value,
            'tier_id'            => $tier->tierId(),
            'tier_name'          => $tier->displayName(),
            'tier_prefix'        => $tier->prefix(),
            'tier_icon'          => $tier->iconClass(),
            'current_version'    => $latest !== null
                ? $latest->version
                : SystemVersionRepositoryInterface::INITIAL_BASELINE_VERSION,
            'current_epoch'      => $latest !== null ? $latest->epoch : 1,
            'last_installed_at'  => $latest?->installedAt,
            'last_applied_by'    => $latest?->appliedBy,
            'serial_number'      => $serial,
            'serial_valid'       => $this->serialGenerator->isValid($serial),
            'environment_report' => $envReport,
            'signing_keys'       => $activeKeyIds,
            'upload_limits'      => [
                'upload_max_filesize' => (string) ini_get('upload_max_filesize'),
                'post_max_size'       => (string) ini_get('post_max_size'),
            ],
        ];
    }

    public function listHistory(AppTier $tier, int $page = 1, int $perPage = 25): array
    {
        $repo = $this->createTierVersionRepo($tier);
        if ($repo === null) {
            return ['items' => [], 'total' => 0, 'page' => max(1, $page), 'per_page' => min(100, max(1, $perPage))];
        }

        return $repo->listHistory($page, $perPage);
    }

    public function findHistoryEntry(AppTier $tier, int $id): ?SystemVersionRecordDto
    {
        return $this->createTierVersionRepo($tier)?->findById($id);
    }

    public function inspectUploadedPackage(
        AppTier $tier,
        string $uploadedZipPath,
        string $clientFilename,
        int $actorId,
    ): StagedUpdatePreviewDto {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $keyRing = $this->resolveKeyRingOrThrow();
        $inspector = new StagedPackageInspectorService(
            projectRoot: $this->projectRoot,
            keyRing: $keyRing,
            pdo: $effectivePdo,
            requireSignature: $this->requireSignature,
            targetTier: $tier
        );

        return $inspector->inspectUploadedArchive($uploadedZipPath, $clientFilename, $actorId, $tier);
    }

    public function applyStagedUpdate(
        AppTier $tier,
        string $stagingToken,
        int $actorId,
        string $appliedBy,
        bool $deferFinalize = false,
    ): array {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $keyRing = $this->resolveKeyRingOrThrow();
        $finalizer = $this->createPostUpdateFinalizer($effectivePdo, $tier);

        if ($deferFinalize) {
            $coordinator = new TwoPhaseUpdateCoordinatorService(
                projectRoot: $this->projectRoot,
                keyRing: $keyRing,
                requireSignature: $this->requireSignature,
                pdo: $effectivePdo,
                postUpdateFinalizer: $finalizer
            );

            return $coordinator->prepareAndSwapFiles($stagingToken, $actorId, $appliedBy, $tier);
        }

        $manager = new UpdateManagerService(
            projectRoot: $this->projectRoot,
            keyRing: $keyRing,
            requireSignature: $this->requireSignature,
            pdo: $effectivePdo,
            postUpdateFinalizer: $finalizer,
            requireDetachedEnvelope: false,
            targetTier: $tier
        );

        $result = $manager->applyStagedToken($stagingToken, $actorId, $appliedBy, null, $tier);
        $result['tier'] = $tier->value;

        return $result;
    }

    public function appendAndInspectChunk(
        AppTier $tier,
        string $uploadId,
        int $chunkIndex,
        int $totalChunks,
        string $clientFilename,
        string $chunkTempPath,
        int $actorId,
    ): array {
        $uploader = new ChunkedUpdateUploadService($this->projectRoot);
        $chunkRes = $uploader->appendChunkFromFile(
            $uploadId,
            $chunkIndex,
            $totalChunks,
            $clientFilename,
            $actorId,
            $chunkTempPath
        );
        if (!$chunkRes['complete'] || $chunkRes['assembled_path'] === null) {
            return $chunkRes;
        }

        $assembledPath = $chunkRes['assembled_path'];
        try {
            $preview = $this->inspectUploadedPackage($tier, $assembledPath, $clientFilename, $actorId);

            return array_merge($preview->toArray(), [
                'complete' => true,
                'upload_id' => $chunkRes['upload_id'],
            ]);
        } finally {
            if (is_file($assembledPath)) {
                @unlink($assembledPath);
            }
        }
    }

    public function finalizeStagedUpdate(
        AppTier $tier,
        string $finalizeToken,
        int $actorId,
    ): array {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $keyRing = $this->resolveKeyRingOrThrow();
        $coordinator = new TwoPhaseUpdateCoordinatorService(
            projectRoot: $this->projectRoot,
            keyRing: $keyRing,
            requireSignature: $this->requireSignature,
            pdo: $effectivePdo,
            postUpdateFinalizer: $this->createPostUpdateFinalizer($effectivePdo, $tier)
        );

        return $coordinator->finalizePendingUpdate($finalizeToken, $actorId, $tier);
    }

    private function createPostUpdateFinalizer(?PDO $effectivePdo, AppTier $tier): ?PostUpdateFinalizerService
    {
        return $effectivePdo !== null
            ? new PostUpdateFinalizerService(
                projectRoot: $this->projectRoot,
                pdo: $effectivePdo,
                schemaSynchronizer: new DeclarativeSchemaSynchronizer($effectivePdo, $this->projectRoot),
                tierSynchronizer: new TierPhysicalTableSynchronizer(),
                publishModuleAssets: true,
                profile: $tier->value
            )
            : null;
    }

    public function discardStagedPackage(AppTier $tier, string $stagingToken, int $actorId): bool
    {
        $state = new UpdateStatePersistenceService($this->projectRoot, $this->pdo, null, $tier);

        return $state->discardStagedToken($stagingToken, $actorId);
    }

    private function createTierVersionRepo(AppTier $tier): ?SqlSystemVersionRepository
    {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;

        return $effectivePdo !== null ? new SqlSystemVersionRepository($effectivePdo, $tier->prefix()) : null;
    }

    private function resolveOrInitializeTierSerial(AppTier $tier): string
    {
        $effectivePdo = $this->schemaAdminPdo ?? $this->pdo;
        $repo = new SqlTierSerialNumberRepository($effectivePdo, $this->serialGenerator);

        return $repo->resolveOrCreate($tier);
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
