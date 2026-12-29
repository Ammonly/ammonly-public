<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Infrastructure\Security;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Http\SsrfGuard;
use App\Core\Template\Application\Importer\TemplateLayoutSecuritySanitizer;
use Closure;
use finfo;
use InvalidArgumentException;

/**
 * Unified CSS Syntax Level 3 token escape decoder, external CSS function stripper,
 * and IP-pinned non-redirecting PDF image subresource resolver (`#170`).
 */
final readonly class PdfCssAndUriSanitizer
{
    public const int MAX_REMOTE_IMAGE_BYTES = 2_097_152;

    private const array ALLOWED_RASTER_MIMES = [
        'image/png'  => 'image/png',
        'image/jpeg' => 'image/jpeg',
        'image/gif'  => 'image/gif',
        'image/webp' => 'image/webp',
    ];

    /**
     * Iteratively strips CSS comments/continuations and decodes both hex (`\75\72\6c`)
     * and non-hex (`u\rl`, `@\import`, `image-\set`) CSS Syntax Level 3 escapes.
     */
    public static function decodeCssEscapes(string $css): string
    {
        return TemplateLayoutSecuritySanitizer::decodeCssEscapes($css);
    }

    /**
     * Sanitizes custom or inline CSS for PDF/print rendering, blocking all external resource
     * primitives (`@import`, `url()`, `image-set()`, `-webkit-image-set()`, `expression()`).
     */
    public static function sanitizeCss(string $css): string
    {
        if (trim($css) === '') {
            return '';
        }

        $decoded = self::decodeCssEscapes($css);
        $noImports = (string) preg_replace('/@\s*import\b[^;{]*(?:;|\{[^}]*\}|\z)/is', '', $decoded);
        $noFunctions = self::stripForbiddenCssFunctionCalls($noImports);
        $noBindings = (string) preg_replace('/(?:-moz-binding|behavior)\s*:[^;\}]+;?/is', '', $noFunctions);
        $noTags = (string) preg_replace('#</?\s*(?:style|script)[^>]*>#i', '', strip_tags($noBindings));

        return trim($noTags);
    }

    /**
     * Sanitizes a DOM element URI attribute (`src`, `href`, `background`, etc.) inside PDF HTML.
     *
     * @param ?Closure(string): ?string      $remoteFetcher Optional IP-pinned image fetcher double.
     * @param ?Closure(string): list<string> $dnsResolver   Optional DNS resolver for `SsrfGuard`.
     */
    public static function sanitizeElementUri(
        string $rawValue,
        string $tag,
        string $attr,
        bool $allowVerifiedRemoteImages = false,
        ?Closure $remoteFetcher = null,
        ?Closure $dnsResolver = null,
    ): string {
        $decoded = html_entity_decode($rawValue, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $decoded);
        if ($attr === 'srcset' || $compact === '') {
            return '';
        }
        if (self::isPassthroughLocalOrRasterUri($compact, $tag, $attr)) {
            return $compact;
        }

        return self::resolveNonPassthroughUri(
            $compact,
            trim($decoded),
            $tag,
            $attr,
            $allowVerifiedRemoteImages,
            $remoteFetcher,
            $dnsResolver
        );
    }

    /**
     * @param ?Closure(string): ?string      $remoteFetcher
     * @param ?Closure(string): list<string> $dnsResolver
     */
    private static function resolveNonPassthroughUri(
        string $compact,
        string $trimmed,
        string $tag,
        string $attr,
        bool $allowVerifiedRemoteImages,
        ?Closure $remoteFetcher,
        ?Closure $dnsResolver,
    ): string {
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $compact, $m) === 1) {
            return self::resolveSchemeElementUri(
                strtolower($m[1]),
                $trimmed,
                $tag,
                $attr,
                $allowVerifiedRemoteImages,
                $remoteFetcher,
                $dnsResolver
            );
        }

        return self::isSafeBareRelativeUri($compact) ? $trimmed : '';
    }

    private static function isPassthroughLocalOrRasterUri(string $compact, string $tag, string $attr): bool
    {
        $isRasterDataImg = $tag === 'img'
            && $attr === 'src'
            && preg_match('/^data:image\/(?:png|jpeg|jpg|gif|webp);base64,[a-z0-9+\/=]+$/i', $compact) === 1;
        if (str_starts_with($compact, '#') || $isRasterDataImg) {
            return true;
        }

        return str_starts_with($compact, '/')
            && !str_starts_with($compact, '//')
            && !str_starts_with($compact, '/\\')
            && !str_contains($compact, '..');
    }

    private static function isSafeBareRelativeUri(string $compact): bool
    {
        return !str_contains($compact, ':')
            && !str_contains($compact, '\\')
            && !str_starts_with($compact, '//')
            && !str_contains($compact, '..');
    }

    /**
     * @param ?Closure(string): ?string      $remoteFetcher
     * @param ?Closure(string): list<string> $dnsResolver
     */
    private static function resolveSchemeElementUri(
        string $scheme,
        string $trimmed,
        string $tag,
        string $attr,
        bool $allowVerifiedRemoteImages,
        ?Closure $remoteFetcher,
        ?Closure $dnsResolver,
    ): string {
        $isAnchor = $tag === 'a' && $attr === 'href';
        $allowed = $isAnchor ? ['https', 'http', 'mailto', 'tel'] : ['https', 'http'];
        if (!in_array($scheme, $allowed, true)) {
            return '';
        }

        return $isAnchor
            ? $trimmed
            : self::resolveSafePdfSubresourceUri(
                $trimmed,
                $tag === 'img' && $attr === 'src',
                $allowVerifiedRemoteImages,
                $remoteFetcher,
                $dnsResolver
            );
    }

    /**
     * Resolves a PDF HTML `http(s)://` subresource URL safely:
     * - When `$allowVerifiedRemoteImages` is `false` (default): blocks external `http(s)://` subresources (`''`).
     * - When `$allowVerifiedRemoteImages` is `true` on `img[src]`: prefetches via IP-pinned `SsrfGuard` with
     *   `CURLOPT_FOLLOWLOCATION = false` and returns an inline `data:image/...;base64,...` URI.
     *
     * @param ?Closure(string): ?string      $remoteFetcher Optional test double returning raw bytes.
     * @param ?Closure(string): list<string> $dnsResolver   Optional DNS resolver for `SsrfGuard`.
     */
    public static function resolveSafePdfSubresourceUri(
        string $url,
        bool $isImgSrc,
        bool $allowVerifiedRemoteImages = false,
        ?Closure $remoteFetcher = null,
        ?Closure $dnsResolver = null,
    ): string {
        if (!$isImgSrc || !$allowVerifiedRemoteImages) {
            return '';
        }
        $pinnedCurlOptions = self::tryBuildPinnedOptions($url, $dnsResolver);
        $rawBytes = self::fetchPinnedBytes($url, $pinnedCurlOptions, $remoteFetcher);
        if (!is_string($rawBytes) || $rawBytes === '' || strlen($rawBytes) > self::MAX_REMOTE_IMAGE_BYTES) {
            return '';
        }

        $mime = strtolower(trim((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($rawBytes)));
        $safeMime = self::ALLOWED_RASTER_MIMES[$mime] ?? null;

        return $safeMime !== null ? ('data:' . $safeMime . ';base64,' . base64_encode($rawBytes)) : '';
    }

    /**
     * @param array<int, mixed>|null    $pinnedCurlOptions
     * @param ?Closure(string): ?string $remoteFetcher
     */
    private static function fetchPinnedBytes(
        string $url,
        ?array $pinnedCurlOptions,
        ?Closure $remoteFetcher,
    ): ?string {
        if ($pinnedCurlOptions === null) {
            return null;
        }

        return $remoteFetcher !== null
            ? $remoteFetcher($url)
            : self::executePinnedImageCurl($url, $pinnedCurlOptions);
    }

    /**
     * @param ?Closure(string): list<string> $dnsResolver
     * @return array<int, mixed>|null
     */
    private static function tryBuildPinnedOptions(string $url, ?Closure $dnsResolver): ?array
    {
        try {
            return SsrfGuard::buildPinnedCurlOptions($url, false, $dnsResolver);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function stripForbiddenCssFunctionCalls(string $css): string
    {
        $pattern = '/(?<![a-zA-Z0-9_-])(?:-webkit-image-set|image-set|url|expression)\s*\(/i';
        $offset = 0;
        $output = '';

        while (preg_match($pattern, $css, $m, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $matchStart = $m[0][1];
            $openParenPos = $matchStart + strlen($m[0][0]) - 1;
            $output .= substr($css, $offset, $matchStart - $offset) . 'none';
            $offset = self::consumeBalancedParentheses($css, $openParenPos);
        }

        return $output . substr($css, $offset);
    }

    private static function consumeBalancedParentheses(string $css, int $openParenPos): int
    {
        $len = strlen($css);
        $depth = 0;
        $quote = '';
        $idx = $openParenPos;

        while ($idx < $len) {
            $ch = $css[$idx];
            if ($ch === '\\') {
                $idx += 2;
                continue;
            }
            $quote = self::updateCssQuoteState($quote, $ch);
            if ($quote === '') {
                $depth += ($ch === '(' ? 1 : 0) - ($ch === ')' ? 1 : 0);
                if ($ch === ')' && $depth <= 0) {
                    return $idx + 1;
                }
            }
            $idx++;
        }

        return $len;
    }

    private static function updateCssQuoteState(string $activeQuote, string $ch): string
    {
        if ($activeQuote !== '') {
            return $ch === $activeQuote ? '' : $activeQuote;
        }

        return ($ch === '"' || $ch === "'") ? $ch : '';
    }

    /** @param array<int, mixed> $pinnedCurlOptions */
    private static function executePinnedImageCurl(string $url, array $pinnedCurlOptions): ?string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        $buffer = '';
        $options = $pinnedCurlOptions + [
            CURLOPT_CONNECTTIMEOUT_MS => 1200,
            CURLOPT_TIMEOUT_MS        => 2500,
            CURLOPT_USERAGENT         => 'Ammonly-PdfImageFetcher/1.0',
        ];
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS | CURLPROTO_HTTP;
        $options[CURLOPT_REDIR_PROTOCOLS] = 0;
        $options[CURLOPT_FOLLOWLOCATION] = false;
        $options[CURLOPT_WRITEFUNCTION] = static function (mixed ...$args) use (&$buffer): int {
            $chunk = (string) ($args[1] ?? '');
            if (strlen($buffer) + strlen($chunk) > self::MAX_REMOTE_IMAGE_BYTES) {
                return 0;
            }
            $buffer .= $chunk;

            return strlen($chunk);
        };
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return ($ok !== false && $status >= 200 && $status < 300 && $buffer !== '') ? $buffer : null;
    }
}
