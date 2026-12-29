<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Server\About\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain contract for querying active published tier notification rows with per-user read states.
 *
 * @package App\Modules\Panel\Server\About\Domain\Repository
 */
interface NotificationGridRepositoryInterface
{
    /**
     * Fetches published active-tier notifications enriched with per-user read status markers.
     *
     * @param string $tablePrefix Validated tier table prefix (`t1_`, `t2_`, `t3_`, etc.).
     * @param int    $actorUserId Authenticated actor user ID for per-user read tracking.
     * @param int    $limit       Maximum rows to retrieve.
     * @return list<array<string, mixed>>
     */
    public function fetchPublishedNotifications(string $tablePrefix, int $actorUserId, int $limit = 200): array;
}
