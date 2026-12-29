<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\Updates\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Domain\Model\SystemPatchRecordDto;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
use App\Core\Updater\Dto\StagedHotfixPreviewDto;
use App\Core\Updater\Dto\StagedUpdatePreviewDto;

/**
 * Contract for managing per-tier manual ZIP updates (List 1), versionless hotfixes via ZIP/URL (List 2),
 * installation serial numbers, and audit history.
 *
 * @package App\Modules\Panel\Server\Updates\Domain\Contract
 */
interface SystemUpdatesServiceInterface
{
    /**
     * Returns summary cards for all 4 independent tier installations (`panel`, `helpdesk`, `crm`, `shop`).
     *
     * @return array<string, array{
     *     tier: string,
     *     name: string,
     *     prefix: string,
     *     icon: string,
     *     current_version: string,
     *     serial_number: string,
     *     installed_at: ?string,
     *     updates_count: int,
     *     active_hotfixes_count: int
     * }>
     */
    public function getAllTierCards(): array;

    /**
     * Returns detailed system identity, serial number, version state, keyring status, and pre-update check for a tier.
     *
     * @return array<string, mixed>
     */
    public function getTierOverview(AppTier $tier): array;

    /**
     * Returns paginated installation and release update history for a specific tier (`{prefix}core_system_version`).
     *
     * @return array{items: list<SystemVersionRecordDto>, total: int, page: int, per_page: int}
     */
    public function listHistory(AppTier $tier, int $page = 1, int $perPage = 25): array;

    /**
     * Finds a single release update history record for a specific tier.
     */
    public function findHistoryEntry(AppTier $tier, int $id): ?SystemVersionRecordDto;

    /**
     * Step 1 (List 1 — ZIP): Stages and inspects an uploaded release `.zip` package for the target tier.
     */
    public function inspectUploadedPackage(
        AppTier $tier,
        string $uploadedZipPath,
        string $clientFilename,
        int $actorId,
    ): StagedUpdatePreviewDto;

    /**
     * Step 1 (List 1 — HTTPS URL): Downloads over SSRF-pinned HTTPS (<= 100 MB) and inspects a release `.zip`.
     */
    public function inspectRemoteReleaseUrl(
        AppTier $tier,
        string $url,
        int $actorId,
        ?string $expectedSha256 = null,
    ): StagedUpdatePreviewDto;

    /**
     * Step 2 (List 1): Executes atomic release replacement, declarative schema sync, and version recording.
     *
     * @return array<string, mixed>
     */
    public function applyStagedUpdate(
        AppTier $tier,
        string $stagingToken,
        int $actorId,
        string $appliedBy,
        bool $deferFinalize = false,
    ): array;

    /**
     * Appends one binary chunk of a large `.zip` archive and runs Step 1 inspection once the final chunk arrives.
     *
     * @return array<string, mixed>
     */
    public function appendAndInspectChunk(
        AppTier $tier,
        string $uploadId,
        int $chunkIndex,
        int $totalChunks,
        string $clientFilename,
        string $chunkTempPath,
        int $actorId,
    ): array;

    /**
     * Step 2b: Finalizes declarative database schema sync and cache rebuild in an isolated HTTP request.
     *
     * @return array<string, mixed>
     */
    public function finalizeStagedUpdate(
        AppTier $tier,
        string $finalizeToken,
        int $actorId,
    ): array;

    /**
     * Cancels and deletes an unconfirmed staged update or hotfix package bound to the given actor and tier.
     */
    public function discardStagedPackage(AppTier $tier, string $stagingToken, int $actorId): bool;

    /**
     * Returns paginated manual hotfix history (List 2) for a specific tier (`{prefix}core_system_patches`).
     *
     * @return array{items: list<SystemPatchRecordDto>, total: int, page: int, per_page: int}
     */
    public function listHotfixes(AppTier $tier, int $page = 1, int $perPage = 25): array;

    /**
     * Finds a single manual hotfix record (including execution log and touched files) for a specific tier.
     */
    public function findHotfixEntry(AppTier $tier, int $id): ?SystemPatchRecordDto;

    /**
     * Step 1 (List 2 — ZIP): Stages and inspects a versionless manual hotfix `.zip` upload.
     */
    public function inspectUploadedHotfix(
        AppTier $tier,
        string $uploadedZipPath,
        string $clientFilename,
        int $actorId,
    ): StagedHotfixPreviewDto;

    /**
     * Step 1 (List 2 — HTTPS URL): Downloads over SSRF-pinned HTTPS and inspects a remote hotfix `.zip`.
     */
    public function inspectRemoteHotfixUrl(
        AppTier $tier,
        string $url,
        int $actorId,
        ?string $expectedSha256 = null,
    ): StagedHotfixPreviewDto;

    /**
     * Step 2 (List 2): Applies a staged versionless hotfix without altering the installed system version.
     *
     * @return array<string, mixed>
     */
    public function applyStagedHotfix(
        AppTier $tier,
        string $stagingToken,
        int $actorId,
        string $appliedBy,
    ): array;

    /**
     * Verifies on-disk SHA-256 integrity (`dm-verity`) against the installed release manifest and active hotfixes.
     *
     * @return array<string, mixed>
     */
    public function verifyIntegrity(AppTier $tier): array;
}
