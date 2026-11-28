<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Immutable Request Route Resolution Context (`CVE-2023-23752` Immunity).
 *
 * Resolved strictly once from URL path, Host, and trusted headers (never query parameters!)
 * at the API gateway boundary and locked onto the PSR-7 ServerRequest attributes.
 *
 * @package App\Core\Api\Domain\Model
 */
final readonly class ResolvedApiRouteContext
{
    public const string ATTRIBUTE_NAME = 'resolved_api_route_context';

    public function __construct(
        public AppTier $tier,
        public ApiPlane $plane,
        public string $rawPath,
        public string $normalizedHandlerPath,
        public bool $isExplicitThreePlaneRoute = false,
        public bool $requiresIdempotency = false,
        public bool $requiresStepUpSudo = false,
    ) {
    }
}
