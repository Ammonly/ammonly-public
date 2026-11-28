<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Profile\Domain\Model\Profile;

/**
 * Profile Registry Interface.
 *
 * Contract for discovering, validating, and retrieving application installation profiles.
 *
 * @package App\Core\Profile\Domain\Repository
 */
interface ProfileRegistryInterface
{
    /**
     * Retrieves a profile by its unique machine name.
     *
     * @param string $name Profile machine name.
     * @return Profile|null Profile instance or null if not found.
     */
    public function get(string $name): ?Profile;

    /**
     * Checks if a profile exists by name.
     *
     * @param string $name Profile machine name.
     * @return bool True if profile exists.
     */
    public function has(string $name): bool;

    /**
     * Lists all registered profiles in the application.
     *
     * @return array<string, Profile> Map of profile name to Profile model.
     */
    public function all(): array;
}
