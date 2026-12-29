<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Application\Support;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Strict validator and formatter for the storefront `ammonly_cart_id` cookie token.
 * Prevents cart session fixation and `Set-Cookie` header injection by enforcing 32 lowercase hex chars.
 */
final class CmsCartCookieToken
{
    public const string COOKIE_NAME = 'ammonly_cart_id';
    private const string TOKEN_PATTERN = '/^[a-f0-9]{32}$/';

    public static function isValid(string $token): bool
    {
        return $token !== '' && preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /**
     * Resolves a validated 32-hex cart token from cookies or generates a fresh CSPRNG token.
     *
     * @return array{0: string, 1: bool} [token, isNew]
     */
    public static function resolveFromRequest(ServerRequestInterface $request): array
    {
        $raw = (string) ($request->getCookieParams()[self::COOKIE_NAME] ?? '');
        if (self::isValid($raw)) {
            return [$raw, false];
        }

        return [bin2hex(random_bytes(16)), true];
    }

    public static function sanitizeOrGenerate(string $token): string
    {
        return self::isValid($token) ? $token : bin2hex(random_bytes(16));
    }

    public static function buildSetCookieHeader(
        ServerRequestInterface $request,
        string $token,
        int $maxAge = 2592000
    ): string {
        $safeToken = self::sanitizeOrGenerate($token);
        $secure = ClientIpResolver::isHttps($request) ? '; Secure' : '';
        $maxAgePart = $maxAge > 0 ? '; Max-Age=' . $maxAge : '';

        return sprintf(
            '%s=%s; Path=/%s; HttpOnly; SameSite=Lax%s',
            self::COOKIE_NAME,
            $safeToken,
            $maxAgePart,
            $secure
        );
    }
}
