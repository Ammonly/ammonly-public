<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Csrf;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Core\Theme\Domain\Contract\UiPreferencesContract;
use App\Shared\Http\ParsedUri;
use App\Shared\Http\SafeUriParser;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Same-Origin Provenance Policy for Idempotent Unauthenticated UI Preference Endpoints.
 *
 * Allows unauthenticated visitors whose guest session timed out (`idle_timeout`) while a tab
 * remained open to execute tier-allowlisted cookie preference switches (`POST /switch-theme`,
 * `POST /switch-ui-mode`) on the first attempt when browser Fetch Metadata / Origin / Referer
 * headers prove same-origin provenance, while strictly rejecting cross-origin requests and
 * never bypassing CSRF for authenticated actors.
 */
final readonly class GuestUiPreferenceSameOriginPolicy
{
    private const array GUEST_PREFERENCE_PATHS = ['/switch-theme', '/switch-ui-mode'];

    private TrustedDomainService $trustedDomains;

    public function __construct(?TrustedDomainService $trustedDomains = null)
    {
        $this->trustedDomains = $trustedDomains ?? new TrustedDomainService();
    }

    public function isPermittedGuestPreferenceRequest(
        ServerRequestInterface $request,
        bool $hasAuthenticatedActor,
    ): bool {
        $isCandidate = !$hasAuthenticatedActor
            && strtoupper($request->getMethod()) === 'POST'
            && $this->isGuestPreferencePath($request->getUri()->getPath());
        if (!$isCandidate) {
            return false;
        }

        return $this->hasVerifiedSameOriginProvenance($request);
    }

    private function isGuestPreferencePath(string $rawPath): bool
    {
        $normalized = '/' . ltrim(strtolower(trim($rawPath)), '/');
        if (in_array($normalized, self::GUEST_PREFERENCE_PATHS, true)) {
            return true;
        }

        $tierPrefix = UiPreferencesContract::extractTierFromPath($normalized);
        $stripped = $tierPrefix !== null ? substr($normalized, strlen('/' . $tierPrefix)) : '';

        return in_array($stripped, self::GUEST_PREFERENCE_PATHS, true);
    }

    private function hasVerifiedSameOriginProvenance(ServerRequestInterface $request): bool
    {
        $secFetch = strtolower(trim($request->getHeaderLine('Sec-Fetch-Site')));
        $targetHost = ($secFetch === '' || $secFetch === 'same-origin')
            ? $this->resolveTrustedTargetHost($request)
            : null;
        if ($targetHost === null) {
            return false;
        }

        $expectedScheme = ClientIpResolver::isHttps($request) ? 'https' : 'http';
        $originVerdict = $this->evaluateHeaderUri(
            $request->getHeaderLine('Origin'),
            $expectedScheme,
            $targetHost,
            true
        );
        $refererVerdict = $this->evaluateHeaderUri(
            $request->getHeaderLine('Referer'),
            $expectedScheme,
            $targetHost,
            false
        );
        if ($originVerdict === false || $refererVerdict === false) {
            return false;
        }

        return $originVerdict === true || $refererVerdict === true || $secFetch === 'same-origin';
    }

    private function resolveTrustedTargetHost(ServerRequestInterface $request): ?string
    {
        $resolvedHost = ClientIpResolver::fromEnvironment()->resolveHost($request);
        if ($resolvedHost === '' || !$this->trustedDomains->isHostTrusted($resolvedHost)) {
            return null;
        }

        return $this->extractCleanHostname($resolvedHost);
    }

    private function extractCleanHostname(string $rawHost): ?string
    {
        $trimmed = strtolower(trim($rawHost));
        if (str_starts_with($trimmed, '[')) {
            return preg_match('/\A\[([^\]]+)\](?::\d{1,5})?\z/', $trimmed, $m) === 1 ? $m[1] : null;
        }
        if (substr_count($trimmed, ':') > 1) {
            return $trimmed;
        }

        $hostname = explode(':', $trimmed, 2)[0];

        return $hostname !== '' ? $hostname : null;
    }

    private function evaluateHeaderUri(
        string $rawHeader,
        string $expectedScheme,
        string $targetHostname,
        bool $strictOriginOnly,
    ): ?bool {
        $trimmed = trim($rawHeader);
        if ($trimmed === '') {
            return null;
        }
        if (strtolower($trimmed) === 'null' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1) {
            return false;
        }

        $parsed = SafeUriParser::parse($trimmed);

        return $parsed !== null
            && $this->matchesExpectedOrigin($parsed, $expectedScheme, $targetHostname, $strictOriginOnly);
    }

    private function matchesExpectedOrigin(
        ParsedUri $parsed,
        string $expectedScheme,
        string $targetHostname,
        bool $strictOriginOnly,
    ): bool {
        $scheme = $parsed->scheme !== null ? strtolower($parsed->scheme) : '';
        $host = $parsed->host !== null ? strtolower(trim($parsed->host, '[]')) : '';
        if ($scheme !== $expectedScheme || $host === '' || $host !== $targetHostname) {
            return false;
        }
        if (!$strictOriginOnly) {
            return $parsed->user === null && $parsed->pass === null;
        }

        return $parsed->user === null
            && $parsed->pass === null
            && $parsed->path === null
            && $parsed->query === null
            && $parsed->fragment === null;
    }
}
