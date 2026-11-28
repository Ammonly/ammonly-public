<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Preference\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Preference\Domain\Model\PreferenceScope;
use App\Core\Preference\Domain\Model\UserPreference;

/**
 * Domain Repository Contract for User Preferences persistence.
 *
 * @package App\Core\Preference\Domain\Repository
 */
interface UserPreferenceRepositoryInterface
{
    /**
     * Saves or updates a user preference.
     *
     * @param UserPreference $preference The preference aggregate to persist.
     * @return void
     */
    public function save(UserPreference $preference): void;

    /**
     * Finds a preference value for an exact scope coordinate.
     *
     * @param PreferenceScope $scope Target scope coordinate.
     * @param string          $key   Preference key name.
     * @return mixed Found preference value or null if not set.
     */
    public function findValue(PreferenceScope $scope, string $key): mixed;

    /**
     * Retrieves all preferences matching a given user and optional module.
     *
     * @param int         $userId            Target user ID.
     * @param string|null $moduleName        Optional module filter.
     * @param string|null $deviceFingerprint Optional device fingerprint filter.
     * @return array<string, mixed> Key-value map of preferences.
     */
    public function findAllByUser(int $userId, ?string $moduleName = null, ?string $deviceFingerprint = null): array;

    /**
     * Deletes user preferences by scope and optional key.
     *
     * @param PreferenceScope $scope Scope defining target user/device/module.
     * @param string|null     $key   Optional key to delete (null deletes all within scope).
     * @return int Number of deleted records.
     */
    public function deleteByScope(PreferenceScope $scope, ?string $key = null): int;

    /**
     * Bulk deletes preferences for multiple user IDs.
     *
     * @param list<int> $userIds List of user primary keys.
     * @return int Number of deleted records.
     */
    public function deleteByUserIds(array $userIds): int;
}
