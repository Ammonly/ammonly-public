<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Model\SyncProfile;

/**
 * Synchronization Profile Repository Contract.
 *
 * @package App\Core\Sync\Domain\Repository
 */
interface SyncProfileRepositoryInterface
{
    /**
     * Finds active synchronization profile by ID with associated module definitions.
     *
     * @param int $id Profile primary key ID.
     * @return SyncProfile|null
     */
    public function findById(int $id): ?SyncProfile;

    /**
     * Returns default active synchronization profile.
     *
     * @return SyncProfile|null
     */
    public function findDefaultProfile(): ?SyncProfile;

    /**
     * Lists all active synchronization profiles.
     *
     * @return list<SyncProfile>
     */
    public function findAllActive(): array;

    /**
     * Clears cached profile definitions and active profile maps.
     *
     * @param int|null $profileId Specific profile ID to invalidate or null for all.
     */
    public function invalidateCache(?int $profileId = null): void;
}
