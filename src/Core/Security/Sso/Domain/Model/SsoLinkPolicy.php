<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Sso\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Controls how first-time SSO logins link to pre-existing local accounts (anti pre-account takeover).
 */
enum SsoLinkPolicy: string
{
    case VerifiedEmail = 'verified_email';
    case RequireStepUp = 'require_step_up';
    case Disabled = 'disabled';

    public static function fromString(string $raw): self
    {
        return self::tryFrom(strtolower(trim($raw))) ?? self::VerifiedEmail;
    }
}
