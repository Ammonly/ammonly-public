<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Rich metadata catalog repository contract for system settings management UI.
 *
 * Kept segregated from SettingsRepositoryInterface (ISP) so lightweight key-value consumers
 * and existing unit test mocks remain unaffected.
 *
 * @package App\Core\Settings\Domain\Repository
 */
interface SettingsCatalogRepositoryInterface
{
    /**
     * Lists all active setting parameter records with category and type metadata for a tier prefix.
     *
     * @param string $tablePrefix Validated tier table prefix ('p_', 'h_', 'c_', 's_').
     * @return list<array<string, mixed>>
     */
    public function listCatalog(string $tablePrefix): array;

    /**
     * Finds a single active setting record with metadata by its unique key.
     *
     * @param string $key         Setting key identifier.
     * @param string $tablePrefix Validated tier table prefix.
     * @return array<string, mixed>|null
     */
    public function findRecordByKey(string $key, string $tablePrefix): ?array;

    /**
     * Updates the persisted string value and timestamp of an existing setting key.
     *
     * @param string $key         Setting key identifier.
     * @param string $value       Validated normalized value.
     * @param string $tablePrefix Validated tier table prefix.
     * @return bool True when query succeeded.
     */
    public function updateRecordValue(string $key, string $value, string $tablePrefix): bool;
}
