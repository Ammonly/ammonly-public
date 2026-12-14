<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves strictly same-origin internal `return_url` paths from query parameters or
 * `X-Ammonly-Return-Url` surface navigation headers, rejecting external hosts and schemes.
 */
final readonly class SafeReturnUrlResolver
{
    public const string HEADER_RETURN_URL = 'X-Ammonly-Return-Url';

    public static function resolveFromRequest(ServerRequestInterface $request, ?string $fallback = null): ?string
    {
        $query = $request->getQueryParams();
        $rawQuery = isset($query['return_url']) && is_string($query['return_url']) ? $query['return_url'] : '';
        if ($rawQuery !== '') {
            $normalizedQuery = self::sanitize($rawQuery);
            if ($normalizedQuery !== null) {
                return $normalizedQuery;
            }
        }

        $rawHeader = $request->getHeaderLine(self::HEADER_RETURN_URL);
        if ($rawHeader !== '') {
            $normalizedHeader = self::sanitize($rawHeader);
            if ($normalizedHeader !== null) {
                return $normalizedHeader;
            }
        }

        return $fallback !== null ? self::sanitize($fallback) : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function resolveFromParams(array $params, ?string $fallback = null): ?string
    {
        $raw = isset($params['return_url']) && is_string($params['return_url']) ? $params['return_url'] : '';
        $resolved = $raw !== '' ? self::sanitize($raw) : null;

        return $resolved ?? ($fallback !== null ? self::sanitize($fallback) : null);
    }

    public static function sanitize(?string $candidate): ?string
    {
        $trimmed = $candidate !== null ? trim($candidate) : '';
        if ($trimmed === '') {
            return null;
        }
        if ($trimmed === '/') {
            return '/';
        }

        $normalized = SafeRedirectPathNormalizer::normalize($trimmed, '');

        return $normalized !== '' ? $normalized : null;
    }
}
