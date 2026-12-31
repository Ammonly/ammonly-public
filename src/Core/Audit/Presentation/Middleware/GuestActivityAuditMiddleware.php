<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Audit\Presentation\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Service\PayloadSanitizer;
use App\Core\Audit\Infrastructure\Persistence\GuestActivityAuditWriter;
use App\Core\Security\Http\ClientCountryResolver;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Security\Http\UserAgentTelemetryParser;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use DateTimeImmutable;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\User\CurrentUser;

/**
 * PSR-15 middleware recording unauthenticated guest interactions across all 4 tiers (`p_`/`h_`/`c_`/`s_`).
 *
 * Captures anonymous page views, Shop product/category/search/cart interactions, public Helpdesk KB views,
 * and login-wall landings into `{prefix}logs_audit_guest_records` while skipping static assets and health probes.
 *
 * @package App\Core\Audit\Presentation\Middleware
 */
final readonly class GuestActivityAuditMiddleware implements MiddlewareInterface
{
    private const array IGNORED_PREFIXES = [
        '/assets/', '/uploads/', '/build/', '/vendor/', '/health', '/api/v1/health', '/_debug',
    ];
    private const array IGNORED_EXACT_PATHS = [
        '/favicon.ico', '/robots.txt', '/sitemap.xml', '/manifest.json', '/sw.js',
    ];

    private ClientIpResolver $ipResolver;
    private UserAgentTelemetryParser $uaParser;
    private ClientCountryResolver $countryResolver;
    private GuestActivityAuditWriter $writer;

    public function __construct(
        ?PDO $pdo,
        private CurrentUser $currentUser,
        private ?SessionInterface $session = null,
        private ?AppTier $defaultTier = null,
        ?ClientIpResolver $ipResolver = null,
        ?UserAgentTelemetryParser $uaParser = null,
        ?ClientCountryResolver $countryResolver = null,
        ?GuestActivityAuditWriter $writer = null,
    ) {
        $this->ipResolver = $ipResolver ?? ClientIpResolver::fromEnvironment();
        $this->uaParser = $uaParser ?? new UserAgentTelemetryParser();
        $this->countryResolver = $countryResolver ?? new ClientCountryResolver(
            ipResolver:  $this->ipResolver,
            pdo:         $pdo,
            tablePrefix: $this->defaultTier?->prefix()
        );
        $this->writer = $writer ?? new GuestActivityAuditWriter($pdo);
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $startedNs = hrtime(true);
        $response = $handler->handle($request);

        if (!$this->shouldRecordGuestRequest($request)) {
            return $response;
        }

        $durationMs = (int) max(0, round((hrtime(true) - $startedNs) / 1_000_000.0));
        $this->recordGuestTelemetry($request, $response->getStatusCode(), $durationMs);

        return $response;
    }

    private function shouldRecordGuestRequest(ServerRequestInterface $request): bool
    {
        if (
            !$this->writer->isAvailable()
            || strtoupper($request->getMethod()) === 'OPTIONS'
            || $this->isAuthenticatedRequest($request)
        ) {
            return false;
        }

        $path = $this->normalizePath($request->getUri()->getPath());

        return !in_array($path, self::IGNORED_EXACT_PATHS, true)
            && !array_any(self::IGNORED_PREFIXES, static fn(string $prefix): bool => str_starts_with($path, $prefix));
    }

    private function isAuthenticatedRequest(ServerRequestInterface $request): bool
    {
        $attrUser = $request->getAttribute('user_id') ?? $request->getAttribute('actor_user_id');
        $hasSessionUser = $this->session !== null
            && (!empty($this->session->get('user_id')) || !empty($this->session->get('cms_customer_id')));

        return !$this->currentUser->isGuest()
            || (is_numeric($attrUser) && (int) $attrUser > 0)
            || $hasSessionUser;
    }

    private function recordGuestTelemetry(ServerRequestInterface $request, int $statusCode, int $durationMs): void
    {
        $tier = $this->resolveTier($request);
        $path = $this->normalizePath($request->getUri()->getPath());
        $query = $request->getQueryParams();
        $ip = $this->ipResolver->resolve($request);
        $uaSnapshot = $this->uaParser->parseRequest($request);
        $country = $this->countryResolver->resolveFromRequest($request, $ip);
        [$moduleName, $recordId, $category] = $this->classifyRoute($path, $request->getMethod(), $query);
        [$referrerUrl, $referrerHost] = $this->extractReferrer($request);

        $this->writer->writeRecord($tier, [
            ':session_hash'    => $this->resolveVisitorSessionHash($request, $ip),
            ':request_path'    => substr($path, 0, 255),
            ':http_method'     => substr(strtoupper($request->getMethod()), 0, 10),
            ':module_name'     => $moduleName,
            ':record_id'       => $recordId,
            ':event_category'  => $category,
            ':search_query'    => $this->extractQueryStringParam($query, ['q', 'search', 'query'], 191),
            ':referrer_url'    => $referrerUrl,
            ':referrer_host'   => $referrerHost,
            ':utm_source'      => $this->extractQueryStringParam($query, ['utm_source'], 64),
            ':utm_medium'      => $this->extractQueryStringParam($query, ['utm_medium'], 64),
            ':utm_campaign'    => $this->extractQueryStringParam($query, ['utm_campaign'], 64),
            ':status_code'     => max(100, min(599, $statusCode)),
            ':duration_ms'     => max(0, $durationMs),
            ':ip_address'      => substr($ip, 0, 45),
            ':device_type'     => $uaSnapshot->deviceType,
            ':browser_family'  => $uaSnapshot->browserFamily,
            ':os_family'       => $uaSnapshot->osFamily,
            ':accept_language' => $uaSnapshot->acceptLanguage,
            ':country_code'    => $country,
            ':is_bot'          => $uaSnapshot->isBot ? 1 : 0,
            ':created_at'      => (new DateTimeImmutable())->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function resolveTier(ServerRequestInterface $request): AppTier
    {
        $tierAttr = $request->getAttribute('app_tier')
            ?? $request->getAttribute('tier')
            ?? $request->getAttribute('request_tier');
        $resolved = $tierAttr instanceof AppTier ? $tierAttr : null;
        if ($resolved === null && is_string($tierAttr) && $tierAttr !== '') {
            $resolved = AppTier::tryFromProfile($tierAttr);
        }

        return $resolved
            ?? $this->defaultTier
            ?? (new TierPrefixResolver())->resolveTier($request->getUri()->getPath());
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0: string|null, 1: int|null, 2: string}
     */
    private function classifyRoute(string $path, string $method, array $query): array
    {
        $lower = strtolower($path);
        $searchTerm = $this->extractQueryStringParam($query, ['q', 'search', 'query'], 191);
        if ($searchTerm !== null || str_contains($lower, '/search')) {
            return ['search', null, 'search'];
        }

        $recordMatch = $this->matchEntityGuestRoute($lower);
        if ($recordMatch !== null) {
            return $recordMatch;
        }

        return match (true) {
            preg_match('#^/(?:login|register|forgot-password|reset-password|mfa|sso)(?:/|$)#', $lower) === 1
                => ['auth', null, 'auth_page'],
            preg_match('#^/(?:cart|checkout|wishlist)(?:/|$)#', $lower) === 1
                => ['cms_carts', null, 'cart_action'],
            str_starts_with($lower, '/api/') => ['api', null, 'api_public'],
            default => [null, null, strtoupper($method) === 'POST' ? 'public_form' : 'page_view'],
        };
    }

    /** @return array{0: string, 1: int|null, 2: string}|null */
    private function matchEntityGuestRoute(string $lowerPath): ?array
    {
        $patterns = [
            '#^/(?:product|products|p)/([^/?]+)#'              => ['cms_products', 'product_view'],
            '#^/(?:category|categories|c)/([^/?]+)#'           => ['cms_categories', 'category_view'],
            '#^/(?:kb|knowledge-base|faq|help|articles?)(?:/(\d+))?#' => ['knowledge_base', 'kb_view'],
        ];
        foreach ($patterns as $rx => [$mod, $cat]) {
            if (preg_match($rx, $lowerPath, $m) === 1) {
                $id = isset($m[1]) && ctype_digit($m[1]) ? (int) $m[1] : null;
                return [$mod, $id, $cat];
            }
        }

        return null;
    }

    /** @return array{0: string|null, 1: string|null} */
    private function extractReferrer(ServerRequestInterface $request): array
    {
        $raw = trim($request->getHeaderLine('Referer'));
        if ($raw === '') {
            return [null, null];
        }
        $sanitized = (new PayloadSanitizer())->sanitizeUri(preg_replace('/[\x00-\x1F\x7F]/', '', $raw) ?? '');
        $cleanUrl = substr($sanitized, 0, 512);
        $host = strtolower(trim((string) (parse_url($cleanUrl, PHP_URL_HOST) ?? '')));

        return [
            $cleanUrl !== '' ? $cleanUrl : null,
            $host !== '' ? substr($host, 0, 128) : null,
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @param list<string> $keys
     */
    private function extractQueryStringParam(array $query, array $keys, int $maxLength): ?string
    {
        foreach ($keys as $key) {
            if (!isset($query[$key]) || !is_scalar($query[$key])) {
                continue;
            }
            $clean = trim(strip_tags((string) $query[$key]));
            if ($clean !== '') {
                return mb_substr($clean, 0, $maxLength);
            }
        }

        return null;
    }

    private function resolveVisitorSessionHash(ServerRequestInterface $request, string $ip): string
    {
        $sessionId = $this->session?->getId();
        if (is_string($sessionId) && $sessionId !== '') {
            return hash('sha256', $sessionId);
        }

        $ua = $request->getHeaderLine('User-Agent');
        $dayBucket = (new DateTimeImmutable())->format('Y-m-d');

        return hash('sha256', $ip . '|' . $ua . '|' . $dayBucket);
    }

    private function normalizePath(string $rawPath): string
    {
        $clean = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $rawPath) ?? '');

        return $clean !== '' ? $clean : '/';
    }
}
