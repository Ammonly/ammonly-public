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
use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Core\Tier\Application\Service\AppUrlResolver;
use App\Modules\Structure\Domain\Exception\StructureReassignRequiredException;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;
use Yiisoft\DataResponse\DataResponseFactory;
use Yiisoft\DataResponse\Formatter\JsonDataResponseFormatter;

/**
 * Universal PSR-7 API Response and Request Parsing Trait (RFC 9457 / RFC 7807).
 *
 * Provides standardized JSON response formatting using Yii3 DataResponse pipeline,
 * Problem Details specification, and HTTP request payload extraction across API controllers.
 *
 * @package App\Shared\Infrastructure\Http
 */
trait ApiResponseTrait
{
    /** @var string JSON Content-Type header value. */
    protected const string JSON_CONTENT_TYPE = 'application/json';

    /**
     * Builds a standardized successful JSON response.
     *
     * @param ResponseFactoryInterface $factory    PSR-7 Response factory.
     * @param mixed                    $data       Response payload.
     * @param int                      $statusCode HTTP status code (default 200).
     * @return ResponseInterface Formatted JSON response.
     */
    protected function jsonSuccess(
        ResponseFactoryInterface $factory,
        mixed $data = null,
        int $statusCode = 200
    ): ResponseInterface {
        return $this->buildJsonResponse($factory, [
            'success' => true,
            'status'  => true,
            'data'    => $data,
        ], $statusCode);
    }

    /**
     * Builds a standardized error JSON response adhering to RFC 9457 Problem Details.
     *
     * @param ResponseFactoryInterface $factory    PSR-7 Response factory.
     * @param string                   $message    Error message string.
     * @param int                      $statusCode HTTP status code (default 400).
     * @param mixed                    $data       Optional extra data.
     * @return ResponseInterface Formatted JSON response.
     */
    protected function jsonError(
        ResponseFactoryInterface $factory,
        string $message,
        int $statusCode = 400,
        mixed $data = null
    ): ResponseInterface {
        return $this->buildProblemErrorResponse($factory, $message, $statusCode, $data);
    }

    /**
     * Builds an RFC 9457 Problem Details error response without colliding with controller overrides.
     */
    private function buildProblemErrorResponse(
        ResponseFactoryInterface $factory,
        string $message,
        int $statusCode = 400,
        mixed $data = null
    ): ResponseInterface {
        $slug = match ($statusCode) {
            400     => 'bad-request',
            401     => 'unauthorized',
            403     => 'forbidden',
            404     => 'not-found',
            405     => 'method-not-allowed',
            409     => 'conflict',
            413     => 'payload-too-large',
            415     => 'unsupported-media-type',
            422     => 'unprocessable-entity',
            429     => 'rate-limit-exceeded',
            default => 'internal-server-error',
        };

        $safeMessage = ($statusCode >= 500 && !CentralErrorHandler::isDebugMode())
            ? DatabaseErrorSanitizer::sanitizeString($message)
            : $message;

        return $this->buildJsonResponse($factory, [
            'type'    => AppUrlResolver::resolveProblemTypeUrl($slug),
            'title'   => $safeMessage,
            'status'  => false,
            'success' => false,
            'error'   => $safeMessage,
            'message' => $safeMessage,
            'code'    => $statusCode,
            'data'    => $data,
        ], $statusCode);
    }

    /**
     * Builds a standardized 422 validation failure response (RFC 9457 Problem Details).
     *
     * @param ResponseFactoryInterface $factory PSR-7 Response factory.
     * @param array<string, mixed>     $errors  Validation error dictionary.
     * @return ResponseInterface Formatted JSON response.
     */
    protected function jsonValidation(
        ResponseFactoryInterface $factory,
        array $errors
    ): ResponseInterface {
        $msg = 'Validation failed';
        return $this->buildJsonResponse($factory, [
            'type'           => AppUrlResolver::resolveProblemTypeUrl('validation-error'),
            'title'          => $msg,
            'status'         => false,
            'success'        => false,
            'error'          => $msg,
            'message'        => $msg,
            'code'           => 422,
            'invalid_params' => $errors,
            'errors'         => $errors,
        ], 422);
    }

