<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Defines how external IdP MFA assertions interact with local Ammonly MFA policies.
 */
enum SsoMfaPolicy: string
{
    case TrustIdp = 'trust_idp';
    case Adaptive = 'adaptive';
    case RequireLocal = 'require_local';

    public static function fromString(string $raw): self
    {
        return self::tryFrom(strtolower(trim($raw))) ?? self::Adaptive;
    }
}
