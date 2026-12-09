<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Translator\TranslatorInterface;

/**
 * Maps the `?error=` code of a login page to a message written by the server.
 *
 * Login pages of every tier receive error codes from redirects (CSRF expiry, SSO failures, lockout). The query string
 * is attacker-controlled, so only known codes are shown and their text always comes from this list or translations.
 */
final readonly class LoginErrorCodeAllowlist
{
    /** @var array<string, string> Known error codes mapped to their English fallback messages. */
    private const array MESSAGES = [
        'session_expired'               => 'Your session has expired. Please sign in again.',
        'invalid_credentials'           => 'Invalid login or password.',
        'account_locked'                => 'Account is temporarily locked due to multiple failed login attempts.',
        'sso_failed'                    => 'Single sign-on authentication failed. Please try again.',
        'sso_ip_blocked'                => 'Too many failed login attempts from this IP. Please try again later.',
        'sso_initiation_failed'         => 'Unable to start single sign-on authentication.',
        'sso_idp_denied'                => 'Authentication was cancelled or denied by the identity provider.',
        'sso_invalid_callback'          => 'Invalid single sign-on callback response.',
        'sso_authentication_failed'     => 'Single sign-on authentication failed. Please try again.',
        'sso_invalid_saml_response'     => 'Invalid SAML authentication response.',
        'sso_saml_validation_failed'    => 'SAML authentication validation failed.',
        'sso_step_up_identity_mismatch' => 'Re-authentication identity did not match your active session.',
    ];

    /**
     * Returns the message for a known code, translated in the `auth` category when a translator is given.
     * Unknown codes, including free text, return null so nothing from the query string reaches the page.
     */
    public static function message(
        mixed $rawCode,
        ?TranslatorInterface $translator = null,
        ?string $locale = null
    ): ?string {
        $code = is_string($rawCode) ? strtolower(trim($rawCode)) : '';
        $fallback = self::MESSAGES[$code] ?? null;
        if ($fallback === null || $translator === null) {
            return $fallback;
        }
        $translated = $translator->translate($code, [], 'auth', $locale);

        return ($translated === '' || $translated === $code) ? $fallback : $translated;
    }
}
