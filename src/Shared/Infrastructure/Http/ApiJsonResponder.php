<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\DatabaseErrorSanitizer;
use App\Core\Engine\Domain\Exception\ModuleNotFoundException;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Exception\RecordNotFoundException;
use App\Core\Engine\Domain\Exception\ValidationException;
use App\Core\Error\CentralErrorHandler;
use App\Core\Instance\Domain\Exception\RemoteInstanceApiException;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Modules\Structure\Domain\Exception\StructureReassignRequiredException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;
use Yiisoft\DataResponse\DataResponseFactory;
use Yiisoft\DataResponse\Formatter\JsonDataResponseFormatter;

/**
 * Single injectable PSR-7 REST API JSON envelope responder & exception mapper (`ADR-0038`).
 *
 * Emits RFC 9457 Problem Details + OpenAPI 3.1 envelopes with structured `error_code` /
 * `error_detail` metadata alongside backward-compatible string `error` / `message` keys.
 */
final readonly class ApiJsonResponder
{
    public const string JSON_CONTENT_TYPE = 'application/json';

    public function __construct(
        private ResponseFactoryInterface $responseFactory = new Psr17Factory(),
    ) {
    }

    public function success(mixed $data = null, int $statusCode = 200): ResponseInterface
    {
        return $this->payload([
            'success' => true,
            'status'  => true,
            'data'    => $data,
        ], $statusCode);
    }

    public function error(
        string $message,
        int $statusCode = 400,
        mixed $data = null,
        ?string $errorCode = null,
    ): ResponseInterface {
        [$slug, $defaultCode] = self::resolveStatusSlugAndCode($statusCode);
        $safeMessage = ($statusCode >= 500 && !CentralErrorHandler::isDebugMode())
            ? DatabaseErrorSanitizer::sanitizeString($message)
            : $message;
        $dataCode = is_array($data) && isset($data['code']) && is_string($data['code']) && $data['code'] !== ''
            ? $data['code']
            : null;
        $resolvedCode = $errorCode ?? $dataCode ?? $defaultCode;

        return $this->payload([
            'type'         => AppUrlResolver::resolveProblemTypeUrl($slug),
            'title'        => $safeMessage,
            'status'       => false,
            'success'      => false,
            'error'        => $safeMessage,
            'message'      => $safeMessage,
            'error_code'   => $resolvedCode,
            'error_detail' => [
                'code'    => $resolvedCode,
                'message' => $safeMessage,
                'details' => $data,
            ],
            'code'         => $statusCode,
            'data'         => $data,
        ], $statusCode);
    }

    /** @param array<string, mixed> $errors */
    public function validation(array $errors, string $message = 'Validation failed'): ResponseInterface
    {
        return $this->payload([
            'type'           => AppUrlResolver::resolveProblemTypeUrl('validation-error'),
            'title'          => $message,
            'status'         => false,
            'success'        => false,
            'error'          => $message,
            'message'        => $message,
            'error_code'     => 'VALIDATION_FAILED',
            'error_detail'   => [
                'code'    => 'VALIDATION_FAILED',
                'message' => $message,
                'details' => $errors,
            ],
            'code'           => 422,
            'invalid_params' => $errors,
            'errors'         => $errors,
        ], 422);
    }

    public function statusMessage(
        bool $success,
        string $message,
        mixed $data = null,
        int $statusCode = 200,
    ): ResponseInterface {
        return $this->payload([
            'success' => $success,
            'status'  => $success,
            'message' => $message,
            'data'    => $data,
        ], $statusCode);
    }

    public function cached(
        string $json,
        ?ServerRequestInterface $request = null,
        string $cacheControl = 'public, max-age=300, stale-while-revalidate=60',
    ): ResponseInterface {
        $etag = '"' . hash('sha256', $json) . '"';
        if ($request !== null && $request->getHeaderLine('If-None-Match') === $etag) {
            return $this->responseFactory->createResponse(304)
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', $cacheControl);
        }

        $response = $this->responseFactory->createResponse(200);
        $response->getBody()->write($json);

        return $response
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE . '; charset=utf-8')
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', $cacheControl);
    }

    public function rawPayload(mixed $data, int $statusCode = 200): ResponseInterface
    {
        if (is_array($data)) {
            return $this->payload($data, $statusCode);
        }
        $streamFactory = $this->responseFactory instanceof StreamFactoryInterface
            ? $this->responseFactory
            : new Psr17Factory();
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE)
            ->withBody($streamFactory->createStream($encoded ?: '{}'));
    }

    /** @param array<string, mixed> $payload */
    public function payload(array $payload, int $statusCode = 200): ResponseInterface
    {
        $streamFactory = $this->responseFactory instanceof StreamFactoryInterface
            ? $this->responseFactory
            : new Psr17Factory();

        if (class_exists(DataResponseFactory::class)) {
            $dataResponse = (new DataResponseFactory($this->responseFactory, $streamFactory))
                ->createResponse($payload, $statusCode)
                ->withResponseFormatter(new JsonDataResponseFormatter());
            $bodyStream = $dataResponse->getBody();
        } else {
            $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $bodyStream = $streamFactory->createStream($encoded ?: '{}');
        }

        return $this->responseFactory->createResponse($statusCode)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE)
            ->withBody($bodyStream);
    }

    public function fromException(Throwable $e, ?ServerRequestInterface $request = null): ResponseInterface
    {
        return match (true) {
            $e instanceof MfaStepUpRequiredException
                => MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request),
            $e instanceof ModuleNotFoundException,
            $e instanceof RecordNotFoundException
                => $this->error($e->getMessage(), 404, null, 'RESOURCE_NOT_FOUND'),
            $e instanceof RemoteInstanceApiException && $e->getCode() === 404
                => $this->error('The resource does not exist on the target tier.', 404, null, 'RESOURCE_NOT_FOUND'),
            $e instanceof PermissionDeniedException
                => $this->error($e->getMessage(), 403, null, 'PERMISSION_DENIED'),
            $e instanceof StructureReassignRequiredException
                => $this->error($e->getMessage(), 422, null, 'STRUCTURE_REASSIGN_REQUIRED'),
            $e instanceof ValidationException
                => $this->validation($e->getErrors()),
            default => $this->buildInternalServerErrorResponse($e),
        };
    }

    private function buildInternalServerErrorResponse(Throwable $e): ResponseInterface
    {
        error_log(sprintf(
            '[ApiJsonResponder] HTTP 500 (%s): %s in %s:%d',
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        ));

        return $this->error(
            CentralErrorHandler::isDebugMode()
                ? 'Server error: ' . $e->getMessage()
                : 'Server error: ' . DatabaseErrorSanitizer::sanitizeServerException($e),
            500,
            null,
            'INTERNAL_SERVER_ERROR'
        );
    }

    /** @return array{0: string, 1: string} */
    private static function resolveStatusSlugAndCode(int $statusCode): array
    {
        return match ($statusCode) {
            400     => ['bad-request', 'BAD_REQUEST'],
            401     => ['unauthorized', 'UNAUTHORIZED'],
            403     => ['forbidden', 'FORBIDDEN'],
            404     => ['not-found', 'NOT_FOUND'],
            405     => ['method-not-allowed', 'METHOD_NOT_ALLOWED'],
            409     => ['conflict', 'CONFLICT'],
            413     => ['payload-too-large', 'PAYLOAD_TOO_LARGE'],
            415     => ['unsupported-media-type', 'UNSUPPORTED_MEDIA_TYPE'],
            422     => ['unprocessable-entity', 'UNPROCESSABLE_ENTITY'],
            429     => ['rate-limit-exceeded', 'RATE_LIMIT_EXCEEDED'],
            default => ['internal-server-error', 'INTERNAL_SERVER_ERROR'],
        };
    }
}
