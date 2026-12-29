<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Domain\Model\SystemVersionRecordDto;

/**
 * Domain repository contract for the single-source-of-truth `{prefix}core_system_version` registry.
 *
 * @package App\Core\Updater\Domain\Repository
 */
interface SystemVersionRepositoryInterface
{
    /**
     * Canonical single-source-of-truth codebase release version seeded into `{prefix}core_system_version`
     * when installing directly from source without an archive `manifest.json`.
     */
    public const string INITIAL_BASELINE_VERSION = '0.1.0';

    /**
     * Lowest installed system version eligible for automated in-place upgrades (`0.0.x` previews require fresh setup).
     */
    public const string MIN_SUPPORTED_UPGRADE_VERSION = '0.1.0';

    /**
     * Resolves the currently active installed system version (e.g. `'0.1.0'`), or `null` if uninitialized.
     */
    public function findCurrentVersion(): ?string;

    /**
     * Resolves the active installed system version with safe codebase baseline fallback prior to initial seeding.
     */
    public function getCurrentVersion(): string;

    /**
     * Resolves the highest monotonic anti-downgrade epoch among installed releases (defaults to `1`).
     */
    public function getCurrentEpoch(): int;

    /**
     * Fetches the most recent `status = 'installed'` record.
     */
    public function findLatestInstalled(): ?SystemVersionRecordDto;

    /**
     * Fetches a single version/update history entry by primary key (`special_access = 1`).
     */
    public function findById(int $id): ?SystemVersionRecordDto;

    /**
     * Returns paginated installation and update history ordered from newest to oldest (`id DESC`).
     *
     * @return array{items: list<SystemVersionRecordDto>, total: int, page: int, per_page: int}
     */
    public function listHistory(int $page = 1, int $perPage = 25): array;

    /**
     * Appends an installation or update history entry and optionally mirrors it to peer tier tables.
     *
     * @param array<string, mixed> $entry
     * @param list<string>         $mirrorPrefixes Optional extra tier table prefixes (e.g. `['t2_', 't3_']`).
     */
    public function recordEntry(array $entry, array $mirrorPrefixes = []): int;
}
