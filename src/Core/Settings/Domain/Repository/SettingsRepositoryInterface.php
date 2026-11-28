<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * System Settings Repository Contract (Domain Layer).
 *
 * Defines methods for accessing configuration parameters and platform settings.
 *
 * @package App\Core\Settings\Domain\Repository
 */
interface SettingsRepositoryInterface
{
    /**
     * Retrieves setting string value by key name.
     *
     * @param string $key Setting unique key name.
     * @param string $default Default fallback string value.
     * @return string Setting value.
     */
    public function get(string $key, string $default = ''): string;

    /**
     * Retrieves integer setting value.
     *
     * @param string $key Setting key name.
     * @param int $default Default integer fallback.
     * @return int Parsed integer value.
     */
    public function getInt(string $key, int $default = 0): int;

    /**
     * Retrieves all system settings as key-value map.
     *
     * @return array<string, string> Key-value settings map.
     */
    public function all(): array;

    /**
     * Updates or inserts setting string value.
     *
     * @param string $key Setting key name.
     * @param string $value Setting string value.
     * @return bool True if updated successfully.
     */
    public function set(string $key, string $value): bool;
}
