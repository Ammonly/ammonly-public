<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Web\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Policy\TierAccessPolicy;

/**
 * Resolves Helpdesk (`h_`) company isolation scope for extended ticket and KB HTMX actions.
 *
 * Contract with `SqlTicketExtendedActionsRepository`:
 * - Non-Helpdesk tiers (`c_`, `p_`, `s_`): returns `null` (no Helpdesk company filter).
 * - Helpdesk (`h_`) with positive `actorCompanyId`: returns positive `int` company ID.
 * - Helpdesk (`h_`) without `actorCompanyId`: returns `-1` ONLY when `PermissionGuard::canView($ctx, 'all_companies',
 *   $module)` is granted; otherwise fails closed returning `false`.
 *
 * @package App\Core\Engine\Presentation\Web\Support
 */
final readonly class HelpdeskCompanyScopeResolver
{
    public const int ALL_COMPANIES_SENTINEL = -1;

    /**
     * Resolves Helpdesk company scope for the given tier prefix and module.
     *
     * @return int|false|null `null` on non-`h_` tiers, positive company ID or `-1` on `h_`, or `false` when denied.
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
