<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Updater\Domain\Model\SystemPatchRecordDto;

/**
 * Domain repository contract for the independent `{prefix}core_system_patches` manual hotfix registry.
 *
 * @package App\Core\Updater\Domain\Repository
 */
interface SystemPatchRepositoryInterface
{
    public function countActivePatches(): int;

    public function findById(int $id): ?SystemPatchRecordDto;

    /**
     * @return array{items: list<SystemPatchRecordDto>, total: int, page: int, per_page: int}
     */
    public function listPatches(int $page = 1, int $perPage = 25): array;

    /**
     * @param array<string, mixed> $entry
     */
    public function recordPatch(array $entry): int;

    public function updatePatchStatus(int $id, string $status, ?string $supersededByVersion = null): bool;

    /**
     * Marks active hotfixes as `superseded` when all of their touched files are covered by a newly installed release.
     *
     * @param list<string> $releaseTouchedFiles Normalized relative paths updated or deleted by the release.
     */
    public function markSupersededByRelease(string $releaseVersion, array $releaseTouchedFiles): int;
}
