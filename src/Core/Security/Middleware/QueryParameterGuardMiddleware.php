<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Enterprise Layer-1 Query Parameter & Cookie Ingress Guard Middleware.
 *
 * Inspects all incoming HTTP query parameters and OWASP ASVS 5.0 tier-isolated UI preference
 * cookies, stripping and expiring any unprefixed, unknown, or tampered cookies before reaching
 * application controllers.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class QueryParameterGuardMiddleware implements MiddlewareInterface
{
    public const string ATTR_UI_PREFERENCES = 'ui_preferences';

    private const int MAX_KEY_LENGTH = 64;
    private const int MAX_VALUE_LENGTH = 2048;
    private const array STRUCTURAL_SQL_KEYS = ['sort', 'sortColumn', 'order', 'dir', 'groupBy'];
    private const array ALLOWED_SORT_DIRECTIONS = ['asc', 'desc', 'ASC', 'DESC'];
    private const array ALLOWED_SESSION_COOKIES = [
        'ammonly_panel_sess',
        'ammonly_helpdesk_sess',
        'ammonly_crm_sess',
        'ammonly_shop_sess',
    ];
    private const array UI_PREFERENCE_KEYS = [
        'theme',
        'ui_theme',
        'theme_mode',
        'device',
        'ui_mode',
        'font_size',
        'lang',
        'locale',
    ];

    private ResponseFactoryInterface $responseFactory;

    public function __construct(?ResponseFactoryInterface $responseFactory = null)
    {
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    private const string SAFE_KEY_PATTERN = '/^[\w.-]{1,64}$/';

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $error = $this->validateQueryParams($request->getQueryParams());
        if ($error !== null) {
            return $this->createErrorResponse($error, 400);
        }

        [$sanitizedRequest, $purgedCookies] = $this->purgeInvalidUiPreferenceCookies($request);
        $enrichedRequest = $sanitizedRequest->withAttribute(self::ATTR_UI_PREFERENCES, [
            'query'   => $sanitizedRequest->getQueryParams(),
            'cookies' => $sanitizedRequest->getCookieParams(),
        ]);
        $response = $handler->handle($enrichedRequest);
        if ($purgedCookies === []) {
            return $response;
        }

        $isSecure = ClientIpResolver::isHttps($request);
        foreach ($purgedCookies as $cookieName) {
            $response = $response->withAddedHeader(
                'Set-Cookie',
                UiPreferencesContract::buildClearCookieHeader($cookieName, $isSecure),
            );
        }

        return $response;
    }

    /**
     * Strips any legacy unprefixed, unknown ammonly_*, or tampered tier-isolated UI preference cookies.
     *
     * @return array{0: ServerRequestInterface, 1: list<string>}
     */
    private function purgeInvalidUiPreferenceCookies(ServerRequestInterface $request): array
    {
        $cookies = $request->getCookieParams();
        if ($cookies === []) {
            return [$request, []];
        }

        $isShopTier = $this->isActiveRequestOnShop($request);
        $purged = [];
        foreach ($cookies as $cookieName => $cookieValue) {
            $nameStr = (string) $cookieName;
            if ($isShopTier && $this->isForeignInternalTierSessionCookie($nameStr)) {
                unset($cookies[$nameStr]);
                continue;
            }
            if (!$this->isCookieAllowedAndValid($nameStr, $cookieValue)) {
                unset($cookies[$nameStr]);
                if (preg_match(self::SAFE_KEY_PATTERN, $nameStr) === 1) {
                    $purged[] = $nameStr;
                }
            }
        }

        return [
            $cookies !== $request->getCookieParams() ? $request->withCookieParams($cookies) : $request,
            $purged,
        ];
    }

    private function isCookieAllowedAndValid(string $cookieName, mixed $value): bool
    {
        $normalizedSessionName = str_starts_with($cookieName, AppTier::HOST_COOKIE_PREFIX)
            ? substr($cookieName, strlen(AppTier::HOST_COOKIE_PREFIX))
            : $cookieName;
        $isAllowedSession = in_array($normalizedSessionName, self::ALLOWED_SESSION_COOKIES, true)
            || array_any(AppTier::cases(), static fn(AppTier $t): bool => $t->matchesSessionCookieName($cookieName));
        if ($isAllowedSession || $cookieName === 'ammonly_cart_id') {
            return $cookieName === 'ammonly_cart_id'
                ? (is_string($value) && preg_match('/^[a-f\d]{32}$/', $value) === 1)
                : (is_string($value) && $value !== '');
        }

        if (
            preg_match(
                '/^ammonly_([a-z][a-z0-9_-]{1,23})_'
                . '(ui_theme|theme_mode|ui_mode|font_size|locale|cookie_consent)$/',
                $cookieName,
                $m,
            ) !== 1
            || !UiPreferencesContract::isValidTier($m[1])
        ) {
            return !str_starts_with($cookieName, 'ammonly_')
                && !in_array($cookieName, ['app_theme', 'app_locale'], true);
        }

        return match ($m[2]) {
            'ui_theme'       => UiPreferencesContract::isValidTheme($value, $m[1]),
            'theme_mode'     => UiPreferencesContract::isValidThemeMode($value),
            'ui_mode'        => UiPreferencesContract::isValidDevice($value),
            'font_size'      => UiPreferencesContract::isValidFontSize($value),
            'locale'         => UiPreferencesContract::isValidLocale($value, []),
            'cookie_consent' => UiPreferencesContract::isValidCookieConsent($value),
        };
    }

    /**
     * @param array<array-key, mixed> $queryParams
     */
    private function validateQueryParams(array $queryParams): ?string
    {
        foreach ($queryParams as $key => $value) {
            $keyStr = (string) $key;
            $keyError = $this->validateSingleKey($keyStr);
            if ($keyError !== null) {
                return $keyError;
            }

            $validationError = $this->validateParameterValue($keyStr, $value);
            if ($validationError !== null) {
                return $validationError;
            }
        }

        return null;
    }

    private function validateSingleKey(string $keyStr): ?string
    {
        if (strlen($keyStr) > self::MAX_KEY_LENGTH) {
            return 'Query parameter key exceeds maximum allowed length.';
        }

        if (!$this->isValidKey($keyStr)) {
            return sprintf('Invalid query parameter key "%s". Illegal characters detected.', $keyStr);
        }

        return null;
    }

    private function isValidKey(string $key): bool
    {
        return preg_match(self::SAFE_KEY_PATTERN, $key) === 1 && !str_contains($key, '..');
    }

    private function validateParameterValue(string $key, mixed $value, int $depth = 1): ?string
    {
        if ($depth > 4) {
            return sprintf('Query parameter "%s" exceeds maximum nesting depth.', $key);
        }

        if (is_array($value)) {
            return $this->validateArrayValue($value, $depth);
        }

        return $this->validateScalarValue($key, $value);
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function validateArrayValue(array $value, int $depth): ?string
    {
        foreach ($value as $subKey => $subVal) {
            $subKeyStr = (string) $subKey;
            if (strlen($subKeyStr) > self::MAX_KEY_LENGTH || !$this->isValidKey($subKeyStr)) {
                return sprintf('Invalid nested query parameter key "%s". Illegal characters detected.', $subKeyStr);
            }

            $nestedError = $this->validateParameterValue($subKeyStr, $subVal, $depth + 1);
            if ($nestedError !== null) {
                return $nestedError;
            }
        }

        return null;
    }

    private function validateScalarValue(string $key, mixed $value): ?string
    {
        if (is_string($value) && strlen($value) > self::MAX_VALUE_LENGTH) {
            return sprintf('Query parameter "%s" value exceeds maximum allowed length.', $key);
        }

        return match (true) {
            in_array($key, self::STRUCTURAL_SQL_KEYS, true) => $this->validateStructuralSqlKey($key, $value),
            in_array($key, self::UI_PREFERENCE_KEYS, true) => $this->validateUiPreferenceKey($key, $value),
            default => $this->validateLimitValue($key, $value),
        };
    }

    private function validateUiPreferenceKey(string $key, mixed $value): ?string
    {
        $isValid = match ($key) {
            'theme' => UiPreferencesContract::isValidTheme($value) || $value === 'authenticated',
            'ui_theme' => UiPreferencesContract::isValidTheme($value),
            'theme_mode' => UiPreferencesContract::isValidThemeMode($value),
            'device', 'ui_mode' => UiPreferencesContract::isValidDevice($value),
            'font_size' => UiPreferencesContract::isValidFontSize($value),
            'lang', 'locale' => UiPreferencesContract::isValidLocale($value, []),
            default => true,
        };

        return $isValid ? null : sprintf('Parameter "%s" contains an invalid UI preference value.', $key);
    }

    private function validateLimitValue(string $key, mixed $value): ?string
    {
        if ($key === 'limit' && is_numeric($value)) {
            $limitInt = (int) $value;
            if ($limitInt < 1 || $limitInt > 500) {
                return 'Parameter "limit" must be an integer between 1 and 500.';
            }
        }

        return null;
    }

    private function validateStructuralSqlKey(string $key, mixed $value): ?string
    {
        if (in_array($key, ['sort', 'sortColumn', 'groupBy'], true)) {
            return $this->validateSortIdentifier($key, $value);
        }

        if (in_array($key, ['order', 'dir'], true)) {
            return $this->validateSortDirection($key, $value);
        }

        return null;
    }

    private function validateSortIdentifier(string $key, mixed $value): ?string
    {
        if (!is_string($value)) {
            return sprintf('Structural SQL parameter "%s" contains illegal characters.', $key);
        }

        $trimmed = trim($value);
        $parts = explode('.', $trimmed, 2);
        $isValid = count($parts) === 2
            ? (SqlIdentifierValidator::isValid($parts[0]) && SqlIdentifierValidator::isValid($parts[1]))
            : SqlIdentifierValidator::isValid($trimmed);

        if (!$isValid) {
            return sprintf('Structural SQL parameter "%s" contains illegal characters.', $key);
        }

        return null;
    }

    private function validateSortDirection(string $key, mixed $value): ?string
    {
        if (!is_string($value) || !in_array(trim($value), self::ALLOWED_SORT_DIRECTIONS, true)) {
            return sprintf('Parameter "%s" must be either ASC or DESC.', $key);
        }

        return null;
    }

    private function createErrorResponse(string $detail, int $statusCode): ResponseInterface
    {
        $payload = [
            'type'    => AppUrlResolver::resolveProblemTypeUrl('invalid-query-parameter'),
            'title'   => 'Invalid Query Parameter',
            'status'  => $statusCode,
            'detail'  => $detail,
            'success' => false,
        ];

        $response = $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', 'application/json');

        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
        return $response;
    }

    private function isActiveRequestOnShop(ServerRequestInterface $request): bool
    {
        $attr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier || (is_string($attr) && $attr !== '')) {
            $slug = $attr instanceof AppTier ? $attr->value : strtolower(trim($attr));

            return $slug === AppTier::shop()->value;
        }
        if (defined('AMMONLY_APP_PROFILE')) {
            return strtolower(trim((string) AMMONLY_APP_PROFILE)) === AppTier::shop()->value;
        }
        $path = $request->getUri()->getPath();

        return $path === '/shop' || str_starts_with($path, '/shop/') || str_starts_with($path, '/api/v1/shop/');
    }

    private function isForeignInternalTierSessionCookie(string $cookieName): bool
    {
        foreach (AppTier::cases() as $tier) {
            if (!$tier->isStorefront() && $tier->matchesSessionCookieName($cookieName)) {
                return true;
            }
        }

        return false;
    }
}
