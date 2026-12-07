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
 * exported OpenAPI contracts, while annotating `Idempotency-Key`, `X-Sudo-Token`, and
 * `X-Order-Token` protocol requirements.
 *
 * @package App\Core\Api\Application\Compiler
 */
final readonly class OpenApiSpecFilterService
{
    /**
     * Builds an OpenAPI 3.1 array strictly from a TierCompiledManifest.
     *
     * @return array<string, mixed>
     */
    public function buildTierArray(
        TierCompiledManifest $manifest,
        ?string $serverUrl = null,
    ): array {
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
            'paths'      => $this->buildPaths($manifest->tier, $manifest->methodsByCode, null),
            'components' => [
                'securitySchemes' => self::canonicalSecuritySchemes(),
                'schemas'         => array_merge(
                    self::canonicalEnvelopeSchemas(),
                    $this->buildModuleSchemas($manifest->moduleFieldsByModule, $manifest->moduleFieldsByModule)
                ),
            ],
        ];
    }

    /**
     * Builds an OpenAPI 3.1 JSON specification strictly from a TierCompiledManifest.
     */
    public function buildForTier(
        TierCompiledManifest $manifest,
        ?string $serverUrl = null,
    ): string {
        $spec = $this->buildTierArray($manifest, $serverUrl);

        return (string) json_encode($spec, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Builds a personalized OpenAPI 3.1 JSON specification strictly for a single ActorCompiledManifest.
     */
    public function buildForActor(
        ActorCompiledManifest $manifest,
        string $actorLabel = 'API Actor',
        ?string $serverUrl = null,
    ): string {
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
            'paths'      => $this->buildPaths($manifest->tier, $manifest->methodsByCode, $manifest),
            'components' => [
                'securitySchemes' => self::canonicalSecuritySchemes(),
                'schemas'         => array_merge(
                    self::canonicalEnvelopeSchemas(),
                    $this->buildModuleSchemas($manifest->fieldsReadByModule, $manifest->fieldsWriteByModule)
                ),
            ],
        ];

        return (string) json_encode($spec, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, ApiMethodDefinition> $methodsByCode
     * @return array<string, array<string, mixed>>
     */
    private function buildPaths(
        AppTier $tier,
        array $methodsByCode,
        ?ActorCompiledManifest $actorManifest,
    ): array {
        $paths = [];
        foreach ($methodsByCode as $def) {
            $route = $def->canonicalPlaneRoutePattern($tier);
            $verb = strtolower($def->httpMethod === '*' ? 'get' : $def->httpMethod);
            $requiresToken = $actorManifest?->requiresEphemeralToken($def->methodCode) ?? false;
            $paths[$route][$verb] = $this->buildOperation($def, $route, $requiresToken);
        }
        ksort($paths);

        return $paths;
    }

    /** @return array<string, mixed> */
    private function buildOperation(ApiMethodDefinition $def, string $route, bool $requiresEphemeralToken): array
    {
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

        $verb = strtolower($def->httpMethod === '*' ? 'get' : $def->httpMethod);
        $op = [
            'operationId' => $def->methodCode,
            'tags'        => [$def->apiPlane->value . ':' . $def->moduleName],
            'summary'     => $def->description !== '' ? $def->description : $def->methodCode,
            'security'    => $this->resolveOperationSecurity($def->apiPlane),
            'responses'   => self::canonicalResponses(),
        ];
        if ($parameters !== []) {
            $op['parameters'] = $parameters;
        }
        if (in_array($verb, ['post', 'put', 'patch'], true)) {
            $schemaRef = $def->isModuleScoped && $def->moduleName !== '' && strtolower($def->moduleName) !== 'engine'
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
    public static function canonicalEnvelopeSchemas(): array
    {
        return [
            'ApiResponseSuccess' => [
                'type'       => 'object',
                'required'   => ['success'],
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'data'    => ['type' => 'object'],
                    'meta'    => ['type' => 'object'],
                ],
            ],
            'ApiResponseError' => [
                'type'       => 'object',
                'required'   => ['success'],
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'error'   => ['type' => ['string', 'object']],
                ],
            ],
            'GenericPayload' => [
                'type'                 => 'object',
                'additionalProperties' => true,
            ],
        ];
    }

    /** @return array<int|string, array<string, mixed>> */
    public static function canonicalResponses(): array
    {
        $ok = [
            'description' => 'Authorized JSON envelope response.',
            'content'     => [
                'application/json' => ['schema' => ['$ref' => '#/components/schemas/ApiResponseSuccess']],
            ],
        ];
        $err = [
            'description' => 'Error JSON envelope response.',
            'content'     => [
                'application/json' => ['schema' => ['$ref' => '#/components/schemas/ApiResponseError']],
            ],
        ];

        return [
            '200' => $ok,
            '201' => $ok,
            '204' => ['description' => 'No content.'],
            '400' => $err,
            '401' => $err,
            '403' => $err,
            '404' => $err,
            '409' => $err,
            '422' => $err,
            '429' => $err,
        ];
    }

    /**
     * @param array<string, list<string>> $fieldsReadByModule
     * @param array<string, list<string>> $fieldsWriteByModule
     * @return array<string, array<string, mixed>>
     */
    private function buildModuleSchemas(array $fieldsReadByModule, array $fieldsWriteByModule): array
    {
        $schemas = [];
        $modules = array_values(array_unique(array_merge(
            array_keys($fieldsReadByModule),
            array_keys($fieldsWriteByModule)
        )));
        sort($modules);

        foreach ($modules as $mod) {
            $schemas[$mod . '_read'] = $this->fieldsToObjectSchema($fieldsReadByModule[$mod] ?? []);
            $schemas[$mod . '_write'] = $this->fieldsToObjectSchema($fieldsWriteByModule[$mod] ?? []);
        }

        return $schemas;
    }

    /**
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private function fieldsToObjectSchema(array $fields): array
    {
        $props = [];
        foreach ($fields as $field) {
            $props[$field] = ['type' => ['string', 'number', 'boolean', 'null']];
        }

        return [
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => $props,
        ];
    }
}
