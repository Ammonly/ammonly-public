<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\{Config\ApiAuthConfigLoader, Http\ApiJsonResponder};
use Psr\Http\Message\{ResponseFactoryInterface, ResponseInterface, ServerRequestInterface};

/**
 * HKDF-derived `doc_token` signer/verifier and CBAC + tier isolation guard for OpenAPI documentation.
 */
final readonly class OpenApiDocAccessGuard
{
    private const int DEFAULT_DOC_TOKEN_TTL = 3600;
    private const string HKDF_INFO = 'ammonly-openapi-doc-token-v1';

    public static function generateToken(
        ?int $timestamp = null, string $tierScope = 'any', int $userId = 0, ?string $sessionId = null
    ): string {
        $secret = self::resolveDerivedSecret();
        $scope = self::normalizeScope($tierScope);
        if ($secret === null || $scope === '') {
            return '';
        }
        $ts = $timestamp ?? time();
        $uid = max(0, $userId);
        $sessBind = self::computeSessionBindingTag($secret, $sessionId ?? self::resolveRequestSessionId(null));
        $sig = hash_hmac('sha256', "openapi_doc:{$ts}:{$scope}:{$uid}:{$sessBind}", $secret);

        return "{$ts}.{$scope}.{$uid}.{$sessBind}.{$sig}";
    }

    public static function hasValidToken(ServerRequestInterface $request): bool
    {
        $secret = self::resolveDerivedSecret();
        $rawToken = is_string($request->getQueryParams()['doc_token'] ?? null)
            ? trim($request->getQueryParams()['doc_token'])
            : '';
        $parts = explode('.', $rawToken);
        $validShape = $secret !== null && count($parts) === 5
            && ctype_digit($parts[0]) && ctype_digit($parts[2]) && $parts[3] !== '' && $parts[4] !== '';
        if (!$validShape) {
            return false;
        }
        [$tsStr, $scope, $uidStr, $sessBind, $sig] = $parts;
        if ($scope === '' || self::normalizeScope($scope) !== $scope) {
            return false;
        }
        $expected = hash_hmac('sha256', "openapi_doc:{$tsStr}:{$scope}:{$uidStr}:{$sessBind}", $secret);
        $ttl = RuntimeSettingResolver::getInt('openapi.doc_token_ttl_seconds', maxBound: 86400);
        $effectiveTtl = $ttl > 0 ? $ttl : self::DEFAULT_DOC_TOKEN_TTL;

        return abs(time() - (int) $tsStr) <= $effectiveTtl
            && hash_equals($expected, $sig)
            && self::matchesBoundSessionAndActor($request, $secret, (int) $uidStr, $sessBind)
            && self::isTokenScopeAllowedForRequest($scope, $request);
    }

    public static function authorizeSessionRequest(
        ServerRequestInterface $request, ?string $requestedTier, ?PermissionContextFactory $contextFactory,
        ?PermissionGuard $permissionGuard, ?string $appProfile, ResponseFactoryInterface $responseFactory
    ): ?ResponseInterface {
        if ($contextFactory === null || $permissionGuard === null) {
            return self::forbidden(
                $responseFactory, 'Forbidden: API documentation authorization guard unavailable.', $request
            );
        }
        $ctx = $contextFactory->createFromRequest($request);
        if (!$ctx->isAuthenticated() || !$permissionGuard->canTool($ctx, 'api_documentation')) {
            return self::forbidden($responseFactory, 'Forbidden: API documentation capability required.', $request);
        }
        $actorTier = AppTier::tryFromTierId($ctx->actorTierId)
            ?? ($appProfile !== null ? AppTier::tryFromProfile($appProfile) : null);
        $denialReason = ($actorTier !== null && !$actorTier->isControlPlane())
            ? self::resolveCrossTierDenial($actorTier, $requestedTier)
            : null;

        return $denialReason !== null ? self::forbidden($responseFactory, $denialReason, $request) : null;
    }

    public static function enforceControllerRequest(
        ?ServerRequestInterface $request, ?string $requestedTier, ?PermissionContextFactory $contextFactory,
        ?PermissionGuard $permissionGuard, ?string $appProfile, ResponseFactoryInterface $responseFactory
    ): ?ResponseInterface {
        if ($request === null || self::hasValidToken($request)) {
            return null;
        }

        return self::authorizeSessionRequest(
            $request, $requestedTier, $contextFactory, $permissionGuard, $appProfile, $responseFactory
        );
    }

    public static function resolveRequestSessionId(?ServerRequestInterface $request): ?string
    {
        if ($request !== null) {
            foreach ($request->getCookieParams() as $name => $val) {
                $cookie = (string) $name;
                $matches = array_any(
                    AppTier::cases(),
                    static fn(AppTier $t): bool => $t->matchesSessionCookieName($cookie)
                );
                if ($matches && is_string($val) && trim($val) !== '') {
                    return trim($val);
                }
            }
        }
        $active = SecurityAndTemplateConfigurator::getActiveSession();

        return ($active !== null && $active->isActive()) ? $active->getId() : null;
    }

    private static function computeSessionBindingTag(string $secret, ?string $sessionId): string
    {
        $clean = trim((string) $sessionId);

        return $clean === '' ? '0' : substr(hash_hmac('sha256', 'doc_sess:' . $clean, $secret), 0, 16);
    }

    private static function matchesBoundSessionAndActor(
        ServerRequestInterface $request, string $secret, int $tokenUserId, string $sessBind
    ): bool {
        if ($sessBind !== '0') {
            $reqSess = self::resolveRequestSessionId($request);
            if ($reqSess === null || !hash_equals($sessBind, self::computeSessionBindingTag($secret, $reqSess))) {
                return false;
            }
        }
        $reqActorId = self::resolveActorUserId($request);

        return $tokenUserId <= 0 || $reqActorId <= 0 || $tokenUserId === $reqActorId;
    }

    public static function resolveActorTier(
        ?ServerRequestInterface $request,
        ?string $appProfile,
        ?AppTier $fallbackTier
    ): ?AppTier {
        $permCtx = $request?->getAttribute('permission_context');
        $attrTierId = $request?->getAttribute('actor_tier_id');
        $user = $request?->getAttribute('user');
        $tierId = match (true) {
            $permCtx instanceof PermissionContext && $permCtx->actorTierId > 0 => $permCtx->actorTierId,
            is_int($attrTierId) && $attrTierId > 0 => $attrTierId,
            is_array($user) && isset($user['tier_id']) && is_numeric($user['tier_id']) => (int) $user['tier_id'],
            default => 0,
        };
        if ($tierId > 0) {
            return AppTier::tryFromTierId($tierId);
        }

        return ($appProfile !== null ? AppTier::tryFromProfile($appProfile) : null) ?? $fallbackTier;
    }

    public static function resolveActorUserId(ServerRequestInterface $request): int
    {
        $permCtx = $request->getAttribute('permission_context');
        if ($permCtx instanceof PermissionContext && $permCtx->actorUserId > 0) {
            return $permCtx->actorUserId;
        }
        $user = $request->getAttribute('user');

        return is_array($user) && isset($user['id']) && is_numeric($user['id']) ? max(0, (int) $user['id']) : 0;
    }

    public static function resolveSessionTokenScope(
        ?AppTier $actorTier,
        ?AppTier $requestedTier,
        bool $isAllTiers
    ): string {
        if ($actorTier !== null) {
            return $actorTier->isControlPlane() ? 'all' : $actorTier->value;
        }
        if ($requestedTier !== null) {
            return $requestedTier->value;
        }

        return $isAllTiers ? '' : AppTier::controlPlane()->value;
    }

    private static function resolveCrossTierDenial(AppTier $actorTier, ?string $requestedTier): ?string
    {
        if ($requestedTier !== null && strtolower($requestedTier) === 'all') {
            return 'Forbidden: Unified specification requires Panel tier.';
        }
        $targetTier = $requestedTier !== null && $requestedTier !== ''
            ? AppTier::tryFromProfile($requestedTier)
            : $actorTier;

        return ($targetTier === null || $targetTier !== $actorTier)
            ? 'Forbidden: Cross-tier API documentation access denied.'
            : null;
    }

    private static function isTokenScopeAllowedForRequest(string $scope, ServerRequestInterface $request): bool
    {
        $isGlobalScope = $scope === 'any' || $scope === 'all';
        $path = '/' . trim($request->getUri()->getPath(), '/');
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        $tierOrAll = $tierAlt !== '' ? $tierAlt . '|all' : 'all';
        if (
            preg_match('#^/api/v1/(' . $tierOrAll . ')(?:/openapi\.json)?$#', $path, $m) === 1
            || preg_match('#^(?:/(?:' . $tierAlt . '))?/(?:api|docs)/(' . $tierOrAll . ')$#', $path, $m) === 1
            || ($tierAlt !== ''
                && preg_match('#^/(' . $tierAlt . ')/(?:api|docs(?:/openapi\.json)?)$#', $path, $m) === 1)
        ) {
            return $isGlobalScope || $m[1] === $scope;
        }

        if (in_array($path, ['/api/v1/openapi.json', '/docs/openapi.json', '/api', '/docs'], true)) {
            $attrTier = $request->getAttribute('tierName');
            $target = is_string($attrTier) && $attrTier !== '' ? $attrTier : AppTier::controlPlane()->value;

            return $isGlobalScope || $scope === $target;
        }

        return false;
    }

    public static function isPathAllowedForTier(
        string $path,
        AppTier $tier,
        ?TierCompiledManifest $compiled = null
    ): bool {
        $desc = TierRegistry::descriptor($tier->value);
        $tierAlt = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), TierRegistry::names()));
        if (self::isCrossTierOrInactiveEnginePath($path, $tier, $tierAlt, $desc, $compiled)) {
            return false;
        }
        if ($desc !== null ? $desc->hasCapability('control_plane') : $tier->isControlPlane()) {
            return !self::isSalesConversionOnlyPath($path);
        }

        $isStorefront = $desc !== null
            ? ($desc->hasCapability('cms') || $desc->hasCapability('storefront'))
            : $tier->hasCapability('cms');

        return $isStorefront
            ? (str_starts_with($path, '/api/v1/' . $tier->value) || str_starts_with($path, '/api/v1/cms'))
            : self::isWorkloadPathPermitted($path, $tier, $desc, $compiled);
    }

    private static function isCrossTierOrInactiveEnginePath(
        string $path,
        AppTier $tier,
        string $tierAlt,
        ?TierDescriptor $desc,
        ?TierCompiledManifest $compiled,
    ): bool {
        $engineRegex = '#^/api/v1/(?:(?:' . $tierAlt . ')/)?(?:(?:system|user|guest)/)?engine/([a-z0-9_]+)(?:/|$)#';
        if ($compiled !== null && $compiled->activeModules !== []
            && preg_match($engineRegex, $path, $m) === 1 && !in_array($m[1], $compiled->activeModules, true)
        ) {
            return true;
        }
        $isControlPlane = $desc !== null ? $desc->hasCapability('control_plane') : $tier->isControlPlane();

        return !$isControlPlane
            && $tierAlt !== ''
            && preg_match('#^/api/v1/(' . $tierAlt . ')(?:/|$)#', $path, $tm) === 1
            && $tm[1] !== $tier->value;
    }

    private static function isWorkloadPathPermitted(
        string $path,
        AppTier $tier,
        ?TierDescriptor $desc,
        ?TierCompiledManifest $compiled,
    ): bool {
        if (self::isAdminOnlyPath($path)) {
            return false;
        }
        $hasCommerce = $desc !== null ? $desc->hasCapability('commerce_catalog') : ($tier->value === 'workspace');
        $hasSalesConv = $desc !== null ? $desc->hasCapability('sales_conversions') : ($tier->value === 'workspace');
        $hasDav = $desc !== null ? $desc->hasCapability('dav') : true;

        return ($hasCommerce || !self::isCrmCommerceOnlyPath($path))
            && ($hasSalesConv || !self::isSalesConversionOnlyPath($path))
            && ($hasDav || !str_starts_with($path, '/api/v1/dav'))
            && self::isModuleEndpointAllowedOnCustomTier($path, $desc, $compiled);
    }

    private static function isModuleEndpointAllowedOnCustomTier(
        string $path,
        ?TierDescriptor $desc,
        ?TierCompiledManifest $compiled
    ): bool {
        $descModules = $desc !== null ? $desc->modules : [];
        $active = $compiled !== null && $compiled->activeModules !== []
            ? $compiled->activeModules
            : $descModules;
        if ($desc === null || !$desc->isExtensionTier || $active === []) {
            return true;
        }
        $modPrefixes = [
            '/api/v1/mail' => ['webmail', 'mail_accounts'], '/api/v1/calendar' => ['calendar'],
            '/api/v1/documents' => ['documents'], '/api/v1/comments' => ['comments'],
            '/api/v1/mentions' => ['comments'], '/api/v1/maps' => ['maps'],
            '/api/v1/pdf' => ['pdf_templates'], '/api/v1/tickets' => ['tickets'],
        ];
        foreach ($modPrefixes as $pfx => $reqMods) {
            if (str_starts_with($path, $pfx)) {
                return array_intersect($reqMods, $active) !== [];
            }
        }

        return true;
    }

    private static function isAdminOnlyPath(string $path): bool
    {
        $prefixes = [
            '/api/v1/system/context', '/api/v1/instance', '/api/v1/about', '/api/v1/audit', '/api/v1/cron',
            '/api/v1/layout', '/api/v1/settings', '/api/v1/structure', '/api/v1/access', '/api/v1/users/',
            '/api/v1/admin/',
        ];

        return array_any($prefixes, static fn(string $p): bool => str_starts_with($path, $p));
    }

    private static function isCrmCommerceOnlyPath(string $path): bool
    {
        $prefixes = ['/api/v1/tax', '/api/v1/currencies', '/api/v1/line-items', '/api/v1/discounts', '/api/v1/quotes'];

        return array_any($prefixes, static fn(string $p): bool => str_starts_with($path, $p));
    }

    private static function isSalesConversionOnlyPath(string $path): bool
    {
        return str_starts_with($path, '/api/v1/quotes/convert-to-order')
            || str_starts_with($path, '/api/v1/line-items/calculate')
            || (bool) preg_match('#^/api/v1/inquiries/[^/]+/convert-to-opportunity$#', $path)
            || (bool) preg_match('#^/api/v1/carts/[^/]+/convert/#', $path);
    }

    private static function normalizeScope(string $tierScope): string
    {
        $clean = strtolower(trim($tierScope));
        if ($clean === '*' || $clean === 'any' || $clean === 'all') {
            return $clean === '*' ? 'any' : $clean;
        }

        $tier = AppTier::tryFromProfile($clean);

        return $tier !== null ? $tier->value : '';
    }

    private static function resolveDerivedSecret(): ?string
    {
        $masterKey = AppSecretKeyResolver::resolveMasterKey([
            'APP_KEY', 'AMMONLY_APP_KEY', 'AMMONLY_APP_SECRET', 'AMMONLY_TIER_KEY_PANEL',
        ]);
        $raw = ($masterKey !== null && trim($masterKey) !== '')
            ? trim($masterKey)
            : trim(ApiAuthConfigLoader::getSystemApiToken());

        return $raw !== '' ? hash_hkdf('sha256', $raw, 32, self::HKDF_INFO) : null;
    }

    private static function forbidden(
        ResponseFactoryInterface $factory, string $message, ServerRequestInterface $request
    ): ResponseInterface {
        return (new ApiJsonResponder($factory))->error($message, 403, null, null, $request);
    }
}
