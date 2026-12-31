<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Security\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Rejects ambiguous or malformed HTTP framing (`CL.TE`, `TE.CL`, `TE.TE`, `CL.CL`, and control-byte headers)
 * with `400 Bad Request` and `Connection: close` per the OWASP HTTP Request Smuggling Prevention Cheat Sheet.
 */
final readonly class HttpFramingDesyncGuardMiddleware implements MiddlewareInterface
{
    private ResponseFactoryInterface $responseFactory;

    public function __construct(?ResponseFactoryInterface $responseFactory = null)
    {
        $this->responseFactory = $responseFactory ?? new Psr17Factory();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->hasControlCharactersInHeaders($request) || $this->hasAmbiguousFraming($request)) {
            $response = $this->responseFactory->createResponse(400)
                ->withHeader('Content-Type', 'text/plain; charset=UTF-8')
                ->withHeader('Cache-Control', 'no-store, private')
                ->withHeader('Connection', 'close');
            $response->getBody()->write('Bad Request: Ambiguous HTTP framing rejected.');

            return $response;
        }

        return $handler->handle($request);
    }

    private function hasControlCharactersInHeaders(ServerRequestInterface $request): bool
    {
        foreach ($request->getHeaders() as $name => $values) {
            if (preg_match('/[\x00 \t\r\n]/', (string) $name) === 1) {
                return true;
            }
            foreach ($values as $value) {
                if (preg_match('/[\x00\x0A\x0D]/', $value) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasAmbiguousFraming(ServerRequestInterface $request): bool
    {
        $server = $request->getServerParams();
        $teHeaders = array_values(array_filter(
            $request->getHeader('Transfer-Encoding'),
            static fn(string $v): bool => $v !== ''
        ));
        $rawTe = (string) ($server['HTTP_TRANSFER_ENCODING'] ?? '');
        if ($teHeaders === [] && $rawTe !== '') {
            $teHeaders = [$rawTe];
        }
        $clHeaders = array_values(array_filter(
            $request->getHeader('Content-Length'),
            static fn(string $v): bool => $v !== ''
        ));
        if ($clHeaders === []) {
            $rawCl = (string) ($server['HTTP_CONTENT_LENGTH'] ?? ($server['CONTENT_LENGTH'] ?? ''));
            if ($rawCl !== '') {
                $clHeaders = [$rawCl];
            }
        }

        if (
            ($teHeaders !== [] && !$this->isValidTransferEncoding($teHeaders))
            || ($clHeaders !== [] && !$this->isValidContentLength($clHeaders))
        ) {
            return true;
        }
        if ($teHeaders !== [] && $clHeaders !== []) {
            $isFastCgiDechunked = !empty($server['GATEWAY_INTERFACE'])
                && trim((string) ($server['HTTP_CONTENT_LENGTH'] ?? '')) === '';

            return !$isFastCgiDechunked;
        }

        return false;
    }

    /** @param list<string> $teHeaders */
    private function isValidTransferEncoding(array $teHeaders): bool
    {
        if (count($teHeaders) !== 1) {
            return false;
        }

        return preg_match('/\A[ \t]*chunked[ \t]*\z/i', $teHeaders[0]) === 1;
    }

    /** @param list<string> $clHeaders */
    private function isValidContentLength(array $clHeaders): bool
    {
        $canonical = null;
        foreach ($clHeaders as $rawLine) {
            foreach (explode(',', $rawLine) as $part) {
                $trimmed = trim($part, " \t");
                if (preg_match('/\A\d{1,15}\z/', $trimmed) !== 1) {
                    return false;
                }
                if ($canonical !== null && $canonical !== $trimmed) {
                    return false;
                }
                $canonical = $trimmed;
            }
        }

        return $canonical !== null;
    }
}
