<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for reading tier-local positive integer session settings without cross-tier fallback.
 *
 * @package App\Core\Session\Domain\Repository
 */
interface SessionSettingQueryRepositoryInterface
{
    /**
     * Reads a positive integer setting value strictly from `{prefix}core_settings_records`, or `0` when absent.
     */
    public function findPositiveTierSettingInt(string $prefix, string $key): int;
}
