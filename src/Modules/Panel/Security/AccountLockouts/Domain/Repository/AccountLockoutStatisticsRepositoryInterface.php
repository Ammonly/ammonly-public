<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Security\AccountLockouts\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Domain Repository Contract for O(1)-memory Account Lockout analytical statistics.
 *
 * Powers the Monitoring (`Monitorowanie`) Gridstack workspace for Module #270 (`account_lockouts`).
 */
interface AccountLockoutStatisticsRepositoryInterface
{
    /**
     * Returns a tier-scoped statistics repository instance.
     */
    public function forTier(AppTier $tier): self;

    /**
     * Computes aggregated KPI security metrics for the active tier.
     *
     * @return array{
     *     active_lockouts: int,
     *     permanent_lockouts: int,
     *     incidents_last_24h: int,
     *     unlocked_by_admin_30d: int,
     *     unlocked_by_user_30d: int,
     *     abusive_ips_in_window: int
     * }
     */
    public function getKpiSummary(int $windowSeconds = 900, int $ipThreshold = 25): array;

    /**
     * Computes daily lockout incident counts grouped by lockout_type over the given range.
     *
     * @return list<array{
     *     day: string,
     *     brute_force: int,
     *     ip_abuse: int,
     *     manual_admin: int
     * }>
     */
    public function getDailyTimelineByType(?string $cutoffDate): array;

    /**
     * Computes lockout record distribution by effective lifecycle status.
     *
     * @return array{
     *     active: int,
     *     unlocked_by_admin: int,
     *     unlocked_by_user: int,
     *     expired: int
     * }
     */
    public function getStatusBreakdown(?string $cutoffDate = null): array;

    /**
     * Retrieves top currently active lockouts paired with top aggressive source IPs.
     *
     * @return array{
     *     active_lockouts: list<array{
     *         id: int,
     *         subject_type: string,
     *         subject_id: int|null,
     *         login_identifier: string,
     *         lockout_type: string,
     *         failed_attempts_count: int,
     *         primary_ip: string,
     *         ip_count: int,
     *         locked_at: string,
     *         locked_until: string|null,
     *         is_permanent: bool,
     *         is_user_active: bool
     *     }>,
     *     top_ips: list<array{
     *         ip_address: string,
     *         failed_attempts: int,
     *         targeted_accounts: int,
     *         last_seen_at: string
     *     }>
     * }
     */
    public function getActiveThreatsOverview(int $limit = 8, int $ipWindowSeconds = 86400): array;
}
