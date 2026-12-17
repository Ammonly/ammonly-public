<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\ApiKeyAccessPolicyValidator;
use App\Core\Api\Domain\Repository\ApiKeyRepositoryInterface;
use App\Core\Api\Presentation\Web\OpenApiDocController;
use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Security\Cryptography\TierCryptographicSigner;
use App\Core\Security\Cryptography\TierSignaturePayload;
use App\Core\Security\Cryptography\TierSignatureValidator;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Security\Tier\Contract\TierAuthenticationPolicyInterface;
use App\Core\Security\Tier\Policy\PublicSsoAndWebAuthnRouteMatcher;
use App\Core\Security\Tier\Policy\PublicTokenPageRouteMatcher;
use App\Core\Security\Tier\Policy\RoutePathNormalizer;
use App\Core\Security\Tier\Policy\ShopAuthenticationPolicy;
use App\Core\Security\Tier\Service\TierAuthenticationPolicyRegistry;
use App\Core\Tier\Application\Service\RequestTierResolver;
use App\Core\Tier\Domain\Model\AppTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * Universal Global Authentication Middleware enforcing Deny-by-Default (ADR 0001).
 *
 * Intercepts every incoming HTTP request across PSR-15 pipeline:
 * - Public universal and tier-specific routes are passed through.
 * - Private routes require authenticated CurrentUser session or valid Bearer API Token.
 * - Unauthenticated requests receive 401 Unauthorized (API/JSON) or 302 Redirect to /login (Web).
 *
 * @package App\Core\Security\Middleware
 */
