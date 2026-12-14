<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Dispatcher\ActiveTierRequestResolver;
use App\Core\Security\Http\ClientIpResolver;
use App\Core\Seo\Application\Service\SitemapAndRobotsBuilder;
use App\Core\Tier\Application\Service\TierSearchIndexingPolicy;
use App\Shared\Http\Psr7HostHeaderNormalizer;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Tier-aware `/robots.txt` fallback responder for non-Storefront tiers (`panel`, `crm`, `helpdesk`)
 * and all-in-one root requests when Storefront is not mounted at `/`.
 *
 * Enforces fail-closed `Disallow: /` via `TierSearchIndexingPolicy` + `SitemapAndRobotsBuilder`
 * and prevents Host Header Injection via `TrustedDomainService`.
 */
final readonly class TierRobotsTxtResponder
{
    private const string TEXT_PLAIN_UTF8 = 'text/plain; charset=utf-8';
    private const array TIER_LABELS = [
        'panel'    => 'Ammonly Panel',
        'helpdesk' => 'Ammonly Helpdesk',
        'crm'      => 'Ammonly CRM',
        'shop'     => 'Ammonly Storefront',
    ];

    public static function tryRespond(
        string $path,
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        ?TierSearchIndexingPolicy $indexingPolicy = null,
        ?string $appProfile = null,
    ): ?ResponseInterface {
        if (!in_array(strtoupper($request->getMethod()), ['GET', 'HEAD'], true)) {
            return null;
        }

        return match ($path) {
            '/llms.txt'   => self::respondLlmsTxt($request, $responseFactory, $indexingPolicy, $appProfile),
            '/robots.txt' => self::respond($request, $responseFactory, $indexingPolicy, $appProfile),
            default       => null,
        };
    }

    public static function respondLlmsTxt(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        ?TierSearchIndexingPolicy $indexingPolicy = null,
        ?string $appProfile = null,
        ?TrustedDomainService $trustedDomainService = null,
    ): ResponseInterface {
        $tier = ActiveTierRequestResolver::resolve($request, $appProfile);
        $policy = $indexingPolicy ?? new TierSearchIndexingPolicy();
        $isIndexable = $policy->isTierIndexable($tier);
        if (!$isIndexable) {
            $disabled = $responseFactory->createResponse(404)
                ->withHeader('Content-Type', self::TEXT_PLAIN_UTF8)
                ->withHeader('X-Robots-Tag', TierSearchIndexingPolicy::NOINDEX_DIRECTIVE);
            if (strtoupper($request->getMethod()) !== 'HEAD') {
                $disabled->getBody()->write('llms.txt disabled because search engine indexing is off for this tier.');
            }

            return $disabled;
        }

        $label = self::TIER_LABELS[$tier->value] ?? ('Ammonly ' . ucfirst($tier->value));
        $baseUrl = self::resolveSafeBaseUrl($request, $trustedDomainService ?? new TrustedDomainService());
        $prefix = $tier->isControlPlane() ? '/panel' : ('/' . $tier->folderName());
        $md = "# {$label}\n\n"
            . "> Structured Knowledge Base & Documentation Index for AI Search Agents.\n\n"
            . "## Crawl Endpoints\n"
            . "- [XML Sitemap]({$baseUrl}{$prefix}/sitemap.xml)\n"
            . "- [Robots Policy]({$baseUrl}/robots.txt)\n";
        $response = $responseFactory->createResponse(200)
            ->withHeader('Content-Type', 'text/markdown; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'all');
        if (strtoupper($request->getMethod()) !== 'HEAD') {
            $response->getBody()->write($md);
        }

        return $response;
    }

    public static function respond(
        ServerRequestInterface $request,
        ResponseFactoryInterface $responseFactory,
        ?TierSearchIndexingPolicy $indexingPolicy = null,
        ?string $appProfile = null,
        ?TrustedDomainService $trustedDomainService = null,
    ): ResponseInterface {
        $tier = ActiveTierRequestResolver::resolve($request, $appProfile);
        $policy = $indexingPolicy ?? new TierSearchIndexingPolicy();
        $isIndexable = $policy->isTierIndexable($tier);
        $label = self::TIER_LABELS[$tier->value] ?? ('Ammonly ' . ucfirst($tier->value));
        $baseUrl = self::resolveSafeBaseUrl($request, $trustedDomainService ?? new TrustedDomainService());
        $content = (new SitemapAndRobotsBuilder())->buildRobotsTxt(
            $baseUrl,
            '',
            $isIndexable,
            [],
            ['/api/', '/install'],
            $label
        );

        $response = $responseFactory->createResponse(200);
        if (strtoupper($request->getMethod()) !== 'HEAD') {
            $response->getBody()->write($content);
        }

        return $response
            ->withHeader('Content-Type', self::TEXT_PLAIN_UTF8)
            ->withHeader('X-Robots-Tag', $isIndexable ? 'all' : TierSearchIndexingPolicy::NOINDEX_DIRECTIVE);
    }

    private static function resolveSafeBaseUrl(
        ServerRequestInterface $request,
        TrustedDomainService $trustedDomainService
    ): string {
        $normalized = Psr7HostHeaderNormalizer::normalize($request);
        $rawHost = ClientIpResolver::fromEnvironment()->resolveHost($normalized);
        if ($rawHost === '') {
            $rawHost = Psr7HostHeaderNormalizer::extractSingleConsistentHost($normalized);
        }
        if ($rawHost === '' || !$trustedDomainService->isHostTrusted($rawHost)) {
            return 'https://localhost';
        }
        $scheme = ClientIpResolver::resolveScheme($normalized);
        $parts = explode(':', $rawHost, 2);
        $host = strtolower(trim($parts[0]));
        $port = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : $normalized->getUri()->getPort();
        $portSuffix = ($port !== null && $port !== 80 && $port !== 443) ? ":{$port}" : '';

        return "{$scheme}://{$host}{$portSuffix}";
    }
}
