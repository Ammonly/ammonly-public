<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for resolving Storefront `guest_shop` API account bindings and customer profile tuples.
 *
 * @package App\Modules\Cms\Start\Settings\Domain\Repository
 */
interface CmsGuestBindingRepositoryInterface
{
    /**
     * Checks whether `s_core_profile_actions` exists and contains seeded storefront action capabilities.
     */
    public function hasSeededShopProfileActions(): bool;

    /**
     * Checks whether `s_core_access_modules` exists on the database connection.
     */
    public function hasShopAccessModulesTable(): bool;

    /**
     * Checks whether `s_core_api_key_records` exists on the database connection.
     */
    public function hasShopApiKeysTable(): bool;

    /**
     * Fetches the active or blocked `guest_shop` row from `s_core_api_key_records`, or `null` if unconfigured.
     *
     * @return array<string, mixed>|null
     */
    public function fetchGuestApiKeyRow(): ?array;

    /**
     * Resolves `(profile_id, access_id)` for a storefront user from `s_mod_users_records`.
     *
     * @return array{0: int, 1: int}
     */
    public function findShopUserProfileAndAccess(int $userId, int $defaultProfileId): array;
}
