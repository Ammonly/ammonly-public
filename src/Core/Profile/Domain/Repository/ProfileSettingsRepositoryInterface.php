<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Profile\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for reading tier profile identity settings (`app_profile`, `app_name`).
 *
 * @package App\Core\Profile\Domain\Repository
 */
interface ProfileSettingsRepositoryInterface
{
    /**
     * Reads active identity configuration key-value pairs (`app_profile`, `app_name`) for the given tier prefix.
     *
     * @return array<string, string>
     */
    public function readIdentitySettings(string $tablePrefix): array;
}
