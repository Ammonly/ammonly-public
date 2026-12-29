<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Shared\Infrastructure\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use Exception;
use JsonException;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use TypeError;
use Yiisoft\Hydrator\{
    Attribute\Data\DataAttributeInterface, Attribute\Parameter\ParameterAttributeInterface,
    AttributeHandling\ResolverFactory\AttributeResolverFactoryInterface,
    AttributeHandling\ResolverFactory\ReflectionAttributeResolverFactory, Hydrator, HydratorInterface,
};
use Yiisoft\Hydrator\Validator\{Attribute\ValidateResolver, ValidatedInputInterface, ValidatingHydrator};
use Yiisoft\Strings\Inflector;
use Yiisoft\Validator\{Result, Validator, ValidatorInterface};

/**
 * Central Request Validation and Hydration Service.
 *
 * Unified system using Yii3 Hydrator, ValidatingHydrator, Inflector, and Validator to hydrate
 * untrusted PSR-7 request payloads into strongly-typed DTOs and validate their rules.
 *
 * @package App\Shared\Infrastructure\Validation
 */
final readonly class RequestValidationService
{
    /** Legacy login DTO class requiring identifier aliasing until migrated to native hydrator aliases. */
    private const string LEGACY_LOGIN_DTO_CLASS = 'App\\Modules\\Workspace\\Start\\Users\\Application\\'
        . 'DTO\\LoginRequestDto';

    /** @var list<string> HTTP methods whose body is authoritative and isolated from query strings. */
    private const array BODY_METHODS = ['POST', 'PUT', 'PATCH'];

    /** Maximum raw JSON stream bytes accepted when middleware did not pre-parse the body. */
    private const int MAX_RAW_JSON_BYTES = 1_048_576;

    /** Maximum JSON nesting depth accepted during bounded stream decoding. */
    private const int MAX_JSON_DEPTH = 32;

    private HydratorInterface $hydrator;
    private ValidatorInterface $validator;
    private Inflector $inflector;

    public function __construct(
        ?HydratorInterface $hydrator = null,
        ?ValidatorInterface $validator = null,
        ?Inflector $inflector = null,
    ) {
        $this->validator = $validator ?? new Validator();
        $this->inflector = $inflector ?? new Inflector();

        if ($hydrator instanceof ValidatingHydrator) {
            $this->hydrator = $hydrator;
        } else {
            $validateResolver = new ValidateResolver($this->validator);
            $innerHydrator = $hydrator ?? new Hydrator(
                attributeResolverFactory: self::createAttributeResolverFactory($validateResolver)
            );
            $this->hydrator = new ValidatingHydrator($innerHydrator, $this->validator, $validateResolver);
        }
    }

    /**
     * Hydrates PSR-7 request data into target DTO class and validates attribute rules.
     *
     * @template T of object
     * @param ServerRequestInterface $request     PSR-7 Server request.
     * @param class-string<T>        $targetClass Target DTO class name.
     * @return ValidationResult<T> Validation result container.
     */
    public function validateRequest(ServerRequestInterface $request, string $targetClass): ValidationResult
    {
        $rawParams = $this->extractParams($request, $targetClass);
        try {
            $dto = $this->hydrateTargetDto($targetClass, $rawParams);
        } catch (Exception | TypeError) {
            /** @var ValidationResult<T> */
            return new ValidationResult(false, null, ['general' => ['Invalid request payload.']]);
        }

        return $this->validateDto($dto);
    }

    /**
     * Hydrates raw request parameters into target DTO class.
     *
     * @template T of object
     * @param class-string<T>      $targetClass Target DTO class name.
     * @param array<string, mixed> $rawParams   Sanitized input parameter map.
     * @return T
     */
    private function hydrateTargetDto(string $targetClass, array $rawParams): object
    {
        $factory = [$this->hydrator, 'create'];
        $dto = $factory($targetClass, $rawParams);
        if (!$dto instanceof $targetClass) {
            throw new TypeError('Hydrated value does not match target DTO class.');
        }

        return $dto;
    }

    /**
     * Directly validates a typed DTO object using attribute and contextual rules.
     *
     * Supports both standard DTOs and `ValidatedInputInterface` DTOs hydrated by `ValidatingHydrator`.
     *
     * @template T of object
     * @param T $dto Target DTO instance.
     * @return ValidationResult<T> Validation result container.
     */
    public function validateDto(object $dto): ValidationResult
    {
        $result = $this->resolveValidationResult($dto);
        if ($result->isValid()) {
            return new ValidationResult(true, $dto, []);
        }

        $formattedErrors = $this->formatErrors($result);

        return new ValidationResult(false, $dto, $formattedErrors);
    }

    /**
     * Resolves the validation result from a `ValidatedInputInterface` DTO or runs `ValidatorInterface`.
     *
     * @param object $dto Target DTO instance.
     * @return Result
     */
    private function resolveValidationResult(object $dto): Result
    {
        if ($dto instanceof ValidatedInputInterface) {
            try {
                return $dto->getValidationResult();
            } catch (LogicException) {
                return $this->validator->validate($dto);
            }
        }

        return $this->validator->validate($dto);
    }

    /**
     * Creates an attribute resolver factory that resolves `#[Validate]` via `ValidateResolver`
     * and delegates all other hydrator attributes to `ReflectionAttributeResolverFactory`.
     *
     * @param ValidateResolver $validateResolver Validator attribute resolver.
     * @return AttributeResolverFactoryInterface
     */
    private static function createAttributeResolverFactory(
        ValidateResolver $validateResolver
    ): AttributeResolverFactoryInterface {
        return new class ($validateResolver) implements AttributeResolverFactoryInterface {
            private ReflectionAttributeResolverFactory $fallback;

            public function __construct(private readonly ValidateResolver $validateResolver)
            {
                $this->fallback = new ReflectionAttributeResolverFactory();
            }

            public function create(DataAttributeInterface|ParameterAttributeInterface $attribute): object
            {
                if ($attribute->getResolver() === ValidateResolver::class) {
                    return $this->validateResolver;
                }

                return $this->fallback->create($attribute);
            }
        };
    }

    /**
     * Static shorthand returning the sanitized request body map without raw controller getParsedBody() access.
     *
     * @return array<string, mixed>
     */
    public static function extractBody(ServerRequestInterface $request, bool $allowRawStreamFallback = true): array
    {
        if (!$allowRawStreamFallback) {
            $parsed = $request->getParsedBody();
            return is_array($parsed) ? GlobalInputSanitizer::sanitizeArray($parsed) : [];
        }
        return (new self())->extractSanitizedBody($request);
    }

    /**
     * Returns the sanitized request body map (parsed body or bounded JSON stream) without raw controller decoding.
     *
     * @return array<string, mixed>
     */
    public function extractSanitizedBody(ServerRequestInterface $request): array
    {
        $rawParsed = $request->getParsedBody();
        if ($rawParsed !== null) {
            return $this->sanitizeParamValues(is_array($rawParsed) ? $rawParsed : (array) $rawParsed);
        }
        $decoded = $this->decodeRawBody($request);

        return $decoded !== [] ? $this->sanitizeParamValues($decoded) : self::decodeSanitizedJsonStream($request);
    }

    /**
     * Bounded, sanitized JSON stream decoder for requests lacking pre-parsed middleware bodies.
     *
     * @param ServerRequestInterface $request PSR-7 server request.
     * @return array<string, mixed> Sanitized associative array or empty array on invalid/oversized payloads.
     */
    public static function decodeSanitizedJsonStream(ServerRequestInterface $request): array
    {
        $raw = self::readBoundedStream($request);
        if ($raw === null || $raw === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded) ? GlobalInputSanitizer::sanitizeArray($decoded) : [];
    }

    /**
     * Extracts raw parameters from PSR-7 request body (POST/PUT/PATCH) or query string (GET/HEAD/DELETE).
     *
     * @param ServerRequestInterface $request     PSR-7 Server request.
     * @param class-string           $targetClass Target DTO class name.
     * @return array<string, mixed> Unified raw input parameters array.
     */
    private function extractParams(ServerRequestInterface $request, string $targetClass): array
    {
        $method = strtoupper($request->getMethod());
        $parsedBody = $this->resolveParsedBody($request);
        $rawParams = in_array($method, self::BODY_METHODS, true)
            ? $parsedBody
            : array_merge($request->getQueryParams(), $parsedBody);
        if ($targetClass === self::LEGACY_LOGIN_DTO_CLASS) {
            $rawParams = $this->applyLoginIdentifierAliases($rawParams);
        }
        $withCamelKeys = $this->populateCamelCaseAliases($rawParams);

        return $this->sanitizeParamValues($withCamelKeys);
    }

    /**
     * Preserves legacy username/login/email aliasing strictly for LoginRequestDto without mutating other DTOs.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function applyLoginIdentifierAliases(array $params): array
    {
        $id = $params['email'] ?? $params['login'] ?? $params['username'] ?? null;
        if (is_string($id) && $id !== '') {
            if (!isset($params['email']) || $params['email'] === '') {
                $params['email'] = $id;
            }
            if (!isset($params['login']) || $params['login'] === '') {
                $params['login'] = $id;
            }
        }

        return $params;
    }

    /**
     * Populates camelCase aliases for snake_case keys using `Yiisoft\Strings\Inflector`.
     *
     * @param array<string, mixed> $params Input parameters.
     * @return array<string, mixed> Parameters with added camelCase keys.
     */
    private function populateCamelCaseAliases(array $params): array
    {
        foreach ($params as $key => $val) {
            if (is_string($key) && str_contains($key, '_')) {
                $camelKey = $this->inflector->toCamelCase($key);
                if ($camelKey !== '' && !array_key_exists($camelKey, $params)) {
                    $params[$camelKey] = $val;
                }
            }
        }
        return $params;
    }

    /**
     * @param ServerRequestInterface $request
     * @return array<string, mixed>
     */
    private function resolveParsedBody(ServerRequestInterface $request): array
    {
        $rawParsed = $request->getParsedBody();
        if ($rawParsed !== null) {
            return is_array($rawParsed) ? $rawParsed : (array) $rawParsed;
        }
        if (in_array($request->getMethod(), self::BODY_METHODS, true)) {
            return $this->decodeRawBody($request);
        }

        return [];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function sanitizeParamValues(array $params): array
    {
        return GlobalInputSanitizer::sanitizeArray($params);
    }

    /**
     * Decodes the raw request body as bounded JSON or URL-encoded form payload when parsed body is null.
     *
     * @param ServerRequestInterface $request PSR-7 Server request.
     * @return array<string, mixed> Decoded payload or empty array for scalar/invalid/oversized content.
     */
    private function decodeRawBody(ServerRequestInterface $request): array
    {
        $trimmed = self::readBoundedStream($request);
        if ($trimmed === null || $trimmed === '') {
            return [];
        }

        $result = [];
        try {
            $decoded = json_decode($trimmed, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                $result = $decoded;
            }
        } catch (JsonException) {
            $result = $this->decodeUrlEncodedFallback($request, $trimmed);
        }

        return $result;
    }

    private static function readBoundedStream(ServerRequestInterface $request): ?string
    {
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $size = $stream->getSize();
        if ($size !== null && $size > self::MAX_RAW_JSON_BYTES) {
            return null;
        }
        $chunk = $stream->read(self::MAX_RAW_JSON_BYTES + 1);

        return strlen($chunk) > self::MAX_RAW_JSON_BYTES ? null : trim($chunk);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeUrlEncodedFallback(ServerRequestInterface $request, string $trimmed): array
    {
        $isRejectedSurface = preg_match('/^(?:[\{\["]|-?\d|true\b|false\b|null\b)/i', $trimmed) === 1
            || str_contains(strtolower($request->getHeaderLine('Content-Type')), 'application/json')
            || str_starts_with($request->getUri()->getPath(), '/api/')
            || !str_contains($trimmed, '=');
        if ($isRejectedSurface) {
            return [];
        }

        $parsed = [];
        parse_str($trimmed, $parsed);

        return $parsed;
    }

    /**
     * Formats Yii3 Validator Result errors into array keyed by field name.
     *
     * @param Result $result Yii3 Validator Result object.
     * @return array<string, array<int, string>> Formatted errors.
     */
    private function formatErrors(Result $result): array
    {
        $errors = [];
        foreach ($result->getErrorMessagesIndexedByPath() as $path => $messages) {
            $errors[(string)$path] = array_map(fn($msg) => (string)$msg, $messages);
        }

        return $errors;
    }
}
