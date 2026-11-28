<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Template\Presentation\Middleware;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Template\Application\Service\HtmlMinifierService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 Middleware for automated HTML response minification.
 *
 * Intercepts text/html responses and invokes HtmlMinifierService to compress
 * DOM payload size, eliminate whitespace bloat, and improve time-to-first-byte (TTFB).
 *
 * @package App\Core\Template\Presentation\Middleware
 */
final readonly class HtmlMinifierMiddleware implements MiddlewareInterface
{
    /**
     * HtmlMinifierMiddleware constructor.
     *
     * @param HtmlMinifierService $minifier HTML minifier service instance.
     * @param StreamFactoryInterface $streamFactory PSR-17 stream factory.
     */
    public function __construct(
        private HtmlMinifierService $minifier,
        private StreamFactoryInterface $streamFactory
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        $statusCode = $response->getStatusCode();
        $contentType = $response->getHeaderLine('Content-Type');

        if (
            $statusCode < 200
            || $statusCode >= 300
            || $statusCode === 204
            || $contentType === ''
            || stripos($contentType, 'text/html') === false
        ) {
            return $response;
        }

        $body = (string) $response->getBody();
        if ($body === '') {
            return $response;
        }

        $minified = $this->minifier->minify($body);
        $newStream = $this->streamFactory->createStream($minified);

        $updatedResponse = $response->withBody($newStream);
        if ($response->hasHeader('Content-Length')) {
            $updatedResponse = $updatedResponse->withHeader('Content-Length', (string) strlen($minified));
        }

        return $updatedResponse;
    }
}
