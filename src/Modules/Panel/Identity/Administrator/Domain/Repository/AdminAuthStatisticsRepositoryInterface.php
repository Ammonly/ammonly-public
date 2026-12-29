<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Administrator\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Repository interface for administrator authentication and security statistics.
 *
 * @package App\Modules\Panel\Identity\Administrator\Domain\Repository
 */
interface AdminAuthStatisticsRepositoryInterface
{
    /**
     * Retrieves administrator failed login counts grouped by user.
     *
     * @param string|null $cutoffDate Optional ISO datetime cutoff filter.
     * @param int         $limit      Maximum number of administrator records.
     * @return list<array<string, mixed>> Raw user rows with cnt field.
     */
    public function getFailedLoginsSummary(?string $cutoffDate = null, int $limit = 20): array;

    /**
     * Retrieves administrator password reset request counts grouped by user.
     *
     * @param string|null $cutoffDate Optional ISO datetime cutoff filter.
     * @param int         $limit      Maximum number of administrator records.
     * @return list<array<string, mixed>> Raw user rows with cnt field.
     */
    public function getPasswordResetsSummary(?string $cutoffDate = null, int $limit = 20): array;
}