final readonly class GlobalAuthenticationMiddleware implements MiddlewareInterface
{
    private const array UNIVERSAL_PUBLIC_EXACT = [
        '/robots.txt',
        '/sitemap.xml',
        '/feed.xml',
        '/google-shopping.xml',
        '/manifest.webmanifest',
        '/login',
        '/forgot-password',
        '/reset-password',
        '/unlock-account',
        '/mfa/verify',
        '/auth/login',
        '/auth/forgot-password',
        '/auth/reset-password',
        '/auth/request-unlock',
        '/auth/mfa',
        '/auth/mfa-verify',
        '/api/v1/auth/login',
        '/api/v1/auth/mfa-verify',
        '/api/v1/auth/forgot-password',
        '/api/v1/auth/reset-password',
        '/api/v1/user/locale',
        '/api/v1/logs/csp-violation',
        '/api/v1/logs/js-error',
        '/.well-known/caldav',
        '/.well-known/carddav',
    ];

    private const string API_V1_PREFIX = '/api/v1/';

    private const array UNIVERSAL_PUBLIC_PREFIXES = [
        '/assets/',
        '/public/',
    ];

    private TierAuthenticationPolicyRegistry $policyRegistry;
    private ?SessionInterface $session;
    private ApiKeyAccessPolicyValidator $apiKeyValidator;

    /**
     * @param Psr17Factory $responseFactory PSR-17 response factory.
     * @param CurrentUser $currentUser Active application user context.
     * @param string|null $systemApiToken Optional system API bearer token override.
     * @param TierAuthenticationPolicyRegistry|null $policyRegistry Per-tier authentication policy registry.
     * @param ApiKeyRepositoryInterface|null $apiKeyRepository Optional database API key repository.
     * @param SessionInterface|null $session Optional active session for storefront customer verification.
     */
    public function __construct(
        private Psr17Factory $responseFactory,
        private CurrentUser $currentUser,
        private ?string $systemApiToken = null,
        ?TierAuthenticationPolicyRegistry $policyRegistry = null,
        private ?ApiKeyRepositoryInterface $apiKeyRepository = null,
        ?SessionInterface $session = null,
        ?ApiKeyAccessPolicyValidator $apiKeyValidator = null,
    ) {
        $this->policyRegistry = $policyRegistry ?? new TierAuthenticationPolicyRegistry();
        $this->session = $session ?? SecurityAndTemplateConfigurator::getActiveSession();
        $this->apiKeyValidator = $apiKeyValidator ?? new ApiKeyAccessPolicyValidator();
    }

    /**
     * Processes request verifying authentication status unless matching public route allowlist.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $policy = $this->resolvePolicy($request);

        if ($this->isPublicFor($path, $policy, $request)) {
            return $handler->handle($request);
        }

        if ($this->isAuthenticated($request, $policy)) {
            return $handler->handle($request);
        }

        return $this->buildUnauthenticatedResponse($request, $policy);
    }

    /**
     * Checks if requested path is exempt from mandatory authentication.
     */
    public function isPublicRoute(string $path, ?ServerRequestInterface $request = null): bool
    {
        $effective = $request ?? $this->responseFactory->createServerRequest('GET', $path);

        return $this->isPublicFor($path, $this->resolvePolicy($effective), $effective);
    }

    /**
     * Public when the path is on the universal list, is a token page opened from an e-mail or document
     * (PublicTokenPageRouteMatcher, on every tier), or is public in the tier's own policy.
     */
    private function isPublicFor(
        string $path,
        TierAuthenticationPolicyInterface $policy,
        ServerRequestInterface $request,
    ): bool {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);

        return $this->isUniversalPublicRoute($path)
            || ($cleanPath !== null && PublicTokenPageRouteMatcher::matches($cleanPath, $policy->tier()->folderName()))
            || $policy->isPublicRoute($path, $request);
    }

    private function isUniversalPublicRoute(string $path): bool
    {
        $cleanPath = RoutePathNormalizer::normalizeForPolicy($path);
        if ($cleanPath === null) {
            return false;
        }
        if (
            in_array($cleanPath, self::UNIVERSAL_PUBLIC_EXACT, true)
            || PublicSsoAndWebAuthnRouteMatcher::matchesUniversal($cleanPath)
        ) {
            return true;
        }

        return array_any(
            self::UNIVERSAL_PUBLIC_PREFIXES,
            static fn(string $prefix): bool => str_starts_with($cleanPath, $prefix)
        ) || $this->isConfiguredPublicWebhookOrPortalRoute($cleanPath);
    }

    private function isConfiguredPublicWebhookOrPortalRoute(string $cleanPath): bool
    {
        if (str_starts_with($cleanPath, '/api/v1/integrations/')) {
            $allowed = RuntimeSettingResolver::getStringList('security.public_integration_webhook_paths');

            return $this->matchesConfiguredSubpath($cleanPath, '/api/v1/integrations/', $allowed);
        }
        if (str_starts_with($cleanPath, '/api/v1/portal/')) {
            $allowed = RuntimeSettingResolver::getStringList('security.public_portal_api_paths');

            return $this->matchesConfiguredSubpath($cleanPath, '/api/v1/portal/', $allowed);
        }

        return false;
    }

    /** @param list<string> $allowedSubpaths */
    private function matchesConfiguredSubpath(string $cleanPath, string $basePrefix, array $allowedSubpaths): bool
    {
        $normalizedClean = strtolower(rtrim($cleanPath, '/'));
        foreach ($allowedSubpaths as $item) {
            $sub = trim($item);
            if ($sub === '') {
                continue;
            }
            $candidate = str_starts_with($sub, self::API_V1_PREFIX)
                ? strtolower(rtrim($sub, '/'))
                : strtolower(rtrim($basePrefix . ltrim($sub, '/'), '/'));
            if ($normalizedClean === $candidate) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verifies if user session or API bearer token credentials are valid.
     */
    private function isAuthenticated(
        ServerRequestInterface $request,
        TierAuthenticationPolicyInterface $policy
    ): bool {
        if (OpenApiDocController::isOpenApiDocumentationRequest($request)) {
            return true;
        }
        if ($this->hasExplicitStatelessCredentials($request)) {
            return $this->isValidRequestApiToken($request, $policy)
                || $this->isVerifiedPanelInterTierRequest($request);
        }

        $isSessionAuthenticated = (!$this->currentUser->isGuest() && $this->currentUser->getId() !== null)
            || (
                $policy instanceof ShopAuthenticationPolicy
                && $policy->isCustomerRoute($request->getUri()->getPath())
                && $this->isShopCustomerAuthenticated($request)
            );

        return $isSessionAuthenticated
            || $this->isValidRequestApiToken($request, $policy)
            || $this->isVerifiedPanelInterTierRequest($request);
    }

    private function hasExplicitStatelessCredentials(ServerRequestInterface $request): bool
    {
        $hasTokenHeader = str_starts_with(trim($request->getHeaderLine('Authorization')), 'Bearer ')
            || trim($request->getHeaderLine('X-API-Key')) !== '';
        if ($hasTokenHeader) {
            return true;
        }

        return str_starts_with($request->getUri()->getPath(), self::API_V1_PREFIX)
            && trim($request->getHeaderLine('X-Signature')) !== '';
    }

    private function isVerifiedPanelInterTierRequest(ServerRequestInterface $request): bool
    {
        $sigHeader = trim($request->getHeaderLine('X-Signature'));
        $timestamp = (int) $request->getHeaderLine('X-Timestamp');
        $nonce = trim($request->getHeaderLine('X-Nonce'));
        $hasSignedHeaders = str_starts_with($request->getUri()->getPath(), self::API_V1_PREFIX)
            && strtolower(trim($request->getHeaderLine('X-Tier-Id'))) === AppTier::panel()->value
            && $sigHeader !== ''
            && $timestamp > 0
            && $nonce !== '';
        if (!$hasSignedHeaders) {
            return false;
        }

        $resolution = (new RequestTierResolver())->resolve($request);
        if ($resolution->isError() || $resolution->tier === null) {
            return false;
        }

        return $this->verifyPanelSignaturePayload($request, $resolution->tier, $resolution->normalizedPath);
    }

    private function verifyPanelSignaturePayload(
        ServerRequestInterface $request,
        AppTier $targetTier,
        string $normalizedPath
    ): bool {
        try {
            $stream = $request->getBody();
            $rawBody = (string) $stream;
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $payload = TierSignaturePayload::fromRaw(
                $request->getMethod(),
                $normalizedPath,
                (int) $request->getHeaderLine('X-Timestamp'),
                trim($request->getHeaderLine('X-Nonce')),
                $rawBody,
                $request->getUri()->getQuery(),
                $request->getHeaderLine('X-Actor-Token')
            );
            $validator = new TierSignatureValidator(new TierCryptographicSigner());

            return $validator->verifyForTarget(
                AppTier::panel(),
                $targetTier,
                $payload,
                trim($request->getHeaderLine('X-Signature'))
            )->isValid;
        } catch (\RuntimeException) {
            return false;
        }
    }

    private function extractRequestApiToken(ServerRequestInterface $request): string
    {
        $authHeader = $request->getHeaderLine('Authorization');
        if (str_starts_with($authHeader, 'Bearer ')) {
            return trim(substr($authHeader, 7));
        }

        return $request->hasHeader('X-API-Key') ? trim($request->getHeaderLine('X-API-Key')) : '';
    }

    private function isValidRequestApiToken(
        ServerRequestInterface $request,
        TierAuthenticationPolicyInterface $policy
    ): bool {
        $token = str_starts_with($request->getUri()->getPath(), self::API_V1_PREFIX)
            ? $this->extractRequestApiToken($request)
            : '';
        if ($token === '') {
            return false;
        }

        if (
            $policy->tier()->isControlPlane()
            && (
                ($this->systemApiToken !== null && $this->systemApiToken !== ''
                    && hash_equals($this->systemApiToken, $token))
                || $policy->isValidApiToken($token, $request)
            )
        ) {
            return true;
        }

        $apiKey = $this->apiKeyRepository?->findByToken($token);

        return $this->apiKeyValidator->isPermitted($apiKey, $request);
    }

    private function isShopCustomerAuthenticated(ServerRequestInterface $request): bool
    {
        $attrCustomerId = $request->getAttribute('shop_customer_id');
        if ($attrCustomerId !== null && (int) $attrCustomerId > 0) {
            return true;
        }

        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        if ($session !== null && $session->has('shop_customer_id')) {
            return (int) $session->get('shop_customer_id', 0) > 0;
        }

        return false;
    }

    /**
     * Creates appropriate unauthenticated response (401 JSON, 401 HX-Redirect, or 302 Web Redirect).
     */
    private function buildUnauthenticatedResponse(
        ServerRequestInterface $request,
        TierAuthenticationPolicyInterface $policy
    ): ResponseInterface {
        $path = $request->getUri()->getPath();
        $isApi = str_starts_with(strtolower($path), '/api/')
            || str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json');

        if ($isApi) {
            $response = $this->responseFactory->createResponse(401)
                ->withHeader('Content-Type', 'application/json');
            $response->getBody()->write((string) json_encode([
                'error'   => 'Unauthorized',
                'message' => 'Authentication required to access this resource.',
            ], JSON_THROW_ON_ERROR));
            return $response;
        }

        $loginTarget = $policy->resolveLoginUrl($request);

        if ($request->hasHeader('HX-Request')) {
            return $this->responseFactory->createResponse(401)
                ->withHeader('HX-Redirect', $loginTarget);
        }

        return $this->responseFactory->createResponse(302)
            ->withHeader('Location', $loginTarget);
    }

    private function resolvePolicy(ServerRequestInterface $request): TierAuthenticationPolicyInterface
    {
        return $this->policyRegistry->resolvePolicy($request);
    }
}
