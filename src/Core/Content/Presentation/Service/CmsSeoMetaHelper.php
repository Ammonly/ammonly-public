<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Presentation\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\ClientIpResolver;
use App\Shared\Http\Psr7HostHeaderNormalizer;
use App\Shared\Infrastructure\Security\TrustedDomainService;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared trusted base-URL, text coalescing, and tag-keywords formatter for `CmsViewContextAssembler`.
 */
final readonly class CmsSeoMetaHelper
{
    /** @param array<string, mixed> $ctx */
    public static function resolveContextBaseUrl(ServerRequestInterface $request, array $ctx = []): string
    {
        $explicit = isset($ctx['base_url']) && is_string($ctx['base_url']) ? rtrim($ctx['base_url'], '/') : '';

        return $explicit !== '' ? $explicit : self::resolveRequestBaseUrl($request);
    }

    public static function resolveRequestBaseUrl(ServerRequestInterface $request): string
    {
        $attr = $request->getAttribute('app_base_url');
        if (is_string($attr) && $attr !== '') {
            return rtrim($attr, '/');
        }
        $norm = Psr7HostHeaderNormalizer::normalize($request);
        $host = Psr7HostHeaderNormalizer::extractSingleConsistentHost($norm);

        return ($host !== '' && (new TrustedDomainService())->isHostTrusted($host))
            ? ClientIpResolver::resolveScheme($norm) . '://' . strtolower(trim(explode(':', $host)[0]))
            : '';
    }

    /**
     * Formats normalized article tags into a `<meta name="keywords">` string, or `null` when empty.
     *
     * @param list<string> $tags
     */
    public static function formatKeywords(array $tags): ?string
    {
        $clean = [];
        foreach ($tags as $tag) {
            $trimmed = trim($tag);
            if ($trimmed !== '') {
                $clean[] = $trimmed;
            }
        }

        return $clean !== [] ? implode(', ', $clean) : null;
    }

    /** @param list<?string> $candidates */
    public static function coalesceText(array $candidates): string
    {
        return self::coalesceNullable($candidates) ?? '';
    }

    /** @param list<?string> $candidates */
    public static function coalesceNullable(array $candidates): ?string
    {
        foreach ($candidates as $val) {
            if ($val !== null && trim($val) !== '') {
                return $val;
            }
        }

        return null;
    }
}
