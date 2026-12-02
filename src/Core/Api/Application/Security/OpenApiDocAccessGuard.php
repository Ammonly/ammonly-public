<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Model\TierDescriptor;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Shared\Infrastructure\Config\ApiAuthConfigLoader;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * HKDF-derived `doc_token` signer/verifier and CBAC + tier isolation guard for OpenAPI documentation.
 */
final readonly class OpenApiDocAccessGuard
{
    private const int DOC_TOKEN_TTL = 3600;
    private const string HKDF_INFO = 'ammonly-openapi-doc-token-v1';

    public static function generateToken(?int $timestamp = null, string $tierScope = 'any', int $userId = 0): string
    {
        $secret = self::resolveDerivedSecret();
        $scope = self::normalizeScope($tierScope);
        if ($secret === null || $scope === '') {
            return '';
        }

        $ts = $timestamp ?? time();
        $uid = max(0, $userId);
        $sig = hash_hmac('sha256', "openapi_doc:{$ts}:{$scope}:{$uid}", $secret);

        return "{$ts}.{$scope}.{$uid}.{$sig}";
    }

    public static function hasValidToken(ServerRequestInterface $request): bool
    {
        $secret = self::resolveDerivedSecret();
        $queryParams = $request->getQueryParams();
        $rawToken = isset($queryParams['doc_token']) && is_string($queryParams['doc_token'])
            ? trim($queryParams['doc_token'])
            : '';
        $parts = explode('.', $rawToken);
        $hasValidShape = $secret !== null
            && count($parts) === 4
            && ctype_digit($parts[0])
            && ctype_digit($parts[2])
            && $parts[3] !== '';
        if (!$hasValidShape) {
            return false;
        }

        [$tsStr, $scope, $uidStr, $sig] = $parts;
        if ($scope === '' || self::normalizeScope($scope) !== $scope) {
            return false;
        }
        $expected = hash_hmac('sha256', "openapi_doc:{$tsStr}:{$scope}:{$uidStr}", $secret);
        $isFreshAndSigned = abs(time() - (int) $tsStr) <= self::DOC_TOKEN_TTL && hash_equals($expected, $sig);

        return $isFreshAndSigned && self::isTokenScopeAllowedForRequest($scope, $request);
    }

    public static function authorizeSessionRequest(
        ServerRequestInterface $request,
        ?string $requestedTier,
        ?PermissionContextFactory $contextFactory,
        ?PermissionGuard $permissionGuard,
        ?string $appProfile,
        ResponseFactoryInterface $responseFactory
    ): ?ResponseInterface {
        if ($contextFactory === null || $permissionGuard === null) {
            return self::forbidden($responseFactory, 'Forbidden: API documentation authorization guard unavailable.');
        }

        $ctx = $contextFactory->createFromRequest($request);
        if (!$ctx->isAuthenticated() || !$permissionGuard->canTool($ctx, 'api_documentation')) {
            return self::forbidden($responseFactory, 'Forbidden: API documentation capability required.');
        }

        $actorTier = AppTier::tryFromTierId($ctx->actorTierId)
            ?? ($appProfile !== null ? AppTier::tryFromProfile($appProfile) : null);
        $denialReason = ($actorTier !== null && !$actorTier->isPanel())
            ? self::resolveCrossTierDenial($actorTier, $requestedTier)
            : null;

        return $denialReason !== null ? self::forbidden($responseFactory, $denialReason) : null;
    }

    public static function enforceControllerRequest(
        ?ServerRequestInterface $request,
        ?string $requestedTier,
        ?PermissionContextFactory $contextFactory,
        ?PermissionGuard $permissionGuard,
        ?string $appProfile,
        ResponseFactoryInterface $responseFactory
    ): ?ResponseInterface {
        if ($request === null || self::hasValidToken($request)) {
            return null;
        }
        if ($contextFactory !== null || $permissionGuard !== null) {
            return self::authorizeSessionRequest(
                $request,
                $requestedTier,
                $contextFactory,
                $permissionGuard,
                $appProfile,
                $responseFactory,
            );
        }

        $actorTier = self::resolveActorTier($request, $appProfile, null);
        $denial = ($actorTier !== null && !$actorTier->isPanel())
            ? self::resolveCrossTierDenial($actorTier, $requestedTier)
            : null;

        return $denial !== null ? self::forbidden($responseFactory, $denial) : null;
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
            return $actorTier->isPanel() ? 'all' : $actorTier->value;
        }
        if ($requestedTier !== null) {
            return $requestedTier->value;
        }

        return $isAllTiers ? '' : AppTier::from('panel')->value;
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
            $target = is_string($attrTier) && $attrTier !== '' ? $attrTier : 'panel';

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
        if ($desc !== null ? $desc->hasCapability('control_plane') : $tier->isPanel()) {
            return !self::isSalesConversionOnlyPath($path);
        }

        $isStorefront = $desc !== null ? $desc->hasCapability('storefront') : $tier->isShop();

        return $isStorefront
            ? (str_starts_with($path, '/api/v1/' . $tier->value) || str_starts_with($path, '/api/v1/shop'))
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
        $isControlPlane = $desc !== null ? $desc->hasCapability('control_plane') : $tier->isPanel();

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
        $hasCommerce = $desc !== null ? $desc->hasCapability('commerce_catalog') : ($tier->value === 'crm');
        $hasSalesConv = $desc !== null ? $desc->hasCapability('sales_conversions') : ($tier->value === 'crm');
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
        $active = $compiled !== null && $compiled->activeModules !== []
            ? $compiled->activeModules
            : \App\Core\Tier\Application\Policy\TierDescriptorCompatHelper::modules($desc);
        if ($desc === null || !$desc->isExtensionTier || $active === []) {
            return true;
        }
        $modPrefixes = [
            '/api/v1/mail'      => ['webmail', 'mail_accounts'],
            '/api/v1/calendar'  => ['calendar'],
            '/api/v1/documents' => ['documents'],
            '/api/v1/comments'  => ['comments'],
            '/api/v1/mentions'  => ['comments'],
            '/api/v1/maps'      => ['maps'],
            '/api/v1/pdf'       => ['pdf_templates'],
            '/api/v1/tickets'   => ['tickets'],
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
        $prefixes = ['/api/v1/tax', '/api/v1/currencies', '/api/v1/inventory', '/api/v1/discounts', '/api/v1/quotes'];

        return array_any($prefixes, static fn(string $p): bool => str_starts_with($path, $p));
    }

    private static function isSalesConversionOnlyPath(string $path): bool
    {
        return str_starts_with($path, '/api/v1/quotes/convert-to-order')
            || str_starts_with($path, '/api/v1/inventory/calculate')
            || (bool) preg_match('#^/api/v1/inquiries/[^/]+/convert-to-opportunity$#', $path)
            || (bool) preg_match('#^/api/v1/carts/[^/]+/convert/#', $path);
    }

    private static function normalizeScope(string $tierScope): string
    {
        $clean = strtolower(trim($tierScope));
        if ($clean === '*' || $clean === 'any') {
            return 'any';
        }
        if ($clean === 'all') {
            return 'all';
        }
        $tier = AppTier::tryFromProfile($clean);

        return $tier !== null ? $tier->value : '';
    }

    private static function resolveDerivedSecret(): ?string
    {
        $masterKey = AppSecretKeyResolver::resolveMasterKey([
            'APP_KEY',
            'AMMONLY_APP_KEY',
            'AMMONLY_APP_SECRET',
            'AMMONLY_TIER_KEY_PANEL',
        ]);
        $raw = ($masterKey !== null && trim($masterKey) !== '')
            ? trim($masterKey)
            : trim(ApiAuthConfigLoader::getSystemApiToken());
        if ($raw === '') {
            return null;
        }

        return hash_hkdf('sha256', $raw, 32, self::HKDF_INFO);
    }

    private static function forbidden(ResponseFactoryInterface $factory, string $message): ResponseInterface
    {
        $res = $factory->createResponse(403)->withHeader('Content-Type', 'application/json; charset=UTF-8');
        $res->getBody()->write((string) json_encode(['success' => false, 'error' => $message], JSON_THROW_ON_ERROR));

        return $res;
    }
}
