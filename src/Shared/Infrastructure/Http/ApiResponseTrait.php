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
use App\Modules\Panel\Identity\Structure\Domain\Exception\StructureReassignRequiredException;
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
        return (new ApiJsonResponder($factory))->success($data, $statusCode);
    }

    /**
     * Builds a standardized error JSON response adhering to RFC 9457 Problem Details.
     *
     * @param ResponseFactoryInterface    $factory    PSR-7 Response factory.
     * @param string                      $message    Error message string.
     * @param int                         $statusCode HTTP status code (default 400).
     * @param mixed                       $data       Optional extra data.
     * @param ServerRequestInterface|null $request    Optional PSR-7 request for content negotiation.
     * @return ResponseInterface Formatted JSON response.
     */
    protected function jsonError(
        ResponseFactoryInterface $factory,
        string $message,
        int $statusCode = 400,
        mixed $data = null,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        return $this->buildProblemErrorResponse($factory, $message, $statusCode, $data, $request);
    }

    /**
     * Builds an RFC 9457 Problem Details error response without colliding with controller overrides.
     */
    private function buildProblemErrorResponse(
        ResponseFactoryInterface $factory,
        string $message,
        int $statusCode = 400,
        mixed $data = null,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        return (new ApiJsonResponder($factory))->error($message, $statusCode, $data, null, $request);
    }

    /**
     * Builds a standardized 422 validation failure response (RFC 9457 Problem Details).
     *
     * @param ResponseFactoryInterface    $factory PSR-7 Response factory.
     * @param array<string, mixed>        $errors  Validation error dictionary.
     * @param ServerRequestInterface|null $request Optional PSR-7 request for content negotiation.
     * @return ResponseInterface Formatted JSON response.
     */
    protected function jsonValidation(
        ResponseFactoryInterface $factory,
        array $errors,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        return (new ApiJsonResponder($factory))->validation($errors, 'Validation failed', $request);
    }

    /**
     * Encodes payload array into PSR-7 JSON response via ApiJsonResponder.
     *
     * @param array<string, mixed> $payload
     */
    protected function buildJsonResponse(
        ResponseFactoryInterface $factory,
        array $payload,
        int $statusCode = 200
    ): ResponseInterface {
        return (new ApiJsonResponder($factory))->payload($payload, $statusCode);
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
        return (new ApiJsonResponder($factory))->cached($json, $request, $cacheControl);
    }

    protected function jsonResponse(
        ResponseFactoryInterface $factory,
        mixed $data,
        int $status = 200
    ): ResponseInterface {
        return (new ApiJsonResponder($factory))->rawPayload($data, $status);
    }

    protected function jsonStatusResponse(
        ResponseFactoryInterface $factory,
        bool $success,
        string $message,
        mixed $data = null,
        int $statusCode = 200
    ): ResponseInterface {
        return (new ApiJsonResponder($factory))->statusMessage($success, $message, $data, $statusCode);
    }

    protected function handleApiException(
        ResponseFactoryInterface $factory,
        Throwable $e,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        return (new ApiJsonResponder($factory))->fromException($e, $request);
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
