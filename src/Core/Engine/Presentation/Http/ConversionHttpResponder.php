<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\ConversionResultDto;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordConversionException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Security\Http\SafeRedirectPathNormalizer;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Shared HTTP responder and target normalizer for Web, HTMX, and API record conversions.
 */
final readonly class ConversionHttpResponder
{
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
    ) {
    }

    public function normalizeCartTarget(string $rawTarget): ?string
    {
        return match (strtolower(trim($rawTarget))) {
            'opportunity', 'opportunities' => 'opportunities',
            'quote', 'quotes'              => 'quotes',
            'order', 'orders'              => 'orders',
            default                        => null,
        };
    }

    public function buildWebSuccess(ServerRequestInterface $request, ConversionResultDto $result): ResponseInterface
    {
        $targetUrl = SafeRedirectPathNormalizer::normalize($result->redirectUrl, '/');
        if ($request->getHeaderLine('HX-Request') === 'true') {
            return $this->responseFactory->createResponse(200)
                ->withHeader('HX-Redirect', $targetUrl);
        }

        if (str_contains(strtolower($request->getHeaderLine('Accept')), 'application/json')) {
            return $this->json($result->toArray(), 200);
        }

        return $this->responseFactory->createResponse(303)
            ->withHeader('Location', $targetUrl);
    }

    public function buildApiSuccess(ConversionResultDto $result): ResponseInterface
    {
        return $this->json($result->toArray(), 201);
    }

    public function fromException(Exception $exception): ResponseInterface
    {
        return match (true) {
            $exception instanceof PermissionDeniedException => $this->jsonError($exception->getMessage(), 403),
            $exception instanceof RecordNotFoundException => $this->jsonError($exception->getMessage(), 404),
            $exception instanceof RecordConversionException => $this->jsonError($exception->getMessage(), 422),
            default => $this->jsonError('Record conversion failed.', 500),
        };
    }

    public function jsonError(string $message, int $status): ResponseInterface
    {
        return $this->json(['status' => false, 'success' => false, 'error' => $message], $status);
    }

    /** @param array<string, mixed> $payload */
    public function json(array $payload, int $status): ResponseInterface
    {
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
        $response->getBody()->write($encoded);

        return $response;
    }
}