    /**
     * Encodes payload array into PSR-7 JSON response.
     *
     * @param ResponseFactoryInterface $factory    PSR-7 Response factory.
     * @param array<string, mixed>     $payload    Data map.
     * @param int                      $statusCode HTTP status code.
     * @return ResponseInterface PSR-7 response.
     */
    protected function buildJsonResponse(
        ResponseFactoryInterface $factory,
        array $payload,
        int $statusCode = 200
    ): ResponseInterface {
        $streamFactory = $factory instanceof StreamFactoryInterface ? $factory : new Psr17Factory();

        if (class_exists(DataResponseFactory::class)) {
            $dataResponseFactory = new DataResponseFactory($factory, $streamFactory);
            $formatter = new JsonDataResponseFormatter();

            $dataResponse = $dataResponseFactory
                ->createResponse($payload, $statusCode)
                ->withResponseFormatter($formatter);

            $bodyStream = $dataResponse->getBody();
        } else {
            $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $bodyStream = $streamFactory->createStream($encoded ?: '{}');
        }

        return $factory->createResponse($statusCode)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE)
            ->withBody($bodyStream);
    }

    /**
     * Extracts associative payload array from PSR-7 request body or fallback parsed data.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return array<string, mixed> Key-value payload array.
     */
    protected function parseJsonBody(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if ($parsed !== null) {
            return GlobalInputSanitizer::sanitizeArray($this->normalizeParsedBodyArray($parsed));
        }

        return RequestValidationService::decodeSanitizedJsonStream($request);
    }

    /**
     * Resolves client IP address from request or server parameters with proxy support.
     *
     * @param ServerRequestInterface|array<string, mixed> $requestOrServer Request or server params.
     * @return string Valid IP address.
     */
    protected function resolveClientIp(ServerRequestInterface|array $requestOrServer): string
    {
        $resolver = \App\Core\Security\Http\ClientIpResolver::fromEnvironment();

        return $requestOrServer instanceof ServerRequestInterface
            ? $resolver->resolve($requestOrServer)
            : $resolver->resolveServerParams($requestOrServer);
    }

    /**
     * Builds an ETag/Cache-Control compliant JSON response.
     *
     * @param ResponseFactoryInterface    $factory      PSR-7 Response factory.
     * @param string                      $json         Serialized JSON payload.
     * @param ServerRequestInterface|null $request      Incoming HTTP request.
     * @param string                      $cacheControl Cache-Control header value.
     * @return ResponseInterface Formatted cached JSON response or 304 Not Modified.
     */
    protected function jsonCached(
        ResponseFactoryInterface $factory,
        string $json,
        ?ServerRequestInterface $request = null,
        string $cacheControl = 'public, max-age=300, stale-while-revalidate=60'
    ): ResponseInterface {
        $etag = '"' . hash('sha256', $json) . '"';
        if ($request !== null && $request->getHeaderLine('If-None-Match') === $etag) {
            return $factory->createResponse(304)
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', $cacheControl);
        }

        $response = $factory->createResponse(200);
        $response->getBody()->write($json);

        return $response
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE . '; charset=utf-8')
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', $cacheControl);
    }

    /**
     * Builds a direct JSON response with arbitrary associative or list payload.
     *
     * @param ResponseFactoryInterface $factory PSR-7 response factory.
     * @param mixed                    $data    Data payload to serialize.
     * @param int                      $status  HTTP status code (default 200).
     * @return ResponseInterface Formatted JSON response.
     */
    protected function jsonResponse(
        ResponseFactoryInterface $factory,
        mixed $data,
        int $status = 200
    ): ResponseInterface {
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $response = $factory->createResponse($status)
            ->withHeader('Content-Type', self::JSON_CONTENT_TYPE);
        $response->getBody()->write($encoded ?: '{}');

        return $response;
    }

    /**
     * Builds a status message payload JSON response with status, message, and data fields.
     *
     * @param ResponseFactoryInterface $factory    PSR-7 response factory.
     * @param bool                     $success    Operation status boolean.
     * @param string                   $message    Status message string.
     * @param mixed                    $data       Optional payload.
     * @param int                      $statusCode HTTP status code (default 200).
     * @return ResponseInterface Formatted JSON response.
     */
    protected function jsonStatusResponse(
        ResponseFactoryInterface $factory,
        bool $success,
        string $message,
        mixed $data = null,
        int $statusCode = 200
    ): ResponseInterface {
        return $this->buildJsonResponse($factory, [
            'status'  => $success,
            'message' => $message,
            'data'    => $data,
        ], $statusCode);
    }

    /**
     * Maps domain and engine exceptions to standardized PSR-7 JSON responses.
     *
     * @param ResponseFactoryInterface $factory PSR-7 response factory.
     * @param Throwable               $e       Exception instance.
     * @return ResponseInterface Formatted error JSON response.
     */
    protected function handleApiException(
        ResponseFactoryInterface $factory,
        Throwable $e,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        return match (true) {
            $e instanceof MfaStepUpRequiredException
                => MfaStepUpResponseBuilder::buildFromException($factory, $e, $request),
            $e instanceof ModuleNotFoundException,
            $e instanceof RecordNotFoundException
                => $this->buildProblemErrorResponse($factory, $e->getMessage(), 404),
            // The target tier has no such record or does not serve the module: a 404 for the caller, not a crash.
            $e instanceof RemoteInstanceApiException && $e->getCode() === 404
                => $this->buildProblemErrorResponse($factory, 'The resource does not exist on the target tier.', 404),
            $e instanceof PermissionDeniedException
                => $this->buildProblemErrorResponse($factory, $e->getMessage(), 403),
            $e instanceof StructureReassignRequiredException
                => $this->buildProblemErrorResponse($factory, $e->getMessage(), 422),
            $e instanceof ValidationException
                => $this->jsonValidation($factory, $e->getErrors()),
            default => $this->buildProblemErrorResponse(
                $factory,
                CentralErrorHandler::isDebugMode()
                    ? 'Server error: ' . $e->getMessage()
                    : 'Server error: ' . DatabaseErrorSanitizer::sanitizeServerException($e),
                500
            ),
        };
    }

    /**
     * Resolves authenticated user ID from session, identity, or request attribute.
     *
     * @param ServerRequestInterface $request     PSR-7 server request.
     * @param object|null            $session     Optional session service.
     * @param object|null            $currentUser Optional current user identity service.
     * @return int Resolved user ID or 0 if unauthenticated.
     */
    protected function resolveCurrentUserId(
        ServerRequestInterface $request,
        ?object $session = null,
        ?object $currentUser = null
    ): int {
        $userId = 0;
        if ($session !== null && method_exists($session, 'get')) {
            $userId = (int) ($session->get('user_id') ?? 0);
        }

        if ($userId <= 0 && $currentUser !== null && method_exists($currentUser, 'getId')) {
            $userId = (int) ($currentUser->getId() ?? 0);
        }

        return $userId > 0 ? $userId : (int) ($request->getAttribute('user_id') ?? 0);
    }

    /**
     * Resolves base scheme and host for generated pairing links and callbacks.
     *
     * @param ServerRequestInterface $request     PSR-7 server request.
     * @param string                 $defaultHost Fallback host name if request host is missing.
     * @return string Normalized base URL.
     */
    protected function resolveBaseUrl(
        ServerRequestInterface $request,
        string $defaultHost = 'localhost'
    ): string {
        $resolved = AppUrlResolver::resolveBaseUrl($request, false);
        if ($resolved !== '') {
            return $resolved;
        }

        return 'https://' . $defaultHost;
    }

    /** @return array<string, mixed> */
    private function normalizeParsedBodyArray(mixed $parsed): array
    {
        if (is_object($parsed)) {
            /** @var array<string, mixed> */
            return (array) $parsed;
        }

        return is_array($parsed) ? $parsed : [];
    }
}
