<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Http\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Yiisoft\Http\ContentDispositionHeader;
use Yiisoft\ResponseDownload\DownloadResponseFactory;

/**
 * Standardized PSR-7 file, stream, and buffer download service powered by `yiisoft/response-download`.
 *
 * Automatically formats RFC 6266 UTF-8 `Content-Disposition` headers, detects MIME types via `finfo`,
 * supports Nginx `X-Accel-Redirect` / Apache `X-Sendfile` offloading, and attaches security headers
 * (`X-Content-Type-Options: nosniff`).
 *
 * @package App\Core\Http\Application\Service
 */
final readonly class FileDownloadService
{
    private DownloadResponseFactory $downloadResponseFactory;

    /**
     * @param DownloadResponseFactory|null  $downloadResponseFactory Optional Yii3 download response factory.
     * @param ResponseFactoryInterface|null $responseFactory         Optional PSR-17 response factory.
     * @param StreamFactoryInterface|null   $streamFactory           Optional PSR-17 stream factory.
     */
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
     * Creates a PSR-7 response that streams a file from disk to the client.
     *
     * @param string      $filePath       Absolute path to a readable file.
     * @param string|null $attachmentName Client-facing filename (defaults to `basename($filePath)`).
     * @param bool        $inline         True for `inline` disposition, false for `attachment`.
     * @param string|null $mimeType       Explicit MIME type (auto-detected via `finfo` when null).
     * @return ResponseInterface
     * @throws InvalidArgumentException If the file does not exist or is not readable.
     */
    public function sendFile(
        string $filePath,
        ?string $attachmentName = null,
        bool $inline = false,
        ?string $mimeType = null,
    ): ResponseInterface {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw new InvalidArgumentException('Requested file does not exist or is not readable.');
        }

        $response = $this->downloadResponseFactory->sendFile(
            filePath: $filePath,
            attachmentName: $attachmentName,
            disposition: $this->resolveDisposition($inline),
            mimeType: $mimeType,
        );

        return $this->applySecurityHeaders($response);
    }

    /**
     * Creates a PSR-7 response that sends an in-memory string buffer as a downloadable file.
     *
     * @param string      $content        Raw file content bytes.
     * @param string      $attachmentName Client-facing filename.
     * @param bool        $inline         True for `inline` disposition, false for `attachment`.
     * @param string|null $mimeType       Explicit MIME type (auto-detected via `finfo` when null).
     * @return ResponseInterface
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
     *
     * @param StreamInterface $stream         PSR-7 content stream.
     * @param string          $attachmentName Client-facing filename.
     * @param bool            $inline         True for `inline` disposition, false for `attachment`.
     * @param string          $mimeType       Content MIME type.
     * @return ResponseInterface
     */
    public function sendStream(
        StreamInterface $stream,
        string $attachmentName,
        bool $inline = false,
        string $mimeType = 'application/octet-stream',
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
     *
     * @param string      $filePath       Internal file path or Nginx location path.
     * @param string|null $attachmentName Client-facing filename.
     * @param bool        $inline         True for `inline` disposition, false for `attachment`.
     * @param string|null $mimeType       Explicit MIME type.
     * @param string      $xHeader        Web server sendfile header (defaults to `X-Accel-Redirect`).
     * @return ResponseInterface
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

    /**
     * Resolves the RFC 6266 disposition constant.
     *
     * @param bool $inline Whether to display inline.
     * @return string
     */
    private function resolveDisposition(bool $inline): string
    {
        return $inline ? ContentDispositionHeader::INLINE : ContentDispositionHeader::ATTACHMENT;
    }

    /**
     * Attaches baseline security headers to prevent MIME-sniffing attacks on downloaded files.
     *
     * @param ResponseInterface $response PSR-7 response.
     * @return ResponseInterface
     */
    private function applySecurityHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'")
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Cache-Control', 'private, no-transform');
    }
}
