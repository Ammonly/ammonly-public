<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Start\Notifications\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository port for reading scheduled tier notifications (`{prefix}mod_notifications_records`).
 */
interface NotificationFeedRepositoryInterface
{
    /**
     * Fetches active (`special_access = 1`) notification records matching the requested language or wildcard (`*`).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveRows(string $languageCode = '*'): array;
}
