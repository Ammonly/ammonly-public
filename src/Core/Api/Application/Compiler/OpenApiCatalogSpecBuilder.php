<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Catalog\ApiMethodCatalog;
use App\Core\Api\Application\Security\OpenApiDocAccessGuard;
use App\Core\Api\Domain\Model\ApiAccessLevel;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Builds OpenAPI 3.1 specifications dynamically in memory from `ApiMethodCatalog` and
 * `TierCompiledManifest` without any static `openapi.json` monolith on disk.
 *
 * Newly added tiers, modules (`ModuleBuilder`), and fields (`core_field_records`) take
 * immediate precedence over baseline catalog definitions, while disabled modules are excluded.
 */
final readonly class OpenApiCatalogSpecBuilder
{
    private const array HTTP_VERBS = ['get', 'post', 'put', 'patch', 'delete'];

    /**
     * Builds the unified global OpenAPI 3.1 specification across all registered methods.
     *
     * @return array<string, mixed>
     */
    public static function buildUnifiedSpec(?ApiMethodCatalog $catalog = null): array
    {
        $cat = $catalog ?? new ApiMethodCatalog();

        return [
            'openapi'    => '3.1.0',
            'info'       => [
                'title'       => 'Ammonly Platform REST API v1',
                'version'     => '1.0.0',
                'description' => 'Compiled multi-tier REST API v1 contract across System, User, and Guest planes.',
            ],
            'servers'    => [['url' => '/', 'description' => 'Ammonly API Gateway']],
            'paths'      => self::buildPathsFromDefinitions($cat->getAll()),
            'components' => [
                'securitySchemes' => OpenApiSpecFilterService::canonicalSecuritySchemes(),
                'headers'         => OpenApiSpecFilterService::canonicalHeaders(),
                'parameters'      => OpenApiSpecFilterService::canonicalParameters(),
                'schemas'         => OpenApiSpecFilterService::canonicalEnvelopeSchemas(),
            ],
        ];
    }

    /**
     * Encodes the unified global OpenAPI 3.1 specification as pretty-printed JSON.
     */
    public static function buildUnifiedSpecJson(?ApiMethodCatalog $catalog = null): string
    {
        return json_encode(
            self::buildUnifiedSpec($catalog),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Encodes a tier-scoped OpenAPI 3.1 specification as pretty-printed JSON.
     */
    public static function buildTierSpecJson(
        AppTier $tier,
        ?TierCompiledManifest $compiled = null,
        ?string $serverUrl = null,
    ): string {
        return json_encode(
            self::buildTierSpec($tier, $compiled, $serverUrl),
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * Encodes Swagger UI tier selector definitions into an inline JSON array string.
     *
     * @param list<array{url: string, name: string, code: string, description: string}> $definitions
     */
    public static function encodeTierDefinitions(array $definitions): string
    {
        return (string) json_encode($definitions, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Builds a tier-scoped OpenAPI 3.1 specification, overlaying compiled DB module & field schemas.
     *
     * @param array<string, array<string, int>> $fieldUiTypesByModule Optional `{module => {field_key => uitype_id}}`.
     * @return array<string, mixed>
     */
    public static function buildTierSpec(
        AppTier $tier,
        ?TierCompiledManifest $compiled = null,
        ?string $serverUrl = null,
        ?ApiMethodCatalog $catalog = null,
        array $fieldUiTypesByModule = [],
    ): array {
        $cat = $catalog ?? new ApiMethodCatalog();
        [$title, $description] = self::resolveTierSpecInfo($tier);
        $folder = $tier->folderName();
        $resolvedUrl = $serverUrl ?? ('/' . $folder);

        $filteredDefs = array_values(array_filter(
            $cat->getForTier($tier),
            static fn(ApiMethodDefinition $m): bool => OpenApiDocAccessGuard::isPathAllowedForTier(
                $m->routePattern,
                $tier,
                $compiled
            )
        ));

        $paths = self::buildPathsFromDefinitions($filteredDefs);
        $schemas = OpenApiSpecFilterService::canonicalEnvelopeSchemas();

        if ($compiled !== null) {
            $compiledSpec = (new OpenApiSpecFilterService($fieldUiTypesByModule))
                ->buildTierArray($compiled, $resolvedUrl);
            [$paths, $schemas] = self::overlayCompiledTierSpec(
                $paths,
                $schemas,
                $compiledSpec,
                $compiled->disabledModules
            );
        }

        ksort($paths);

        return [
            'openapi'    => '3.1.0',
            'info'       => [
                'title'       => $title,
                'version'     => $compiled !== null ? '1.0.' . $compiled->epoch : '1.0.0',
                'description' => $description,
            ],
            'servers'    => [
                ['url' => $resolvedUrl, 'description' => ucfirst($folder) . ' Tier Production Server'],
            ],
            'paths'      => $paths,
            'components' => [
                'securitySchemes' => OpenApiSpecFilterService::canonicalSecuritySchemes(),
                'headers'         => OpenApiSpecFilterService::canonicalHeaders(),
                'parameters'      => OpenApiSpecFilterService::canonicalParameters(),
                'schemas'         => $schemas,
            ],
        ];
    }

    /**
     * @param list<ApiMethodDefinition> $definitions
     * @return array<string, array<string, mixed>>
     */
    private static function buildPathsFromDefinitions(array $definitions): array
    {
        $paths = [];
        foreach ($definitions as $def) {
            if (!$def->includeInOpenApi) {
                continue;
            }
            $verb = strtolower($def->httpMethod === '*' ? 'get' : $def->httpMethod);
            if (!in_array($verb, self::HTTP_VERBS, true)) {
                continue;
            }
            $route = $def->routePattern;
            $paths[$route][$verb] = self::buildOperation($def, $verb);
        }
        ksort($paths);

        return $paths;
    }

    /**
     * @return array<string, mixed>
     */
    private static function buildOperation(ApiMethodDefinition $def, string $verb): array
    {
        $params = self::extractPathParameters($def->routePattern);
        if ($def->requiresIdempotency) {
            $params[] = [
                'name'     => 'Idempotency-Key',
                'in'       => 'header',
                'required' => true,
                'schema'   => ['type' => 'string', 'minLength' => 16, 'maxLength' => 64],
            ];
        }
        if ($def->requiresStepUpSudo) {
            $params[] = [
                'name'     => 'X-Sudo-Token',
                'in'       => 'header',
                'required' => true,
                'schema'   => ['type' => 'string'],
            ];
        }
        if (OpenApiComponentSchemaBuilder::isPaginatedGetOperation(
            $verb,
            $def->routePattern,
            $def->methodCode,
            $def->paginated
        )) {
            $params = array_merge($params, OpenApiComponentSchemaBuilder::paginationParameterRefs());
        }

        $isExport = OpenApiComponentSchemaBuilder::isExportOperation($verb, $def->routePattern, $def->methodCode);
        $op = [
            'operationId' => $def->methodCode,
            'tags'        => [$def->moduleName !== '' ? $def->moduleName : $def->category],
            'summary'     => $def->description !== '' ? $def->description : $def->methodCode,
            'security'    => self::resolveSecurity($def),
            'responses'   => OpenApiSpecFilterService::canonicalResponses($verb, null, $isExport),
        ];
        if ($params !== []) {
            $op['parameters'] = $params;
        }
        if (in_array($verb, ['post', 'put', 'patch'], true)) {
            $op['requestBody'] = [
                'required' => false,
                'content'  => [
                    'application/json' => ['schema' => ['$ref' => '#/components/schemas/GenericPayload']],
                ],
            ];
        }

        return $op;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function extractPathParameters(string $route): array
    {
        if (!preg_match_all('#\{(\w+)\}#', $route, $matches)) {
            return [];
        }
        $params = [];
        foreach ($matches[1] as $paramName) {
            $params[] = [
                'name'     => $paramName,
                'in'       => 'path',
                'required' => true,
                'schema'   => ['type' => 'string'],
            ];
        }

        return $params;
    }

    /**
     * @return list<array<string, list<string>>>
     */
    private static function resolveSecurity(ApiMethodDefinition $def): array
    {
        if ($def->accessLevel === ApiAccessLevel::Public) {
            return [];
        }
        if ($def->isPanelOnly) {
            return [['TierBearerApiKey' => []], ['TierSessionCookie' => []]];
        }

        return [['TierBearerApiKey' => []], ['TierSessionCookie' => []]];
    }

    /**
     * Overlays dynamically compiled module paths and field schemas on top of baseline paths (`=` precedence).
     *
     * @param array<string, array<string, mixed>> $paths
     * @param array<string, array<string, mixed>> $schemas
     * @param array<string, mixed>                $compiledSpec
     * @param list<string>                        $disabledModules
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}
     */
    private static function overlayCompiledTierSpec(
        array $paths,
        array $schemas,
        array $compiledSpec,
        array $disabledModules,
    ): array {
        $paths = self::pruneDisabledEnginePaths($paths, $disabledModules);
        $compiledPaths = is_array($compiledSpec['paths'] ?? null) ? $compiledSpec['paths'] : [];
        foreach ($compiledPaths as $cPath => $ops) {
            if (is_array($ops)) {
                /** @var array<string, mixed> $typedOps */
                $typedOps = $ops;
                $paths[(string) $cPath] = array_merge($paths[(string) $cPath] ?? [], $typedOps);
            }
        }
        $compiledSchemas = is_array($compiledSpec['components']['schemas'] ?? null)
            ? $compiledSpec['components']['schemas']
            : [];
        foreach ($compiledSchemas as $schemaName => $schemaDef) {
            if (is_string($schemaName) && is_array($schemaDef)) {
                /** @var array<string, mixed> $typedSchema */
                $typedSchema = $schemaDef;
                $schemas[$schemaName] = $typedSchema;
            }
        }

        return [$paths, $schemas];
    }

    /**
     * @param array<string, array<string, mixed>> $paths
     * @param list<string>                        $disabledModules
     * @return array<string, array<string, mixed>>
     */
    private static function pruneDisabledEnginePaths(array $paths, array $disabledModules): array
    {
        if ($disabledModules === []) {
            return $paths;
        }
        $disabledMap = array_fill_keys($disabledModules, true);
        foreach (array_keys($paths) as $existingPath) {
            if (
                preg_match('#/engine/([a-z0-9_]+)(?:/|$)#', $existingPath, $m) === 1
                && isset($disabledMap[$m[1]])
            ) {
                unset($paths[$existingPath]);
            }
        }

        return $paths;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function resolveTierSpecInfo(AppTier $tier): array
    {
        return match ($tier->value) {
            'panel'     => [
                'Ammonly Panel & Platform API v1',
                'Administrative control plane, identity, access control, audit and dictionaries.',
            ],
            'workspace' => [
                'Ammonly Workspace API v1',
                'Operational SaaS workspace, CRM, quotations, sales pipeline, tickets and invoicing.',
            ],
            'cms'       => [
                'Ammonly CMS & Storefront API v1',
                'Public CMS content, storefront catalog, shopping cart, checkout and customer orders.',
            ],
            default     => ['Ammonly ' . $tier->displayName() . ' API v1', $tier->description()],
        };
    }
}
