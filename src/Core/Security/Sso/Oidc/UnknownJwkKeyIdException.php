<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Oidc;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use RuntimeException;

/**
 * Thrown when a JWS header references a `kid` that is absent from the cached JWKS keyset,
 * signaling the OIDC verifier to perform a single forced JWKS keyset refresh.
 */
final class UnknownJwkKeyIdException extends RuntimeException
{
}
