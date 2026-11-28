<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Http;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Universal abstract CRUD REST API controller orchestrating standard PSR-7 endpoint lifecycles.
 */
abstract readonly class AbstractCrudApiController
{
    use ApiResponseTrait;

    protected RequestValidationService $validationService;

    /**
     * AbstractCrudApiController constructor.
     *
     * @param Psr17Factory $psr17Factory PSR-17 HTTP message factory.
     * @param RequestValidationService|null $validationService Central validation service.
     */
    public function __construct(
        protected Psr17Factory $psr17Factory,
        ?RequestValidationService $validationService = null,
    ) {
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * Executes standard collection listing endpoint logic.
     *
     * @param callable(): iterable<mixed> $fetcher Callback returning aggregate entities.
     * @return ResponseInterface Formatted JSON response.
     */
    protected function executeList(callable $fetcher): ResponseInterface
    {
        $records = $fetcher();
        $data = [];

        foreach ($records as $record) {
            $data[] = is_object($record) && method_exists($record, 'toArray')
                ? $record->toArray()
                : (array) $record;
        }

        return $this->jsonResponse($this->psr17Factory, [
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Executes standard single record detail endpoint logic.
     *
     * @param int $id Primary record ID.
     * @param callable(int): mixed $fetcher Callback fetching single entity.
     * @param string $notFoundMessage Error message on missing record.
     * @return ResponseInterface Formatted JSON response.
     */
    protected function executeDetail(
        int $id,
        callable $fetcher,
        string $notFoundMessage = 'Record not found.'
    ): ResponseInterface {
        $record = $fetcher($id);
        if ($record === null) {
            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => false, 'error' => $notFoundMessage],
                404
            );
        }

        $data = is_object($record) && method_exists($record, 'toArray')
            ? $record->toArray()
            : (array) $record;

        return $this->jsonResponse($this->psr17Factory, [
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Executes validated record creation endpoint logic using Yii3 Hydrator & Validator.
     *
     * @template T of object
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param class-string<T> $dtoClass DTO class name to hydrate and validate.
     * @param callable(T): mixed $saver Persistence action callback.
     * @return ResponseInterface Formatted JSON response (201 on success, 422 on validation fail).
     */
    protected function executeValidatedCreate(
        ServerRequestInterface $request,
        string $dtoClass,
        callable $saver
    ): ResponseInterface {
        $validation = $this->validationService->validateRequest($request, $dtoClass);
        if (!$validation->isValid) {
            return $this->jsonValidation($this->psr17Factory, $validation->errors);
        }

        try {
            /** @var T $dto */
            $dto = $validation->dto;
            $saved = $saver($dto);

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => true, 'data' => $this->normalizeEntityPayload($saved)],
                201
            );
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17Factory, $e);
        }
    }

    /**
     * Executes validated record update endpoint logic using Yii3 Hydrator & Validator.
     *
     * @template T of object
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param int $id Target record ID.
     * @param class-string<T> $dtoClass DTO class name to hydrate and validate.
     * @param callable(T, int): mixed $saver Persistence action callback.
     * @return ResponseInterface Formatted JSON response (200 on success, 422 on validation fail).
     */
    protected function executeValidatedUpdate(
        ServerRequestInterface $request,
        int $id,
        string $dtoClass,
        callable $saver
    ): ResponseInterface {
        $validation = $this->validationService->validateRequest($request, $dtoClass);
        if (!$validation->isValid) {
            return $this->jsonValidation($this->psr17Factory, $validation->errors);
        }

        try {
            /** @var T $dto */
            $dto = $validation->dto;
            $saved = $saver($dto, $id);

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => true, 'data' => $this->normalizeEntityPayload($saved)]
            );
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17Factory, $e);
        }
    }

    /**
     * Executes standard record creation endpoint logic.
     *
     * @deprecated Prefer executeValidatedCreate() with a typed DTO.
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param callable(array<string, mixed>): mixed $dtoFactory Factory instantiating command/DTO.
     * @param callable(mixed): mixed $saver Persistence action callback.
     * @return ResponseInterface Formatted JSON response (201 on success).
     */
    protected function executeCreate(
        ServerRequestInterface $request,
        callable $dtoFactory,
        callable $saver
    ): ResponseInterface {
        $body = $this->parseJsonBody($request);

        try {
            $dto = $dtoFactory($body);
            $saved = $saver($dto);

            return $this->jsonResponse(
                $this->psr17Factory,
                ['success' => true, 'data' => $this->normalizeEntityPayload($saved)],
                201
            );
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17Factory, $e);
        }
    }

    /**
     * Executes standard record update endpoint logic.
     *
     * @deprecated Prefer executeValidatedUpdate() with a typed DTO.
     * @param ServerRequestInterface $request Incoming HTTP request.
     * @param int $id Target record ID.
     * @param callable(array<string, mixed>, int): mixed $dtoFactory Factory instantiating command/DTO.
     * @param callable(mixed): mixed $saver Persistence action callback.
     * @return ResponseInterface Formatted JSON response (200 on success).
     */
    protected function executeUpdate(
        ServerRequestInterface $request,
        int $id,
        callable $dtoFactory,
        callable $saver
    ): ResponseInterface {
        $body = $this->parseJsonBody($request);

        try {
            $dto = $dtoFactory($body, $id);
            $saved = $saver($dto);

            return $this->jsonResponse($this->psr17Factory, [
                'success' => true,
                'data' => $this->normalizeEntityPayload($saved),
            ]);
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17Factory, $e);
        }
    }

    /**
     * Executes standard record deletion endpoint logic.
     *
     * @param int $id Target record ID.
     * @param callable(int): mixed $deleter Deletion action callback.
     * @return ResponseInterface Formatted JSON response.
     */
    protected function handleDelete(int $id, callable $deleter): ResponseInterface
    {
        try {
            $success = (bool) $deleter($id);
            return $this->jsonResponse($this->psr17Factory, ['success' => $success]);
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17Factory, $e);
        }
    }

    /**
     * @return array<mixed>
     */
    private function normalizeEntityPayload(mixed $entity): array
    {
        return is_object($entity) && method_exists($entity, 'toArray')
            ? (array) $entity->toArray()
            : (array) $entity;
    }
}
