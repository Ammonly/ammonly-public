<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain repository contract for Helpdesk (`tier_id = 2`) customer company-scoped mention lookups.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Repository
 */
interface CommentMentionCompanyScopeRepositoryInterface
{
    /**
     * Resolves the active Helpdesk actor's assigned `company_id` (`0` when unavailable or inactive).
     */
    public function findActiveUserCompanyId(int $userId): int;

    /**
     * Resolves a Helpdesk candidate user's `company_id` (`0` when unavailable).
     */
    public function findUserCompanyId(int $userId): int;

    /**
     * Searches active Helpdesk customer users strictly belonging to the given `company_id`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchCompanyUsers(int $companyId, string $query, int $limit): array;
}
