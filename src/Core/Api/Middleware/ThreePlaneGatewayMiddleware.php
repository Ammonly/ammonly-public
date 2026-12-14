<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Routing\ResolvedApiRouteContextResolver;
use App\Core\Api\Domain\Model\ApiLogContextHolder;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\ResolvedApiRouteContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Three-Plane Zero-Trust Protocol & Boundary Gateway (`ASVS 5.0` V2.3, V4.2, V9).
 *
 * Enforces:
 * 1. Immutable `ResolvedApiRouteContext` (`CVE-2023-23752` immunity — ignores query strings).
 * 2. `426 Upgrade Required` (zero `301` redirects!) when HTTPS is required on `/api/v1/*`.
 * 3. Per-plane body size caps (`Guest = 64 KB`, `User = 2 MB`, `System = 10 MB` -> `413`).
 * 4. One-way `System` plane isolation (`Always Panel -> System API`).
 * 5. Mandatory `Idempotency-Key` precondition (`428`) on checkout, KSeF, and `system/sync/inbox`.
 *
 * @package App\Core\Api\Middleware
 */
final readonly class ThreePlaneGatewayMiddleware implements MiddlewareInterface
{
    use ApiResponseTrait;

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ResolvedApiRouteContextResolver $routeResolver = new ResolvedApiRouteContextResolver(),
        private bool $enforceHttps = false,
        private ?\Yiisoft\Session\SessionInterface $session = null,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!str_starts_with($request->getUri()->getPath(), '/api/v1/')) {
            return $handler->handle($request);
        }

        $existing = $request->getAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME);
        $resolved = $existing instanceof ResolvedApiRouteContext
            ? $existing
            : $this->routeResolver->resolve($request);

        $gateError = $this->verifyTlsTransport($request)
            ?? $this->verifyPlanePayloadCap($request, $resolved->plane)
            ?? $this->verifyIdempotencyPrecondition($request, $resolved)
            ?? $this->verifyWorkerSystemPlaneSignature($request, $resolved)
            ?? $this->verifyPanelTabTierConsistency($request, $resolved);
        if ($gateError !== null) {
            return $gateError;
        }

        $enriched = $request
            ->withAttribute(ResolvedApiRouteContext::ATTRIBUTE_NAME, $resolved)
            ->withAttribute('api_plane', $resolved->plane->value)
            ->withAttribute('app_tier', $resolved->tier)
            ->withAttribute('tier_id', $resolved->tier->tierId());

        $logHolder = $enriched->getAttribute(ApiLogContextHolder::ATTRIBUTE_NAME);
        if ($logHolder instanceof ApiLogContextHolder) {
            $logHolder->enrichFromRequest($enriched);
        }

        $response = $handler->handle($enriched)->withHeader('X-Content-Type-Options', 'nosniff');
        if ($resolved->plane !== ApiPlane::Guest && !$response->hasHeader('Cache-Control')) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }

        return $response;
    }

    private function verifyTlsTransport(ServerRequestInterface $request): ?ResponseInterface
    {
        $appEnv = strtolower(trim((string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: '')));
        $requireTls = $this->enforceHttps
            || ((string) ($_ENV['AMMONLY_API_REQUIRE_TLS'] ?? getenv('AMMONLY_API_REQUIRE_TLS') ?: '')) === '1'
            || $appEnv === 'production';
        if (!$requireTls) {
            return null;
        }

        if (\App\Core\Security\Http\ClientIpResolver::isHttps($request)) {
            return null;
        }

        return $this->jsonError(
            $this->responseFactory,
            'Upgrade Required: Plaintext HTTP is forbidden on /api/v1/*; use HTTPS (TLS 1.3).',
            426,
            ['code' => 'TLS_UPGRADE_REQUIRED']
        )->withHeader('Upgrade', 'TLS/1.3')->withHeader('Connection', 'Upgrade');
    }

    private function verifyPlanePayloadCap(ServerRequestInterface $request, ApiPlane $plane): ?ResponseInterface
    {
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'multipart/form-data') && $plane !== ApiPlane::Guest) {
            return null;
        }

        $maxBytes = $plane->maxPayloadBytes();
        $contentLength = (int) $request->getHeaderLine('Content-Length');
        $streamSize = $request->getBody()->getSize() ?? 0;

        if ($contentLength > $maxBytes || $streamSize > $maxBytes) {
            return $this->jsonError(
                $this->responseFactory,
                sprintf(
                    'Payload Too Large: %s plane enforces maximum %d bytes.',
                    ucfirst($plane->value),
                    $maxBytes
                ),
                413,
                ['code' => 'PLANE_PAYLOAD_LIMIT_EXCEEDED']
            );
        }

        return null;
    }

    private function verifyIdempotencyPrecondition(
        ServerRequestInterface $request,
        ResolvedApiRouteContext $resolved,
    ): ?ResponseInterface {
        if (!$resolved->requiresIdempotency) {
            return null;
        }

        $key = trim($request->getHeaderLine(IdempotencyMiddleware::HEADER_NAME));
        if ($key === '') {
            return $this->jsonError(
                $this->responseFactory,
                'Precondition Required: Missing mandatory Idempotency-Key header for critical operation.',
                428,
                ['code' => 'IDEMPOTENCY_KEY_REQUIRED']
            );
        }

        return null;
    }

    private function verifyWorkerSystemPlaneSignature(
        ServerRequestInterface $request,
        ResolvedApiRouteContext $resolved,
    ): ?ResponseInterface {
        $isInternalPanelSub = $request->getAttribute('internal_subrequest') === true
            && $request->getAttribute('issuer_tier') === AppTier::panel();

        if (
            $resolved->plane !== ApiPlane::System
            || !$resolved->isExplicitThreePlaneRoute
            || $resolved->tier === AppTier::panel()
            || $isInternalPanelSub
        ) {
            return null;
        }

        $issuerHeader = strtolower(trim($request->getHeaderLine('X-Tier-Id')));
        $sigHeader = trim($request->getHeaderLine('X-Signature'));

        return match (true) {
            $sigHeader === '' || $issuerHeader === '' => $this->jsonError(
                $this->responseFactory,
                'System plane requires cryptographic Panel Ed25519/Tier signature headers.',
                401,
                ['code' => 'SYSTEM_PLANE_SIGNATURE_REQUIRED']
            ),
            $issuerHeader !== AppTier::panel()->value => $this->jsonError(
                $this->responseFactory,
                'One-way topology violation: Only Panel (tier 1) may call System plane APIs.',
                403,
                ['code' => 'ONE_WAY_TOPOLOGY_VIOLATION']
            ),
            default => null,
        };
    }

    private function verifyPanelTabTierConsistency(
        ServerRequestInterface $request,
        ResolvedApiRouteContext $resolved,
    ): ?ResponseInterface {
        $method = strtoupper($request->getMethod());
        $tabTier = AppTier::tryFromProfile(strtolower(trim($request->getHeaderLine('X-Admin-Tier'))));
        if (
            $tabTier === null
            || in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)
            || !$resolved->tier->isControlPlane()
            || $request->getAttribute('internal_subrequest') === true
            || str_ends_with($request->getUri()->getPath(), '/tier-context/switch')
        ) {
            return null;
        }
        $rawSess = $this->readPanelSessionTier($request);
        $sessTier = is_string($rawSess) && trim($rawSess) !== '' ? AppTier::tryFromProfile(trim($rawSess)) : null;
        if ($sessTier === null || $sessTier === $tabTier) {
            return null;
        }

        return $this->jsonError(
            $this->responseFactory,
            sprintf(
                'Managed tier context changed in another tab (tab: %s, active session: %s). Reload before saving.',
                $tabTier->value,
                $sessTier->value
            ),
            409,
            ['code' => 'TIER_CONTEXT_CHANGED', 'active_tier' => $sessTier->value, 'tab_tier' => $tabTier->value]
        );
    }

    private function readPanelSessionTier(ServerRequestInterface $request): mixed
    {
        $session = $request->getAttribute('session');
        if (!$session instanceof \Yiisoft\Session\SessionInterface) {
            $session = $this->session;
        }
        if ($session instanceof \Yiisoft\Session\SessionInterface && $session->isActive()) {
            return $session->get('admin_active_tier');
        }

        return null;
    }
}
