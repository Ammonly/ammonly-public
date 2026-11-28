<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Tier\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Fail-close route matcher for public (unauthenticated) OIDC 1.0, SAML 2.0,
 * and FIDO2/WebAuthn assertion ceremony endpoints across Web and REST API v1.
 */
final readonly class PublicSsoAndWebAuthnRouteMatcher
{
    private const array ALLOWED_TIERS = ['panel', 'helpdesk', 'crm', 'shop'];

    private const array UNIVERSAL_EXACT = [
        '/api/v1/auth/sso/providers',
        '/api/v1/auth/webauthn/options',
        '/api/v1/auth/webauthn/verify',
    ];

    private const string API_SSO_CEREMONY_REGEX =
        '#^/api/v1/auth/sso/[a-z0-9][a-z0-9\-_]{1,62}/'
        . '(?:initiate|exchange|acs|metadata\.xml|backchannel-logout|slo)$#';

    private const string WEB_SSO_CEREMONY_REGEX =
        '#^/auth/sso/[a-z0-9][a-z0-9\-_]{1,62}/(?:redirect|callback|acs|slo|metadata\.xml)$#';

    public static function matchesUniversal(string $cleanPath): bool
    {
        if (in_array($cleanPath, self::UNIVERSAL_EXACT, true)) {
            return true;
        }

        return preg_match(self::API_SSO_CEREMONY_REGEX, $cleanPath) === 1
            || preg_match(self::WEB_SSO_CEREMONY_REGEX, $cleanPath) === 1;
    }

    public static function matchesTier(string $cleanPath, string $tierSlug): bool
    {
        if (self::matchesUniversal($cleanPath)) {
            return true;
        }

        $normalized = self::stripTierPrefix($cleanPath, $tierSlug);

        return $normalized !== null && self::matchesUniversal($normalized);
    }

    private static function stripTierPrefix(string $cleanPath, string $tierSlug): ?string
    {
        if (!in_array($tierSlug, self::ALLOWED_TIERS, true)) {
            return null;
        }

        $webPrefix = '/' . $tierSlug . '/auth/';
        $apiPrefix = '/api/v1/' . $tierSlug . '/auth/';

        return match (true) {
            str_starts_with($cleanPath, $webPrefix) => substr($cleanPath, strlen($tierSlug) + 1),
            str_starts_with($cleanPath, $apiPrefix) => '/api/v1/auth/' . substr($cleanPath, strlen($apiPrefix)),
            default => null,
        };
    }
}
