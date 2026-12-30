<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Session\Application\Policy;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Service\TierRegistry;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Classifies background polling and telemetry HTTP requests as passive session reads (OWASP ASVS 5.0 V7.3.1).
 *
 * Passive requests strictly enforce server-side session expiration (`401 Unauthorized`),
 * while never sliding `last_activity` in `$_SESSION` or `{prefix}mod_user_sessions`.
 */
final readonly class PassiveSessionRequestMatcher
{
    public const string HEADER_SESSION_TOUCH = 'X-Ammonly-Session-Touch';
    public const string MODE_PASSIVE = 'passive';

    private const string API_V1_PREFIX = '/api/v1/';

    private const array PASSIVE_GET_PATHS = [
        '/api/v1/auth/session-status',
        '/api/v1/user/auth/session-status',
        '/api/v1/comments/mentions/unread-count',
    ];

    private const array PASSIVE_POST_PATHS = [
        '/api/v1/logs/csp-violation',
        '/api/v1/logs/js-error',
        '/api/v1/guest/security/csp-report',
    ];

    private const string MAIL_CHECK_NEW_PATH = '/api/v1/mail/webmail/check-new';

    public static function isPassiveRequest(?ServerRequestInterface $request): bool
    {
        if ($request === null) {
            return false;
        }
        $headerMode = strtolower(trim($request->getHeaderLine(self::HEADER_SESSION_TOUCH)));
        if ($headerMode === self::MODE_PASSIVE) {
            return true;
        }

        return self::matchesPassiveRoute(
            $request->getMethod(),
            $request->getUri()->getPath(),
            $request->getQueryParams()
        );
    }

    /**
     * @param array<string, mixed> $serverParams
     */
    public static function isPassiveServerParams(array $serverParams): bool
    {
        $rawHeader = $serverParams['HTTP_X_AMMONLY_SESSION_TOUCH'] ?? '';
        if (is_string($rawHeader) && strtolower(trim($rawHeader)) === self::MODE_PASSIVE) {
            return true;
        }
        $rawUri = is_string($serverParams['REQUEST_URI'] ?? null) ? trim($serverParams['REQUEST_URI']) : '';
        if ($rawUri === '') {
            return false;
        }
        $method = is_string($serverParams['REQUEST_METHOD'] ?? null) ? $serverParams['REQUEST_METHOD'] : 'GET';
        $path = (string) (parse_url($rawUri, PHP_URL_PATH) ?? '');
        $queryStr = (string) (parse_url($rawUri, PHP_URL_QUERY) ?? '');
        $queryParams = [];
        if ($queryStr !== '') {
            parse_str($queryStr, $queryParams);
        }

        return self::matchesPassiveRoute($method, $path, $queryParams);
    }

    /**
     * @param array<int|string, mixed> $queryParams
     */
    private static function matchesPassiveRoute(string $method, string $rawPath, array $queryParams): bool
    {
        $verb = strtoupper(trim($method));
        $cleanPath = self::normalizeApiPath($rawPath);
        if ($verb === 'POST') {
            return in_array($cleanPath, self::PASSIVE_POST_PATHS, true);
        }
        if ($verb !== 'GET') {
            return false;
        }
        $forceVal = strtolower(trim(is_scalar($queryParams['force'] ?? null) ? (string) $queryParams['force'] : ''));
        $isBackgroundMailPoll = $cleanPath === self::MAIL_CHECK_NEW_PATH
            && !in_array($forceVal, ['1', 'true'], true);
        $isWorkflowStatusPoll = preg_match('#^/api/v1/workflows/\d+/status$#', $cleanPath) === 1;

        return in_array($cleanPath, self::PASSIVE_GET_PATHS, true) || $isBackgroundMailPoll || $isWorkflowStatusPoll;
    }

    private static function normalizeApiPath(string $rawPath): string
    {
        $normalized = '/' . ltrim(trim($rawPath), '/');
        foreach (TierRegistry::names() as $tierSlug) {
            $folderPrefix = '/' . $tierSlug . self::API_V1_PREFIX;
            $apiSubPrefix = self::API_V1_PREFIX . $tierSlug . '/';
            if (str_starts_with($normalized, $folderPrefix)) {
                $normalized = self::API_V1_PREFIX . substr($normalized, strlen($folderPrefix));
                break;
            }
            if (str_starts_with($normalized, $apiSubPrefix)) {
                $normalized = self::API_V1_PREFIX . substr($normalized, strlen($apiSubPrefix));
                break;
            }
        }

        return rtrim($normalized, '/') ?: '/';
    }
}
