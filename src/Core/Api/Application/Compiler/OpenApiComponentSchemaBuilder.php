<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiMethodDefinition;

/**
 * Builds reusable OpenAPI 3.1 component schemas, RFC 9457 Problem Details contracts,
 * IETF RateLimit response headers, pagination query parameters, and UIType property schemas.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class OpenApiComponentSchemaBuilder
{
    /** @var list<string> Non-collection GET trailing path segments excluded from pagination parameters. */
    private const array NON_LIST_GET_SUFFIXES = [
        '/health', '/ping', '/status', '/context', '/schema', '/fields', '/matrix',
        '/openapi.json', '/docs', '/csrf', '/me', '/profile', '/preferences', '/locale',
        '/config', '/settings', '/xpi', '/export', '/download', '/qrcode', '/metrics',
        '/stats', '/summary', '/count', '/check', '/verify', '/navigation', '/hierarchy',
        '/gantt', '/kanban',
    ];

    /** @var list<string> Explicit GET suffixes that always support pagination/sorting parameters. */
    private const array EXPLICIT_PAGINATED_SUFFIXES = [
        '/list', '/history', '/search', '/timeline', '/activity-stream',
        '/events', '/security-events', '/items', '/records',
    ];

    private const string REF_API_RESPONSE_SUCCESS = '#/components/schemas/ApiResponseSuccess';

    /**
     * Returns canonical OpenAPI 3.1 JSON envelope and RFC 9457 Problem Details component schemas.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function canonicalEnvelopeSchemas(): array
    {
        return [
            'PaginationMeta' => [
                'type'                 => 'object',
                'additionalProperties' => true,
                'properties'           => [
                    'page'        => ['type' => 'integer', 'minimum' => 1],
                    'per_page'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
                    'total_count' => ['type' => 'integer', 'minimum' => 0],
                    'total_pages' => ['type' => 'integer', 'minimum' => 0],
                    'total'       => ['type' => 'integer', 'minimum' => 0],
                    'limit'       => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
                    'offset'      => ['type' => 'integer', 'minimum' => 0],
                ],
            ],
            'ApiResponseSuccess' => [
                'type'       => 'object',
                'required'   => ['success'],
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'status'  => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'data'    => ['type' => ['object', 'array', 'string', 'number', 'boolean', 'null']],
                    'meta'    => ['$ref' => '#/components/schemas/PaginationMeta'],
                ],
            ],
            'ApiResponseError' => [
                'type'       => 'object',
                'required'   => ['success'],
                'properties' => [
                    'status'         => ['type' => 'boolean'],
                    'success'        => ['type' => 'boolean'],
                    'http_status'    => ['type' => 'integer'],
                    'type'           => ['type' => 'string'],
                    'title'          => ['type' => 'string'],
                    'detail'         => ['type' => 'string'],
                    'error'          => ['type' => ['string', 'object']],
                    'message'        => ['type' => 'string'],
                    'error_code'     => ['type' => 'string'],
                    'error_detail'   => ['type' => 'object', 'additionalProperties' => true],
                    'invalid_params' => ['type' => 'array', 'items' => ['type' => ['object', 'string']]],
                    'errors'         => ['type' => 'object', 'additionalProperties' => true],
                ],
            ],
            'ProblemDetails' => [
                'type'                 => 'object',
                'required'             => ['type', 'title', 'status'],
                'additionalProperties' => true,
                'properties'           => [
                    'type'           => ['type' => 'string', 'format' => 'uri-reference'],
                    'title'          => ['type' => 'string'],
                    'status'         => ['type' => 'integer'],
                    'detail'         => ['type' => 'string'],
                    'instance'       => ['type' => 'string', 'format' => 'uri-reference'],
                    'error_code'     => ['type' => 'string'],
                    'invalid_params' => ['type' => ['array', 'object']],
                    'errors'         => ['type' => 'object', 'additionalProperties' => true],
                ],
            ],
            'GenericPayload' => [
                'type'                 => 'object',
                'additionalProperties' => true,
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function canonicalHeaders(): array
    {
        return [
            'RateLimit-Limit' => [
                'description' => 'Maximum requests permitted within the active rate-limit window.',
                'schema'      => ['type' => 'integer', 'minimum' => 0],
            ],
            'RateLimit-Remaining' => [
                'description' => 'Remaining requests permitted within the active rate-limit window.',
                'schema'      => ['type' => 'integer', 'minimum' => 0],
            ],
            'RateLimit-Reset' => [
                'description' => 'Seconds until the active rate-limit window resets.',
                'schema'      => ['type' => 'integer', 'minimum' => 0],
            ],
            'Retry-After' => [
                'description' => 'Seconds the client must wait before retrying a rate-limited request.',
                'schema'      => ['type' => 'integer', 'minimum' => 0],
            ],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function canonicalParameters(): array
    {
        return [
            'PageParam' => [
                'name'        => 'page',
                'in'          => 'query',
                'required'    => false,
                'description' => '1-indexed page number.',
                'schema'      => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
            ],
            'PerPageParam' => [
                'name'        => 'per_page',
                'in'          => 'query',
                'required'    => false,
                'description' => 'Number of items per page (canonical pagination size).',
                'schema'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
            ],
            'LimitAliasParam' => [
                'name'        => 'limit',
                'in'          => 'query',
                'required'    => false,
                'description' => 'Backward-compatible alias for per_page.',
                'schema'      => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'SortParam' => [
                'name'        => 'sort',
                'in'          => 'query',
                'required'    => false,
                'description' => 'Column identifier to sort results by.',
                'schema'      => ['type' => 'string'],
            ],
            'OrderParam' => [
                'name'        => 'order',
                'in'          => 'query',
                'required'    => false,
                'description' => 'Sort order direction (ASC or DESC).',
                'schema'      => ['type' => 'string', 'enum' => ['ASC', 'DESC', 'asc', 'desc'], 'default' => 'ASC'],
            ],
        ];
    }

    /**
     * Returns `$ref` entries for the 5 canonical list/pagination query parameters.
     *
     * @return list<array<string, string>>
     */
    public static function paginationParameterRefs(): array
    {
        return [
            ['$ref' => '#/components/parameters/PageParam'],
            ['$ref' => '#/components/parameters/PerPageParam'],
            ['$ref' => '#/components/parameters/LimitAliasParam'],
            ['$ref' => '#/components/parameters/SortParam'],
            ['$ref' => '#/components/parameters/OrderParam'],
        ];
    }

    /**
     * Determines whether a `GET` operation represents a paginated collection/list/history/search endpoint.
     */
    public static function isPaginatedGetOperation(string $verb, string $route, string $methodCode = ''): bool
    {
        if (strtolower($verb) !== 'get') {
            return false;
        }
        $normRoute = rtrim(strtolower($route), '/');
        $normCode = strtolower($methodCode);

        $isExplicitPaginated = array_any(
            self::EXPLICIT_PAGINATED_SUFFIXES,
            static fn(string $suffix): bool => str_ends_with($normRoute, $suffix)
        ) || ($normCode !== '' && array_any(
            ['.list', '.list_explicit', '.search', '.history', '.timeline'],
            static fn(string $codeSuffix): bool => str_ends_with($normCode, $codeSuffix)
        )) || preg_match('#/(?:engine|records)/\{module\}$#', $normRoute) === 1;
        if ($isExplicitPaginated) {
            return true;
        }

        return !str_ends_with($normRoute, '}') && !array_any(
            self::NON_LIST_GET_SUFFIXES,
            static fn(string $excluded): bool => str_ends_with($normRoute, $excluded)
        );
    }

    /**
     * Builds HTTP-method-tailored OpenAPI response definitions with RFC 9457 Problem Details and RateLimit headers.
     *
     * @param array<string, mixed>|null $okSchemaOverride Optional `200` JSON response schema override.
     * @return array<int|string, array<string, mixed>>
     */
    public static function buildResponses(?string $httpMethod = null, ?array $okSchemaOverride = null): array
    {
        $rateHeaders = [
            'RateLimit-Limit'     => ['$ref' => '#/components/headers/RateLimit-Limit'],
            'RateLimit-Remaining' => ['$ref' => '#/components/headers/RateLimit-Remaining'],
            'RateLimit-Reset'     => ['$ref' => '#/components/headers/RateLimit-Reset'],
        ];
        $ok = [
            'description' => 'Authorized JSON envelope response.',
            'headers'     => $rateHeaders,
            'content'     => [
                'application/json' => [
                    'schema' => $okSchemaOverride ?? ['$ref' => self::REF_API_RESPONSE_SUCCESS],
                ],
            ],
        ];
        $created = [
            'description' => 'Created resource JSON envelope response.',
            'headers'     => $rateHeaders,
            'content'     => [
                'application/json' => ['schema' => ['$ref' => self::REF_API_RESPONSE_SUCCESS]],
            ],
        ];
        $noContent = ['description' => 'No content.'];
        $errContent = [
            'application/json'         => ['schema' => ['$ref' => '#/components/schemas/ApiResponseError']],
            'application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/ProblemDetails']],
        ];
        $err = ['description' => 'Error JSON envelope or RFC 9457 Problem Details.', 'content' => $errContent];
        $rateErr = [
            'description' => 'Rate limit exceeded.',
            'headers'     => array_merge($rateHeaders, [
                'Retry-After' => ['$ref' => '#/components/headers/Retry-After'],
            ]),
            'content'     => $errContent,
        ];

        $verb = $httpMethod !== null ? strtolower($httpMethod) : null;
        $successMap = match ($verb) {
            'get'                      => ['200' => $ok],
            'post'                     => ['200' => $ok, '201' => $created],
            'put', 'patch', 'delete'   => ['200' => $ok, '204' => $noContent],
            default                    => ['200' => $ok, '201' => $created, '204' => $noContent],
        };

        return $successMap + [
            '400' => $err,
            '401' => $err,
            '403' => $err,
            '404' => $err,
            '409' => $err,
            '422' => $err,
            '429' => $rateErr,
        ];
    }

    /**
     * Resolves a module-scoped `{module}_read` OpenAPI 3.1 `200` schema for `GET` single-record or list operations.
     *
     * @param array<string, bool> $compiledModules Set of module names that have `{module}_read` component schemas.
     * @return array<string, mixed>|null
     */
    public static function resolveModuleReadEnvelopeSchema(
        ApiMethodDefinition $def,
        string $verb,
        string $route,
        array $compiledModules,
    ): ?array {
        $mod = $def->moduleName;
        if (
            strtolower($verb) !== 'get'
            || !$def->isModuleScoped
            || $mod === ''
            || strtolower($mod) === 'engine'
            || !isset($compiledModules[$mod])
        ) {
            return null;
        }

        $readRef = '#/components/schemas/' . $mod . '_read';
        $normRoute = rtrim($route, '/');
        $isSingleRead = $def->methodCode === "module.{$mod}.read" || str_ends_with($normRoute, '/{id}');
        $isListRead = $def->methodCode === "module.{$mod}.list"
            || $def->methodCode === "engine.{$mod}.list_explicit"
            || str_ends_with($normRoute, '/engine/' . $mod)
            || str_ends_with($normRoute, '/engine/' . $mod . '/list');

        if (!$isSingleRead && !$isListRead) {
            return null;
        }

        if ($isSingleRead) {
            $properties = [
                'data' => [
                    'oneOf' => [
                        ['$ref' => $readRef],
                        ['type' => 'object', 'properties' => ['record' => ['$ref' => $readRef]]],
                    ],
                ],
            ];
        } else {
            $arrayItems = ['type' => 'array', 'items' => ['$ref' => $readRef]];
            $properties = [
                'data' => [
                    'oneOf' => [
                        $arrayItems,
                        ['type' => 'object', 'properties' => ['records' => $arrayItems]],
                    ],
                ],
                'meta' => ['$ref' => '#/components/schemas/PaginationMeta'],
            ];
        }

        return [
            'allOf' => [
                ['$ref' => self::REF_API_RESPONSE_SUCCESS],
                [
                    'type'       => 'object',
                    'properties' => $properties,
                ],
            ],
        ];
    }

    /**
     * Maps a canonical Ammonly `uitype_id` (`1001..9001`) to an OpenAPI 3.1 JSON Schema property definition.
     *
     * @return array<string, mixed>
     */
    public static function schemaForUiType(int $uiTypeId): array
    {
        return OpenApiUiTypeSchemaMapper::schemaForUiType($uiTypeId);
    }

    /**
     * Resolves an OpenAPI 3.1 property schema from an explicit `uitype_id` or canonical column name conventions.
     *
     * @return array<string, mixed>
     */
    public static function schemaForField(string $fieldKey, ?int $uiTypeId = null): array
    {
        return OpenApiUiTypeSchemaMapper::schemaForField($fieldKey, $uiTypeId);
    }
}
