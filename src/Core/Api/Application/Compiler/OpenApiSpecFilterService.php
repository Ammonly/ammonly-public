<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Application\Compiler;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ActorCompiledManifest;
use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Api\Domain\Model\TierCompiledManifest;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Generates and filters OpenAPI 3.1 JSON specifications from compiled Tier and Actor manifests.
 *
 * Ensures disabled modules and unauthorized methods/fields are completely absent from
 * exported OpenAPI contracts, while annotating `Idempotency-Key`, `X-Sudo-Token`,
 * `X-Order-Token`, reusable pagination parameters, rate-limit headers, and `{module}_read` /
 * `{module}_write` schemas typed by `uitype_id`.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class OpenApiSpecFilterService
{
    /**
     * @param array<string, array<string, int>> $fieldUiTypesByModule Optional `{module => {field_key => uitype_id}}`.
     */
    public function __construct(
        private array $fieldUiTypesByModule = [],
    ) {
    }

    /**
     * Builds an OpenAPI 3.1 array strictly from a TierCompiledManifest.
     *
     * @param array<string, array<string, int>> $fieldUiTypesByModule Optional per-call UIType map override.
     * @return array<string, mixed>
     */
    public function buildTierArray(
        TierCompiledManifest $manifest,
        ?string $serverUrl = null,
        array $fieldUiTypesByModule = [],
    ): array {
        $uiTypeMap = array_replace_recursive($this->fieldUiTypesByModule, $fieldUiTypesByModule);
        $moduleSchemas = $this->buildModuleSchemas(
            $manifest->moduleFieldsByModule,
            $manifest->moduleFieldsByModule,
            $manifest->methodsByCode,
            $uiTypeMap
        );
        $compiledModules = $this->extractCompiledModuleSet($moduleSchemas);

        return [
            'openapi'    => '3.1.0',
            'info'       => [
                'title'       => sprintf('Ammonly %s Tier API v1', ucfirst($manifest->tier->value)),
                'version'     => '1.0.' . $manifest->epoch,
                'description' => sprintf(
                    'Compiled 3-plane REST API specification for %s tier (epoch %d).',
                    $manifest->tier->value,
                    $manifest->epoch
                ),
            ],
            'servers'    => [
                ['url' => $serverUrl ?? ('/' . $manifest->tier->folderName())],
            ],
            'paths'      => $this->buildPaths($manifest->tier, $manifest->methodsByCode, null, $compiledModules),
            'components' => [
                'securitySchemes' => self::canonicalSecuritySchemes(),
                'headers'         => self::canonicalHeaders(),
                'parameters'      => self::canonicalParameters(),
                'schemas'         => array_merge(self::canonicalEnvelopeSchemas(), $moduleSchemas),
            ],
        ];
    }

    /**
     * Builds an OpenAPI 3.1 JSON specification strictly from a TierCompiledManifest.
     *
     * @param array<string, array<string, int>> $fieldUiTypesByModule
     */
    public function buildForTier(
        TierCompiledManifest $manifest,
        ?string $serverUrl = null,
        array $fieldUiTypesByModule = [],
    ): string {
        $spec = $this->buildTierArray($manifest, $serverUrl, $fieldUiTypesByModule);

        return (string) json_encode($spec, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Builds a personalized OpenAPI 3.1 JSON specification strictly for a single ActorCompiledManifest.
     *
     * @param array<string, array<string, int>> $fieldUiTypesByModule
     */
    public function buildForActor(
        ActorCompiledManifest $manifest,
        string $actorLabel = 'API Actor',
        ?string $serverUrl = null,
        array $fieldUiTypesByModule = [],
    ): string {
        $uiTypeMap = array_replace_recursive($this->fieldUiTypesByModule, $fieldUiTypesByModule);
        $moduleSchemas = $this->buildModuleSchemas(
            $manifest->fieldsReadByModule,
            $manifest->fieldsWriteByModule,
            $manifest->methodsByCode,
            $uiTypeMap
        );
        $compiledModules = $this->extractCompiledModuleSet($moduleSchemas);

        $spec = [
            'openapi'    => '3.1.0',
            'info'       => [
                'title'       => sprintf(
                    'Ammonly %s (%s Plane) — %s',
                    ucfirst($manifest->tier->value),
                    ucfirst($manifest->plane->value),
                    $actorLabel
                ),
                'version'     => sprintf('1.%d.%d', $manifest->tierEpoch, $manifest->actorPermEpoch),
                'description' => sprintf(
                    'Personalized least-privilege OpenAPI 3.1 contract (vector %s).',
                    substr($manifest->permissionVectorHash, 0, 12)
                ),
            ],
            'servers'    => [
                ['url' => $serverUrl ?? ('/' . $manifest->tier->folderName())],
            ],
            'paths'      => $this->buildPaths($manifest->tier, $manifest->methodsByCode, $manifest, $compiledModules),
            'components' => [
                'securitySchemes' => self::canonicalSecuritySchemes(),
                'headers'         => self::canonicalHeaders(),
                'parameters'      => self::canonicalParameters(),
                'schemas'         => array_merge(self::canonicalEnvelopeSchemas(), $moduleSchemas),
            ],
        ];

        return (string) json_encode($spec, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, ApiMethodDefinition> $methodsByCode
     * @param array<string, bool>                $compiledModules
     * @return array<string, array<string, mixed>>
     */
    private function buildPaths(
        AppTier $tier,
        array $methodsByCode,
        ?ActorCompiledManifest $actorManifest,
        array $compiledModules,
    ): array {
        $paths = [];
        foreach ($methodsByCode as $def) {
            $route = $def->canonicalPlaneRoutePattern($tier);
            $verb = strtolower($def->httpMethod === '*' ? 'get' : $def->httpMethod);
            $requiresToken = $actorManifest?->requiresEphemeralToken($def->methodCode) ?? false;
            $paths[$route][$verb] = $this->buildOperation($def, $route, $requiresToken, $compiledModules);
        }
        ksort($paths);

        return $paths;
    }

    /**
     * @param array<string, bool> $compiledModules
     * @return array<string, mixed>
     */
    private function buildOperation(
        ApiMethodDefinition $def,
        string $route,
        bool $requiresEphemeralToken,
        array $compiledModules,
    ): array {
        $verb = strtolower($def->httpMethod === '*' ? 'get' : $def->httpMethod);
        $parameters = $this->extractPathParameters($route);
        if ($def->requiresIdempotency) {
            $parameters[] = [
                'name'     => 'Idempotency-Key',
                'in'       => 'header',
                'required' => true,
                'schema'   => ['type' => 'string', 'minLength' => 16, 'maxLength' => 64],
            ];
        }
        if ($def->requiresStepUpSudo) {
            $parameters[] = [
                'name'     => 'X-Sudo-Token',
                'in'       => 'header',
                'required' => true,
                'schema'   => ['type' => 'string'],
            ];
        }
        if ($requiresEphemeralToken) {
            $parameters[] = [
                'name'     => 'X-Order-Token',
                'in'       => 'header',
                'required' => true,
                'schema'   => ['type' => 'string'],
            ];
        }
        if (OpenApiComponentSchemaBuilder::isPaginatedGetOperation(
            $verb,
            $route,
            $def->methodCode,
            $def->paginated
        )) {
            $parameters = array_merge($parameters, OpenApiComponentSchemaBuilder::paginationParameterRefs());
        }

        $readSchema = OpenApiComponentSchemaBuilder::resolveModuleReadEnvelopeSchema(
            $def,
            $verb,
            $route,
            $compiledModules
        );
        $isExport = OpenApiComponentSchemaBuilder::isExportOperation($verb, $route, $def->methodCode);
        $op = [
            'operationId' => $def->methodCode,
            'tags'        => [$def->apiPlane->value . ':' . $def->moduleName],
            'summary'     => $def->description !== '' ? $def->description : $def->methodCode,
            'security'    => $this->resolveOperationSecurity($def->apiPlane),
            'responses'   => self::canonicalResponses($verb, $readSchema, $isExport),
        ];
        if ($parameters !== []) {
            $op['parameters'] = $parameters;
        }
        if (in_array($verb, ['post', 'put', 'patch'], true)) {
            $hasModuleWrite = $def->isModuleScoped
                && $def->moduleName !== ''
                && strtolower($def->moduleName) !== 'engine'
                && isset($compiledModules[$def->moduleName]);
            $schemaRef = $hasModuleWrite
                ? '#/components/schemas/' . $def->moduleName . '_write'
                : '#/components/schemas/GenericPayload';
            $op['requestBody'] = [
                'required' => false,
                'content'  => ['application/json' => ['schema' => ['$ref' => $schemaRef]]],
            ];
        }

        return $op;
    }

    /** @return list<array<string, mixed>> */
    private function extractPathParameters(string $route): array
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

    /** @return list<array<string, list<string>>> */
    private function resolveOperationSecurity(ApiPlane $plane): array
    {
        return match ($plane) {
            ApiPlane::System => [['Ed25519PanelSignature' => []]],
            ApiPlane::User   => [['TierBearerApiKey' => []], ['TierSessionCookie' => []]],
            ApiPlane::Guest  => [['GuestPlanePolicy' => []]],
        };
    }

    /** @return array<string, array<string, string>> */
    public static function canonicalSecuritySchemes(): array
    {
        return [
            'Ed25519PanelSignature' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Signature'],
            'TierBearerApiKey'      => ['type' => 'http', 'scheme' => 'bearer'],
            'TierSessionCookie'     => ['type' => 'apiKey', 'in' => 'cookie', 'name' => 'AMMONLY_SID'],
            'GuestPlanePolicy'      => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Ammonly-Tier'],
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function canonicalHeaders(): array
    {
        return OpenApiComponentSchemaBuilder::canonicalHeaders();
    }

    /** @return array<string, array<string, mixed>> */
    public static function canonicalParameters(): array
    {
        return OpenApiComponentSchemaBuilder::canonicalParameters();
    }

    /** @return array<string, array<string, mixed>> */
    public static function canonicalEnvelopeSchemas(): array
    {
        return OpenApiComponentSchemaBuilder::canonicalEnvelopeSchemas();
    }

    /**
     * @param array<string, mixed>|null $okSchemaOverride
     * @return array<int|string, array<string, mixed>>
     */
    public static function canonicalResponses(
        ?string $httpMethod = null,
        ?array $okSchemaOverride = null,
        bool $isStreamExport = false,
    ): array {
        return OpenApiComponentSchemaBuilder::buildResponses($httpMethod, $okSchemaOverride, $isStreamExport);
    }

    /**
     * @param array<string, array<int|string, int|string>> $fieldsReadByModule
     * @param array<string, array<int|string, int|string>> $fieldsWriteByModule
     * @param array<string, ApiMethodDefinition>           $methodsByCode
     * @param array<string, array<string, int>>            $uiTypeMap
     * @return array<string, array<string, mixed>>
     */
    private function buildModuleSchemas(
        array $fieldsReadByModule,
        array $fieldsWriteByModule,
        array $methodsByCode,
        array $uiTypeMap,
    ): array {
        $scopedModules = [];
        foreach ($methodsByCode as $def) {
            if ($def->isModuleScoped && $def->moduleName !== '' && strtolower($def->moduleName) !== 'engine') {
                $scopedModules[] = $def->moduleName;
            }
        }
        $modules = array_values(array_unique(array_merge(
            array_keys($fieldsReadByModule),
            array_keys($fieldsWriteByModule),
            $scopedModules
        )));
        sort($modules);

        $schemas = [];
        foreach ($modules as $mod) {
            $modTypes = is_array($uiTypeMap[$mod] ?? null) ? $uiTypeMap[$mod] : [];
            $schemas[$mod . '_read'] = OpenApiUiTypeSchemaMapper::fieldsToObjectSchema(
                $fieldsReadByModule[$mod] ?? [],
                $modTypes,
                true
            );
            $schemas[$mod . '_write'] = OpenApiUiTypeSchemaMapper::fieldsToObjectSchema(
                $fieldsWriteByModule[$mod] ?? [],
                $modTypes,
                false
            );
        }

        return $schemas;
    }

    /**
     * @param array<string, array<string, mixed>> $moduleSchemas
     * @return array<string, bool>
     */
    private function extractCompiledModuleSet(array $moduleSchemas): array
    {
        $set = [];
        foreach (array_keys($moduleSchemas) as $schemaName) {
            if (str_ends_with($schemaName, '_read')) {
                $set[substr($schemaName, 0, -5)] = true;
            }
        }

        return $set;
    }
}
