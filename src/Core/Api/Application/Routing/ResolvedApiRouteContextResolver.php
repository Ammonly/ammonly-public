<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Routing;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Tier\Application\Service\RequestTierResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Deterministic 3-Plane Route Classifier & Context Resolver (`CVE-2023-23752` Immunity).
 *
 * Resolves `AppTier`, `ApiPlane` (`system|user|guest`), normalized handler path, and
 * protocol flags (`requiresIdempotency`, `requiresStepUpSudo`) strictly from the URL path
 * and trusted request headers — completely ignoring query parameters (`?public=true`, etc.).
 *
 * @package App\Core\Api\Application\Routing
 */
final readonly class ResolvedApiRouteContextResolver
{
    private const string API_V1_PREFIX = '/api/v1/';
    private const string SHOP_SEGMENT = 'shop/';

    /** @var list<string> Legacy `/api/v1/user/*` resource nouns that stay on User plane with `/user/` intact. */
    private const array LEGACY_USER_RESOURCE_PREFIXES = [
        'preferences',
        'profile',
        'mfa',
        'webauthn',
        'locale',
        'browser-extension',
    ];

    /** @var list<string> Explicit System-plane control subpaths under `/api/v1/system/*`. */
    private const array EXPLICIT_SYSTEM_SUBPATHS = [
        'health',
        'sync',
        'api-accounts',
        'api-compiler',
        'module-builder',
        'profiles',
        'access',
        'settings',
        'debugging',
        'security',
        'cluster',
    ];

    /** @var list<string> Subpaths under `/api/v1/{tier}/system/*` whose handler route retains `/api/v1/system/`. */
    private const array SYSTEM_PREFIXED_HANDLER_SUBPATHS = [
        'health',
        'sync',
        'api-accounts',
        'api-compiler',
        'module-builder',
        'extensions',
        'updates',
        'languages',
        'view-templates',
        'telemetry',
        'context',
    ];

    public function __construct(
        private RequestTierResolver $tierResolver = new RequestTierResolver(),
    ) {
    }

    /**
     * Resolves immutable route context for an `/api/v1/*` request.
     */
    public function resolve(ServerRequestInterface $request, ?string $overridePath = null): ResolvedApiRouteContext
    {
        $rawPath = $overridePath ?? $request->getUri()->getPath();
        $tierRes = $this->tierResolver->resolve(
            $overridePath !== null ? $request->withUri($request->getUri()->withPath($rawPath)) : $request
        );
        $tier = $tierRes->tier ?? AppTier::from('panel');
        $tierStripped = $tierRes->normalizedPath !== '' ? $tierRes->normalizedPath : $rawPath;

        [$plane, $handlerPath, $isExplicit] = $this->classifyPlaneAndHandlerPath($rawPath, $tierStripped, $tier);
        $method = strtoupper($request->getMethod());

        return new ResolvedApiRouteContext(
            tier:                      $tier,
            plane:                     $plane,
            rawPath:                   $rawPath,
            normalizedHandlerPath:     $handlerPath,
            isExplicitThreePlaneRoute: $isExplicit,
            requiresIdempotency:       $this->checkRequiresIdempotency($method, $handlerPath),
            requiresStepUpSudo:        $this->checkRequiresStepUpSudo($method, $handlerPath),
        );
    }

    /**
     * @return array{0: ApiPlane, 1: string, 2: bool}
     */
    private function classifyPlaneAndHandlerPath(string $rawPath, string $tierStripped, AppTier $tier): array
    {
        if (preg_match('#^/api/v1/(system|user|guest)(?:/(.*))?$#', $tierStripped, $m) === 1) {
            $hasTierSegment = $this->tierResolver->resolveTierFromPath($rawPath) !== null;
            return $this->classifyExplicitSegment($m[1], $m[2] ?? '', $hasTierSegment, $tier);
        }

        if ($this->isLegacyShopPath($rawPath)) {
            $isUserPlane = str_starts_with($rawPath, '/api/v1/shop/account/')
                || str_starts_with($rawPath, '/api/v1/shop/orders/')
                || preg_match('#^/api/v1/shop/(?:products|services)/\d+/translations(?:/|$)#', $rawPath) === 1;
            return [$isUserPlane ? ApiPlane::User : ApiPlane::Guest, $rawPath, false];
        }

        return [$this->resolveFallbackPlane($tierStripped), $tierStripped, false];
    }

    private function resolveFallbackPlane(string $tierStripped): ApiPlane
    {
        if (str_starts_with($tierStripped, '/api/v1/cluster/') && $tierStripped !== '/api/v1/cluster/handshake') {
            return ApiPlane::System;
        }

        return $this->isLegacyGuestRoute($tierStripped) ? ApiPlane::Guest : ApiPlane::User;
    }

    /**
     * @return array{0: ApiPlane, 1: string, 2: bool}
     */
    private function classifyExplicitSegment(
        string $planeSegment,
        string $rest,
        bool $hasTierSegment,
        AppTier $tier,
    ): array {
        if ($planeSegment === 'guest') {
            return [ApiPlane::Guest, $this->mapGuestRestToHandlerPath($rest, $tier), true];
        }
        if ($planeSegment === 'system') {
            return $this->classifySystemSegment($rest, $hasTierSegment);
        }

        return $this->classifyUserSegment($rest, $hasTierSegment, $tier);
    }

    /**
     * @return array{0: ApiPlane, 1: string, 2: bool}
     */
    private function classifyUserSegment(string $rest, bool $hasTierSegment, AppTier $tier): array
    {
        $firstSeg = explode('/', $rest)[0];
        if ($firstSeg === 'locale') {
            return [ApiPlane::Guest, self::API_V1_PREFIX . 'user/locale', false];
        }
        if ($tier === AppTier::from('shop') && $firstSeg === 'account') {
            return [ApiPlane::User, self::API_V1_PREFIX . self::SHOP_SEGMENT . ltrim($rest, '/'), true];
        }
        $keepUserPrefix = in_array($firstSeg, self::LEGACY_USER_RESOURCE_PREFIXES, true);
        $mapped = $keepUserPrefix
            ? self::API_V1_PREFIX . 'user/' . $rest
            : self::API_V1_PREFIX . ltrim($rest, '/');

        return [ApiPlane::User, rtrim($mapped, '/'), $hasTierSegment || !$keepUserPrefix];
    }

    /**
     * @return array{0: ApiPlane, 1: string, 2: bool}
     */
    private function classifySystemSegment(string $rest, bool $hasTierSegmentInRaw): array
    {
        $firstSeg = explode('/', $rest)[0];
        $isExplicitControl = $hasTierSegmentInRaw
            || in_array($firstSeg, self::EXPLICIT_SYSTEM_SUBPATHS, true)
            || $firstSeg === 'engine';

        if (!$isExplicitControl) {
            return [ApiPlane::User, rtrim(self::API_V1_PREFIX . 'system/' . $rest, '/'), false];
        }

        $mapped = in_array($firstSeg, self::SYSTEM_PREFIXED_HANDLER_SUBPATHS, true)
            ? self::API_V1_PREFIX . 'system/' . $rest
            : self::API_V1_PREFIX . ltrim($rest, '/');

        return [ApiPlane::System, rtrim($mapped, '/'), true];
    }

    private function mapGuestRestToHandlerPath(string $rest, AppTier $tier): string
    {
        if (
            $tier === AppTier::from('shop')
            && !str_starts_with($rest, self::SHOP_SEGMENT)
            && ($rest === 'cart' || str_starts_with($rest, 'cart/') || str_starts_with($rest, 'orders/'))
        ) {
            return self::API_V1_PREFIX . 'shop/guest/' . ltrim($rest, '/');
        }
        $shopPrefixes = [
            'newsletter/', 'products', 'services', 'categories', 'pages',
            'tax/', 'vat/', 'contact', 'webhooks/',
        ];
        if (
            $tier === AppTier::from('shop')
            && !str_starts_with($rest, self::SHOP_SEGMENT)
            && array_any($shopPrefixes, static fn(string $p): bool => $rest === $p || str_starts_with($rest, $p))
        ) {
            return self::API_V1_PREFIX . self::SHOP_SEGMENT . ltrim($rest, '/');
        }

        return match (true) {
            $rest === '' || $rest === 'health' => self::API_V1_PREFIX . 'guest/health',
            str_starts_with($rest, 'ui/') || str_starts_with($rest, 'security/')
                => self::API_V1_PREFIX . 'guest/' . $rest,
            $rest === 'auth/password-reset/request' => self::API_V1_PREFIX . 'auth/forgot-password',
            $rest === 'auth/password-reset/confirm' => self::API_V1_PREFIX . 'auth/reset-password',
            default => self::API_V1_PREFIX . ltrim($rest, '/'),
        };
    }

    private function isLegacyShopPath(string $rawPath): bool
    {
        if (!str_starts_with($rawPath, '/api/v1/shop/')) {
            return false;
        }
        $platformPrefixRx = '#^/api/v1/shop/(?:system|user|guest|cluster|server|engine|structure|about|audit'
            . '|auth/sso|auth/webauthn|access|profiles|settings|cron|mail|layout|search|openapi\.json|logs/js-error)'
            . '(?:/|$)#';

        return preg_match($platformPrefixRx, $rawPath) !== 1;
    }

    private function isLegacyGuestRoute(string $normPath): bool
    {
        if (
            in_array($normPath, [
                '/api/v1/auth/login',
                '/api/v1/auth/mfa-verify',
                '/api/v1/auth/forgot-password',
                '/api/v1/auth/reset-password',
                '/api/v1/user/locale',
                '/api/v1/cluster/handshake',
                '/api/v1/logs/js-error',
            ], true)
        ) {
            return true;
        }

        return str_starts_with($normPath, '/api/v1/auth/webauthn/')
            || str_starts_with($normPath, '/api/v1/auth/sso/');
    }

    private function checkRequiresIdempotency(string $method, string $handlerPath): bool
    {
        if ($method !== 'POST') {
            return false;
        }

        return $handlerPath === '/api/v1/system/sync/inbox'
            || str_ends_with($handlerPath, '/ksef/submit')
            || str_ends_with($handlerPath, '/ksef-submit')
            || $handlerPath === '/api/v1/shop/checkout'
            || $handlerPath === '/api/v1/shop/cart/checkout'
            || $handlerPath === '/api/v1/shop/guest/cart/checkout';
    }

    private function checkRequiresStepUpSudo(string $method, string $handlerPath): bool
    {
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        $stepUpPrefixes = [
            '/api/v1/system/api-accounts',
            '/api/v1/system/api-compiler/rebuild',
            '/api/v1/system/profiles',
            '/api/v1/profiles',
            '/api/v1/system/access',
            '/api/v1/access',
            '/api/v1/system/module-builder',
            '/api/v1/module-builder',
            '/api/v1/system/sso-providers',
            '/api/v1/sso-providers',
            '/api/v1/system/cluster/join',
            '/api/v1/system/updates/offline',
            '/api/v1/system/view-templates/clone',
        ];
        if (array_any($stepUpPrefixes, static fn(string $p): bool => str_starts_with($handlerPath, $p))) {
            return true;
        }

        return $handlerPath === '/api/v1/debugging/toggle'
            || $handlerPath === '/api/v1/system/debugging/toggle';
    }
}
