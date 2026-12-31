<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Http\ContentDispositionHeader;

/**
 * Central HTTP response header builder preventing CRLF Response Splitting (`\r`, `\n`, `\0`),
 * open redirects in `HX-Redirect`, and header injection in `HX-Trigger` and `Content-Disposition`.
 */
final readonly class SafeHttpHeaderBuilder
{
    private const string RFC9110_TOKEN_PATTERN = '/\A[A-Za-z0-9!#$%&\'*+.^_`|~-]+\z/';

    public static function assertSafeHeader(string $name, string $value): void
    {
        if (preg_match(self::RFC9110_TOKEN_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Invalid RFC 9110 HTTP header token name.');
        }
        if (preg_match('/[\x00\x0A\x0D]/', $value) === 1) {
            throw new InvalidArgumentException('Control bytes (CR/LF/NUL) are forbidden in HTTP header values.');
        }
    }

    public static function stripControlBytes(string $value): string
    {
        return (string) preg_replace('/[\x00-\x08\x0A-\x1F\x7F]/', '', $value);
    }

    public static function withSafeHeader(
        ResponseInterface $response,
        string $name,
        string $value,
    ): ResponseInterface {
        self::assertSafeHeader($name, $value);

        return $response->withHeader($name, $value);
    }

    public static function withHxRedirect(
        ResponseInterface $response,
        string $targetUrl,
        string $fallbackPath = '/',
    ): ResponseInterface {
        $safeFallback = self::isSameOriginRelativePath($fallbackPath) ? $fallbackPath : '/';
        $candidate = trim($targetUrl);
        $safeTarget = self::isSameOriginRelativePath($candidate) ? $candidate : $safeFallback;

        return self::withSafeHeader($response, 'HX-Redirect', $safeTarget);
    }

    public static function withHxTrigger(
        ResponseInterface $response,
        string $payload,
        string $headerName = 'HX-Trigger',
    ): ResponseInterface {
        $allowed = in_array($headerName, ['HX-Trigger', 'HX-Trigger-After-Swap', 'HX-Trigger-After-Settle'], true)
            ? $headerName
            : 'HX-Trigger';
        $clean = self::stripControlBytes(trim($payload));

        return $clean !== '' ? self::withSafeHeader($response, $allowed, $clean) : $response;
    }

    public static function withContentDisposition(
        ResponseInterface $response,
        string $disposition,
        string $filename,
    ): ResponseInterface {
        $isInline = strtolower(trim($disposition)) === 'inline';
        $stripped = self::stripControlBytes(basename(str_replace('\\', '/', trim($filename))));
        $safeBase = $stripped !== '' && $stripped !== '.' && $stripped !== '..' ? $stripped : 'download.bin';
        $headerVal = $isInline
            ? ContentDispositionHeader::inline($safeBase)
            : ContentDispositionHeader::attachment($safeBase);

        return self::withSafeHeader($response, ContentDispositionHeader::name(), $headerVal);
    }

    public static function isSameOriginRelativePath(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }
        $decoded = rawurldecode($url);
        if (preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
            return false;
        }

        return preg_match('/\A\/(?![\/\\\\])/', $url) === 1
            && preg_match('/\A\/(?![\/\\\\])/', $decoded) === 1
            && !str_contains($url, '\\')
            && !str_contains($decoded, '\\');
    }
}
