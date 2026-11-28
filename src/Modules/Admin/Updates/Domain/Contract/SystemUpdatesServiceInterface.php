<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\Updates\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
use App\Core\Updater\Dto\StagedUpdatePreviewDto;

/**
 * Contract for managing per-tier manual ZIP updates, installation serial numbers, and update history.
 *
 * @package App\Modules\Admin\Updates\Domain\Contract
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
     *     updates_count: int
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
     * Returns paginated installation and update history for a specific tier (`{prefix}core_system_version`).
     *
     * @return array{items: list<SystemVersionRecordDto>, total: int, page: int, per_page: int}
     */
    public function listHistory(AppTier $tier, int $page = 1, int $perPage = 25): array;

    /**
     * Finds a single update history record (including step-by-step execution log) for a specific tier.
     */
    public function findHistoryEntry(AppTier $tier, int $id): ?SystemVersionRecordDto;

    /**
     * Step 1: Stages and inspects an uploaded `.zip` package for the target tier without mutating live files/DB.
     */
    public function inspectUploadedPackage(
        AppTier $tier,
        string $uploadedZipPath,
        string $clientFilename,
        int $actorId,
    ): StagedUpdatePreviewDto;

    /**
     * Step 2: Executes atomic file replacement, declarative schema sync, and version recording for a staged token.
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
     * Cancels and deletes an unconfirmed staged update package bound to the given actor and tier.
     */
    public function discardStagedPackage(AppTier $tier, string $stagingToken, int $actorId): bool;
}
