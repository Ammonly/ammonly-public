<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Contract for tier-specific authentication and route authorization policies.
 *
 * Each architectural tier defines its own public route boundaries, login endpoints,
 * and API token validation rules.
 *
 * @package App\Core\Security\Tier\Contract
 */
interface TierAuthenticationPolicyInterface
{
    /**
     * Returns the architectural tier governed by this policy.
     */
    public function tier(): AppTier;

    /**
     * Checks if requested path is exempt from authentication within this tier.
     *
     * @param string $path Clean URI path segment.
     * @param ServerRequestInterface $request Active PSR-7 server request.
     */
    public function isPublicRoute(string $path, ServerRequestInterface $request): bool;

    /**
     * Resolves the dedicated login URL for unauthenticated users accessing this tier.
     */
    public function resolveLoginUrl(ServerRequestInterface $request): string;

    /**
     * Validates an API Bearer token for access within this tier scope.
     */
    public function isValidApiToken(string $token, ServerRequestInterface $request): bool;
}
