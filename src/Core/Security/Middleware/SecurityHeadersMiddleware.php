<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Csp\CspDynamicPolicyInterface;
use App\Core\Security\Csp\CspNonceManager;
use App\Core\Security\Csp\CspNonceManagerInterface;
use App\Core\Tier\Application\Service\TierSearchIndexingPolicy;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Security Headers Middleware.
 *
 * Enforces essential HTTP security response headers including CSP Level 3 with nonces, HSTS,
 * X-Frame-Options, X-Content-Type-Options, and Referrer-Policy.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public const string INTERNAL_FRAME_SRC_HEADER = 'X-Ammonly-Frame-Src';

    private CspNonceManagerInterface $nonceManager;

    /**
     * SecurityHeadersMiddleware constructor.
     *
     * @param bool                          $reportCsp      Whether to append CSP violation reporting endpoint.
     * @param CspNonceManagerInterface|null $nonceManager   Optional CSP nonce manager instance.
     * @param TierSearchIndexingPolicy|null $indexingPolicy Optional per-tier search engine indexing gate.
     */
    public function __construct(
        private bool $reportCsp = true,
        ?CspNonceManagerInterface $nonceManager = null,
        private ?TierSearchIndexingPolicy $indexingPolicy = null,
    ) {
        $this->nonceManager = $nonceManager ?? new CspNonceManager();
    }

    /**
     * Process an incoming server request and append security headers to response.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $nonce = $this->nonceManager->regenerateNonce();
        $enrichedRequest = $request->withAttribute('csp_nonce', $nonce);
        $response = $handler->handle($enrichedRequest);
        $dynPolicy = $this->nonceManager instanceof CspDynamicPolicyInterface ? $this->nonceManager : null;
        $headerFrameSrc = $response->getHeaderLine(self::INTERNAL_FRAME_SRC_HEADER);
        $mergedFrameRaw = trim($headerFrameSrc . ' ' . implode(' ', $dynPolicy?->getAllowedFrameOrigins() ?? []));
        $extraFrames = $this->extractSafeFrameOrigins($mergedFrameRaw);
        $response = $response->withoutHeader(self::INTERNAL_FRAME_SRC_HEADER);
        $scriptExtra = implode(' ', $dynPolicy?->getAllowedScriptOrigins() ?? []);
        $connectExtra = implode(' ', $dynPolicy?->getAllowedConnectOrigins() ?? []);
        $ttExtra = implode(' ', $dynPolicy?->getAllowedTrustedTypesPolicies() ?? []);
        $scriptSrc = "script-src 'self' 'nonce-{$nonce}'" . ($scriptExtra !== '' ? ' ' . $scriptExtra : '');
        $connectSrc = "connect-src 'self'" . ($connectExtra !== '' ? ' ' . $connectExtra : '');
        $frameSrc = "frame-src 'self' blob: data:" . ($extraFrames !== '' ? ' ' . $extraFrames : '');
        $trustedTypes = 'trusted-types ammonly-policy default svelte-trusted-html'
            . ($ttExtra !== '' ? ' ' . $ttExtra : '') . " 'allow-duplicates'";

        $imgSrc = $this->isRestrictedAdminOrWorkspaceTier($enrichedRequest)
            ? "img-src 'self' data: blob:"
            : "img-src 'self' data: https: blob:";

        $cspDirectives = [
            "default-src 'self'",
            $scriptSrc,
            "script-src-attr 'none'",
            "style-src 'self' 'unsafe-inline'",
            "font-src 'self' data:",
            $imgSrc,
            $connectSrc,
            "object-src 'none'",
            $frameSrc,
            "worker-src 'self' blob:",
            "manifest-src 'self'",
            "media-src 'self' data:",
            "frame-ancestors 'self'",
            "base-uri 'none'",
            "form-action 'self'",
            "require-trusted-types-for 'script'",
            $trustedTypes,
        ];

        if ($this->isHttps($request)) {
            $cspDirectives[] = "upgrade-insecure-requests";
        }

        if ($this->reportCsp) {
            $cspDirectives[] = "report-uri /api/v1/logs/csp-violation";
            $cspDirectives[] = "report-to csp-endpoint";
        }

        $permissionsPolicy = [
            'accelerometer=()',
            'autoplay=()',
            'camera=()',
            'cross-origin-isolated=()',
            'display-capture=()',
            'encrypted-media=()',
            'fullscreen=(self)',
            'geolocation=()',
            'gyroscope=()',
            'magnetometer=()',
            'microphone=(self)',
            'midi=()',
            'payment=()',
            'picture-in-picture=()',
            'publickey-credentials-get=(self)',
            'screen-wake-lock=()',
            'sync-xhr=()',
            'usb=()',
            'xr-spatial-tracking=()',
        ];

        $enrichedResponse = $response
            ->withHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Permitted-Cross-Domain-Policies', 'none')
            ->withHeader('X-XSS-Protection', '0')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->withHeader('Permissions-Policy', implode(', ', $permissionsPolicy));

        $enrichedResponse = $this->applyAuthenticatedHtmlCacheHeaders($enrichedRequest, $enrichedResponse);

        if (!$enrichedResponse->hasHeader('Cross-Origin-Resource-Policy')) {
            $enrichedResponse = $enrichedResponse->withHeader('Cross-Origin-Resource-Policy', 'same-origin');
        }

        if (!$enrichedResponse->hasHeader('X-Frame-Options')) {
            $enrichedResponse = $enrichedResponse->withHeader('X-Frame-Options', 'SAMEORIGIN');
        }

        if (!$enrichedResponse->hasHeader('Content-Security-Policy')) {
            $enrichedResponse = $enrichedResponse->withHeader(
                'Content-Security-Policy',
                implode('; ', $cspDirectives)
            );
        }

        $forcedRobots = $this->indexingPolicy?->resolveForcedRobotsDirective($enrichedRequest);
        if ($forcedRobots !== null) {
            $enrichedResponse = $enrichedResponse->withHeader('X-Robots-Tag', $forcedRobots);
        }

        if ($this->reportCsp && !$enrichedResponse->hasHeader('Reporting-Endpoints')) {
            $enrichedResponse = $enrichedResponse->withHeader(
                'Reporting-Endpoints',
                'csp-endpoint="/api/v1/logs/csp-violation"'
            );
        }

        return $enrichedResponse;
    }

    private function extractSafeFrameOrigins(string $rawHeader): string
    {
        if (trim($rawHeader) === '') {
            return '';
        }
        $origins = [];
        foreach (preg_split('/\s+/', trim($rawHeader)) ?: [] as $candidate) {
            if (preg_match('#^https://[a-z0-9.-]+(?::\d+)?$#i', $candidate) === 1) {
                $origins[strtolower($candidate)] = strtolower($candidate);
            }
        }

        return implode(' ', array_values($origins));
    }

    private function isRestrictedAdminOrWorkspaceTier(ServerRequestInterface $request): bool
    {
        $rawAttr = $request->getAttribute('active_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier')
            ?? '';
        $attrTier = is_string($rawAttr) ? strtolower(trim($rawAttr)) : '';
        if ($attrTier !== '') {
            return in_array($attrTier, ['panel', 'workspace'], true);
        }
        $path = strtolower($request->getUri()->getPath());

        return $path === '/panel'
            || str_starts_with($path, '/panel/')
            || $path === '/workspace'
            || str_starts_with($path, '/workspace/');
    }

    private function applyAuthenticatedHtmlCacheHeaders(
        ServerRequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $path = strtolower($request->getUri()->getPath());
        $isHtmx = $request->getHeaderLine('HX-Request') === 'true'
            || str_contains($path, '/htmx/')
            || $request->hasHeader('X-Ammonly-Surface');
        $isHtml = str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/html');
        $hasSessCookie = str_contains($request->getHeaderLine('Cookie'), '_sess=')
            || array_any(
                array_keys($request->getCookieParams()),
                static fn(int|string $k): bool => str_ends_with((string) $k, '_sess')
            );
        $hasAuthSession = $hasSessCookie
            || $request->getAttribute('authenticated_user_id') !== null
            || $this->isRestrictedAdminOrWorkspaceTier($request);

        if (($isHtml || $isHtmx) && $hasAuthSession && !$response->hasHeader('Cache-Control')) {
            $response = $response->withHeader('Cache-Control', 'no-store, private');
        }
        if ($isHtml || $isHtmx) {
            $response = $this->mergeVaryTokens($response, ['HX-Request', 'X-Ammonly-Surface']);
        }

        return $response;
    }

    /** @param list<string> $requiredTokens */
    private function mergeVaryTokens(ResponseInterface $response, array $requiredTokens): ResponseInterface
    {
        $existing = array_filter(array_map('trim', explode(',', $response->getHeaderLine('Vary'))));
        $lowerSeen = array_map('strtolower', $existing);
        foreach ($requiredTokens as $tok) {
            if (!in_array(strtolower($tok), $lowerSeen, true)) {
                $existing[] = $tok;
                $lowerSeen[] = strtolower($tok);
            }
        }

        return $response->withHeader('Vary', implode(', ', $existing));
    }

    private function isHttps(ServerRequestInterface $request): bool
    {
        return \App\Core\Security\Http\ClientIpResolver::isHttps($request);
    }
}
