<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Http\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Http\Stream\CleanupOnCloseStream;
use finfo;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\ResponseDownload\DownloadResponseFactory;

/**
 * Standardized PSR-7 file, stream, temp-file, and buffer download service powered by `yiisoft/response-download`.
 *
 * Automatically formats RFC 6266 UTF-8 `Content-Disposition` headers, detects MIME types via `finfo`,
 * supports Nginx `X-Accel-Redirect` / Apache `X-Sendfile` offloading, streams temporary files via
 * {@see CleanupOnCloseStream}, and attaches sandboxed download security headers (`ADR-0042`).
 *
 * @package App\Core\Http\Application\Service
 */
final readonly class FileDownloadService
{
    private const string DEFAULT_MIME = 'application/octet-stream';

    private DownloadResponseFactory $downloadResponseFactory;

    public function __construct(
        ?DownloadResponseFactory $downloadResponseFactory = null,
        ?ResponseFactoryInterface $responseFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
    ) {
        if ($downloadResponseFactory !== null) {
            $this->downloadResponseFactory = $downloadResponseFactory;
            return;
        }

        $psr17 = new Psr17Factory();
        $this->downloadResponseFactory = new DownloadResponseFactory(
            $responseFactory ?? $psr17,
            $streamFactory ?? $psr17,
        );
    }

    /**
     * Creates a PSR-7 response that streams a persistent file from disk to the client.
     *
     * @throws InvalidArgumentException If the file does not exist or is not readable.
     */
    public function sendFile(
        string $filePath,
        ?string $attachmentName = null,
        bool $inline = false,
        ?string $mimeType = null,
    ): ResponseInterface {
        if (!is_file($filePath) || is_link($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException('Requested file does not exist or is not readable.');
        }

        $sizeBytes = filesize($filePath);
        $response = $this->downloadResponseFactory->sendFile(
            filePath: $filePath,
            attachmentName: $attachmentName,
            disposition: $this->resolveDisposition($inline),
            mimeType: $mimeType,
        );
        if (is_int($sizeBytes)) {
            $response = $response->withHeader('Content-Length', (string) $sizeBytes);
        }

        return $this->applySecurityHeaders($response);
    }

    /**
     * Streams a temporary file from disk and guarantees cleanup on stream close or open failure.
     */
    public function sendTempFile(
        string $filePath,
        string $attachmentName,
        ?string $mimeType = null,
        ?callable $cleanup = null,
    ): ?ResponseInterface {
        $cleanupFn = $cleanup !== null
            ? static function () use ($cleanup): void {
                $cleanup();
            }
            : static function () use ($filePath): void {
                self::unlinkTempFileQuietly($filePath);
            };

        $handle = self::openReadableRegularFile($filePath);
        if ($handle === null) {
            $cleanupFn();

            return null;
        }

        $sizeBytes = filesize($filePath);
        $resolvedMime = ($mimeType !== null && trim($mimeType) !== '')
            ? $mimeType
            : self::detectFileMime($filePath);
        $stream = new CleanupOnCloseStream(Stream::create($handle), $cleanupFn);
        $response = $this->sendStream($stream, $attachmentName, false, $resolvedMime);

        return is_int($sizeBytes)
            ? $response->withHeader('Content-Length', (string) $sizeBytes)
            : $response;
    }

    /**
     * Creates a PSR-7 response that sends an in-memory string buffer as a downloadable file.
     */
    public function sendContent(
        string $content,
        string $attachmentName,
        bool $inline = false,
        ?string $mimeType = null,
    ): ResponseInterface {
        $response = $this->downloadResponseFactory->sendContentAsFile(
            content: $content,
            attachmentName: $attachmentName,
            disposition: $this->resolveDisposition($inline),
            mimeType: $mimeType,
        );

        return $this->applySecurityHeaders($response);
    }

    /**
     * Creates a PSR-7 response that sends an existing PSR-7 stream as a downloadable file.
     */
    public function sendStream(
        StreamInterface $stream,
        string $attachmentName,
        bool $inline = false,
        string $mimeType = self::DEFAULT_MIME,
    ): ResponseInterface {
        $response = $this->downloadResponseFactory->sendStreamAsFile(
            stream: $stream,
            attachmentName: $attachmentName,
            disposition: $this->resolveDisposition($inline),
            mimeType: $mimeType,
        );

        return $this->applySecurityHeaders($response);
    }

    /**
     * Creates a PSR-7 response offloading file delivery to the web server (`X-Accel-Redirect` / `X-Sendfile`).
     */
    public function xSendFile(
        string $filePath,
        ?string $attachmentName = null,
        bool $inline = false,
        ?string $mimeType = null,
        string $xHeader = 'X-Accel-Redirect',
    ): ResponseInterface {
        $response = $this->downloadResponseFactory->xSendFile(
            filePath: $filePath,
            attachmentName: $attachmentName,
            disposition: $this->resolveDisposition($inline),
            mimeType: $mimeType,
            xHeader: $xHeader,
        );

        return $this->applySecurityHeaders($response);
    }

    private function resolveDisposition(bool $inline): string
    {
        return $inline ? ContentDispositionHeader::INLINE : ContentDispositionHeader::ATTACHMENT;
    }

    private function applySecurityHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Cache-Control', 'private, no-transform');
    }

    /** @return resource|null */
    private static function openReadableRegularFile(string $filePath)
    {
        if ($filePath === '' || !is_file($filePath) || is_link($filePath) || !is_readable($filePath)) {
            return null;
        }

        set_error_handler(static fn(): bool => true);
        try {
            $handle = fopen($filePath, 'rb');
        } finally {
            restore_error_handler();
        }

        return is_resource($handle) ? $handle : null;
    }

    private static function detectFileMime(string $filePath): string
    {
        set_error_handler(static fn(): bool => true);
        try {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($filePath);
        } finally {
            restore_error_handler();
        }

        return is_string($mime) && $mime !== '' ? $mime : self::DEFAULT_MIME;
    }

    private static function unlinkTempFileQuietly(string $filePath): void
    {
        if ($filePath === '' || !is_file($filePath) || is_link($filePath)) {
            return;
        }
        set_error_handler(static fn(): bool => true);
        try {
            unlink($filePath);
        } finally {
            restore_error_handler();
        }
    }
}
