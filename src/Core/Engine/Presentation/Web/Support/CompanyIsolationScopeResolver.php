<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Policy\TierAccessPolicy;

/**
 * Resolves capability-driven `company_isolation` scope for extended ticket and KB HTMX actions.
 *
 * Contract with `SqlTicketExtendedActionsRepository`:
 * - Tiers without `company_isolation` capability: returns `null` (no company filter).
 * - Tiers with `company_isolation` and positive `actorCompanyId`: returns positive `int` company ID.
 * - Tiers with `company_isolation` and no `actorCompanyId`: returns `-1` ONLY when
 *   `PermissionGuard::canView($ctx, 'all_companies', $module)` is granted; otherwise fails closed (`false`).
 */
final readonly class CompanyIsolationScopeResolver
{
    public const int ALL_COMPANIES_SENTINEL = -1;

    /**
     * Resolves company isolation scope for the given tier prefix and module.
     *
     * @return int|false|null `null` when tier lacks `company_isolation`, positive company ID or `-1`, or `false`.
     */
    public static function resolve(
        PermissionGuard $guard,
        PermissionContext $ctx,
        string $tierPrefix,
        string $module,
    ): int|false|null {
        if (!TierAccessPolicy::hasCompanyIsolationForPrefix($tierPrefix)) {
            return null;
        }
        if ($ctx->actorCompanyId !== null && $ctx->actorCompanyId > 0) {
            return $ctx->actorCompanyId;
        }

        return $guard->canView($ctx, 'all_companies', $module)
            ? self::ALL_COMPANIES_SENTINEL
            : false;
    }
}
