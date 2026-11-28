<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Core\Security\Sanitizer\InputSanitizerInterface;
use App\Core\Security\Sanitizer\SanitizedUploadedFile;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Enterprise PSR-15 Global Input Sanitizer & Payload Ingestion Middleware.
 *
 * Automatically intercepts incoming HTTP requests across all application tiers (Platform,
 * Helpdesk, User, HTMX, and REST API v1), centrally decoding JSON request streams,
 * recursively sanitizing query parameters, parsed body payloads, cookies, and uploaded files.
 *
 * @package App\Core\Security\Middleware
 */
final readonly class InputSanitizerMiddleware implements MiddlewareInterface
{
    private InputSanitizerInterface $sanitizer;
    private ResponseFactoryInterface $responseFactory;

    /**
     * InputSanitizerMiddleware constructor.
     *
     * @param InputSanitizerInterface|null  $sanitizer       Optional sanitizer instance.
     * @param ResponseFactoryInterface|null $responseFactory Optional PSR-17 response factory.
     */
    public function __construct(
        ?InputSanitizerInterface $sanitizer = null,
        ?ResponseFactoryInterface $responseFactory = null
    ) {
        $this->sanitizer = $sanitizer ?? new GlobalInputSanitizer();
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    /**
     * Processes request through global sanitization pipeline.
     *
     * @param ServerRequestInterface  $request Incoming HTTP server request.
     * @param RequestHandlerInterface $handler Next handler in PSR-15 pipeline.
     * @return ResponseInterface Handled HTTP response.
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // 1. Sanitize Query Parameters
        $rawQueryParams = $request->getQueryParams();
        if (!empty($rawQueryParams)) {
            $cleanedQueryParams = $this->sanitizer->cleanQueryParams($rawQueryParams);
            $request = $request->withQueryParams($cleanedQueryParams);
        }

        // 2. Centralized Body Ingestion, JSON Parsing, Syntax Validation & Sanitization
        $bodyResult = $this->resolveAndSanitizeBody($request);
        if ($bodyResult instanceof ResponseInterface) {
            return $bodyResult;
        }
        $request = $bodyResult;

        // 3. Sanitize Cookie Parameters
        $rawCookies = $request->getCookieParams();
        if (!empty($rawCookies)) {
            $cleanedCookies = $this->sanitizer->cleanArray($rawCookies);
            $request = $request->withCookieParams($cleanedCookies);
        }

        // 4. Sanitize Uploaded Files Tree
        $rawFiles = $request->getUploadedFiles();
        if (!empty($rawFiles)) {
            $sanitizedFiles = $this->sanitizeUploadedFilesTree($rawFiles);
            $request = $request->withUploadedFiles($sanitizedFiles);
        }

        return $handler->handle($request);
    }

    /**
     * Recursively traverses uploaded files array tree.
     *
     * @param array<string|int, mixed> $files Uploaded files map.
     * @return array<string|int, mixed> Sanitized uploaded files map.
     */
    private function sanitizeUploadedFilesTree(array $files): array
    {
        $result = [];
        foreach ($files as $key => $file) {
            $cleanKey = is_string($key) ? $this->sanitizer->cleanString($key, true, true, false) : $key;
            if (is_array($file)) {
                $result[$cleanKey] = $this->sanitizeUploadedFilesTree($file);
            } elseif ($file instanceof UploadedFileInterface) {
                $result[$cleanKey] = $this->wrapUploadedFile($file);
            } else {
                $result[$cleanKey] = $file;
            }
        }

        return $result;
    }

    /**
     * Wraps uploaded file instance with sanitized client filename.
     */
    private function wrapUploadedFile(UploadedFileInterface $file): UploadedFileInterface
    {
        $rawName = $file->getClientFilename();
        if ($rawName === null || $rawName === '') {
            return $file;
        }

        $cleanName = $this->sanitizer->cleanFilename($rawName);

        return $cleanName === $rawName ? $file : new SanitizedUploadedFile($file, $cleanName);
    }

    /**
     * Centrally decodes, syntax-validates, and recursively sanitizes request body.
     */
    private function resolveAndSanitizeBody(
        ServerRequestInterface $request
    ): ServerRequestInterface|ResponseInterface {
        $rawBody = $request->getParsedBody();
        if ($rawBody !== null && $rawBody !== []) {
            return $request->withParsedBody($this->sanitizer->cleanParsedBody($rawBody));
        }

        if (!$this->shouldParseJsonBody($request)) {
            return $request;
        }

        $parsed = $this->decodeJsonPayload($request);
        return $parsed instanceof ResponseInterface
            ? $parsed
            : $request->withParsedBody($this->sanitizer->cleanParsedBody($parsed));
    }

    /**
     * Determines if the request is a state-modifying JSON request requiring central parsing.
     */
    private function shouldParseJsonBody(ServerRequestInterface $request): bool
    {
        $method = strtoupper($request->getMethod());
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return false;
        }

        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        return str_contains($contentType, 'application/json')
            || str_contains($contentType, '+json')
            || str_contains($contentType, 'application/csp-report');
    }

    /**
     * Decodes and validates JSON request body stream, returning decoded array or HTTP 400 response.
     *
     * @return array<string|int, mixed>|ResponseInterface
     */
    private function decodeJsonPayload(ServerRequestInterface $request): array|ResponseInterface
    {
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $content = (string) $stream;
        if ($content === '') {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            return is_array($decoded)
                ? $decoded
                : $this->createJsonBadRequestResponse('Invalid JSON payload: expected JSON object or array.');
        } catch (\JsonException $e) {
            return $this->createJsonBadRequestResponse('Invalid JSON payload: ' . $e->getMessage());
        }
    }

    /**
     * Generates a standardized HTTP 400 Bad Request JSON response for malformed JSON payloads.
     */
    private function createJsonBadRequestResponse(string $message): ResponseInterface
    {
        $payload = (string) json_encode([
            'success' => false,
            'error'   => $message,
            'code'    => 400,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $response = $this->responseFactory->createResponse(400)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
        $response->getBody()->write($payload);

        return $response;
    }
}

