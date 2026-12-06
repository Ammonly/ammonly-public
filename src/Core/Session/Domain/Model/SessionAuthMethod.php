<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * How the holder of a session proved who they are, as stored in the `auth_method` column of session records.
 *
 * The column is a single-select field bound to the `auth_method_type` picklist, so every case here has to exist
 * in the seeded dictionary; SessionAuthMethodTest compares the two. A session nobody signed in to is a guest
 * session, not a password session.
 *
 * @package App\Core\Session\Domain\Model
 */
enum SessionAuthMethod: string
{
    case PasswordLogin = 'password';
    case SsoOidc = 'sso_oidc';
    case SsoSaml = 'sso_saml';
    case WebAuthn = 'webauthn';
    case Impersonation = 'impersonation';
    case RecoveryCode = 'recovery_code';
    case Guest = 'guest';

    /** The method recorded when the session itself does not name one. */
    public static function defaultFor(bool $hasSignedInUser): self
    {
        return $hasSignedInUser ? self::PasswordLogin : self::Guest;
    }

    /** Resolves a known authentication method from raw state or falls back to `defaultFor()`. */
    public static function normalize(mixed $raw, bool $hasSignedInUser = true): self
    {
        if ($raw instanceof self) {
            return $raw;
        }
        $candidate = is_string($raw) ? trim($raw) : '';

        return ($candidate !== '' ? self::tryFrom($candidate) : null) ?? self::defaultFor($hasSignedInUser);
    }
}
