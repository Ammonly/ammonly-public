<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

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
        $extraFrames = $this->extractSafeFrameOrigins($response->getHeaderLine(self::INTERNAL_FRAME_SRC_HEADER));
        $response = $response->withoutHeader(self::INTERNAL_FRAME_SRC_HEADER);
        $frameSrc = "frame-src 'self' blob: data:" . ($extraFrames !== '' ? ' ' . $extraFrames : '');

        $cspDirectives = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            "font-src 'self' data:",
            "img-src 'self' data: https: blob:",
            "connect-src 'self'",
            "object-src 'none'",
            $frameSrc,
            "worker-src 'self' blob:",
            "manifest-src 'self'",
            "media-src 'self' data:",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "require-trusted-types-for 'script'",
            "trusted-types ammonly-policy default svelte-trusted-html 'allow-duplicates'",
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
            'microphone=()',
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
            ->withHeader('X-XSS-Protection', '0')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Cross-Origin-Opener-Policy', 'same-origin')
            ->withHeader('Permissions-Policy', implode(', ', $permissionsPolicy));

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

    private function isHttps(ServerRequestInterface $request): bool
    {
        return \App\Core\Security\Http\ClientIpResolver::isHttps($request);
    }
}
