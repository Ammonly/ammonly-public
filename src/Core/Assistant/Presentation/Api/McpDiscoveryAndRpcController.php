<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Schema\DefaultAiSchemaFactory;
use App\Core\Assistant\Application\Schema\TierAiAtlasCompiler;
use App\Core\Assistant\Presentation\Dto\McpJsonRpcRequestDto;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Model\UiTypeId;
use App\Core\Search\Application\Service\GlobalSearchServiceInterface;
use App\Core\Search\Domain\Model\SearchMode;
use App\Core\Search\Domain\Model\SearchQuery;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;

/**
 * CBAC-enforced Model Context Protocol (MCP) discovery manifest and read-only JSON-RPC 2.0 controller.
 *
 * Strictly delegates all metadata and record lookups through `TierAiAtlasCompiler` and `GlobalSearchServiceInterface`
 * under the authenticated caller's `PermissionContext`, API key scopes (`mcp:read`), and `canRecord()` BOLA rules.
 *
 * @package App\Core\Assistant\Presentation\Api
 */
final readonly class McpDiscoveryAndRpcController
{
    use ApiResponseTrait;

    private const string MCP_PROTOCOL_VERSION = '2024-11-05';
    private const string REQUIRED_SCOPE = 'mcp:read';

    public function __construct(
        private TierAiAtlasCompiler $atlasCompiler,
        private GlobalSearchServiceInterface $searchService,
        private PermissionGuard $permissionGuard,
        private ResponseFactoryInterface $factory,
        private RequestValidationService $validator = new RequestValidationService(),
    ) {
    }

    /**
     * Serves `GET /.well-known/mcp.json` and `GET /api/v1/mcp/manifest`.
     */
    public function manifest(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effectiveCtx = $this->resolvePermissionContext($request, $ctx);
        $denied = $this->authorizeMcpAccess($request, $effectiveCtx);
        if ($denied !== null) {
            return $denied;
        }
        $tier = $this->resolveCurrentTier($request, $effectiveCtx);

        return $this->buildJsonResponse($this->factory, [
            'protocolVersion' => self::MCP_PROTOCOL_VERSION,
            'serverInfo'      => $this->buildServerInfo($tier),
            'endpoint'        => '/api/v1/mcp',
            'capabilities'    => [
                'tools' => ['listChanged' => false],
            ],
        ]);
    }

    /**
     * Handles `POST /api/v1/mcp` read-only JSON-RPC 2.0 calls.
     */
    public function handleRpc(ServerRequestInterface $request, ?PermissionContext $ctx = null): ResponseInterface
    {
        $effectiveCtx = $this->resolvePermissionContext($request, $ctx);
        $denied = $this->authorizeMcpAccess($request, $effectiveCtx);
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, McpJsonRpcRequestDto::class);
        if (!$validation->isValid() || !$validation->getDto() instanceof McpJsonRpcRequestDto) {
            $dto = $validation->getDto();
            $rpcId = $dto instanceof McpJsonRpcRequestDto ? $dto->id : null;

            return $this->buildJsonResponse($this->factory, [
                'jsonrpc' => '2.0',
                'id'      => $rpcId,
                'success' => false,
                'error'   => [
                    'code'    => -32600,
                    'message' => 'Invalid JSON-RPC 2.0 request.',
                    'data'    => $validation->getErrors(),
                ],
                'errors'  => $validation->getErrors(),
            ], 422);
        }

        /** @var McpJsonRpcRequestDto $dto */
        $dto = $validation->getDto();
        $tier = $this->resolveCurrentTier($request, $effectiveCtx);

        return $this->dispatchJsonRpcMethod($dto, $tier, $effectiveCtx);
    }

    private function dispatchJsonRpcMethod(
        McpJsonRpcRequestDto $dto,
        AppTier $tier,
        PermissionContext $ctx,
    ): ResponseInterface {
        $params = $dto->params ?? [];

        return match ($dto->method) {
            'initialize' => $this->jsonRpcSuccess($dto->id, [
                'protocolVersion' => self::MCP_PROTOCOL_VERSION,
                'capabilities'    => ['tools' => ['listChanged' => false]],
                'serverInfo'      => $this->buildServerInfo($tier),
            ]),
            'notifications/initialized', 'ping' => $this->jsonRpcSuccess($dto->id, new stdClass()),
            'tools/list' => $this->jsonRpcSuccess($dto->id, ['tools' => $this->buildToolDefinitions()]),
            'tools/call' => $this->handleToolCall($dto->id, $params, $tier, $ctx),
            default      => $this->jsonRpcError($dto->id, -32601, sprintf('Method "%s" not found.', $dto->method)),
        };
    }

    /**
     * @param array<string, mixed> $params
     */
    private function handleToolCall(
        string|int|null $rpcId,
        array $params,
        AppTier $tier,
        PermissionContext $ctx,
    ): ResponseInterface {
        $toolName = trim((string) ($params['name'] ?? ''));
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        return match ($toolName) {
            'ammonly_list_modules'    => $this->jsonRpcSuccess($rpcId, $this->callListModules($tier, $ctx)),
            'ammonly_describe_module' => $this->jsonRpcSuccess($rpcId, $this->callDescribeModule($tier, $ctx, $args)),
            'ammonly_search_records'  => $this->jsonRpcSuccess($rpcId, $this->callSearchRecords($ctx, $args)),
            default                   => $this->jsonRpcError(
                $rpcId,
                -32602,
                sprintf('Unknown MCP tool "%s".', $toolName)
            ),
        };
    }

    /** @return array<string, mixed> */
    private function callListModules(AppTier $tier, PermissionContext $ctx): array
    {
        $modules = [];
        foreach ($this->atlasCompiler->collectPermittedModules($tier, $ctx) as $item) {
            $row = $item['row'];
            $rawRoute = trim((string) ($row['route_url'] ?? ''));
            $modules[] = [
                'name'       => $item['name'],
                'label'      => (string) ($row['label'] ?? $item['name']),
                'type'       => strtolower(trim((string) ($row['type'] ?? 'crud'))),
                'route_url'  => '/' . ltrim($rawRoute !== '' ? $rawRoute : ('/' . $item['name']), '/'),
                'menu_path'  => $item['menu'],
                'operations' => $item['operations'],
            ];
        }
        $payload = ['tier' => $tier->value, 'count' => count($modules), 'modules' => $modules];

        return DefaultAiSchemaFactory::formatMcpToolResult($payload, false);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callDescribeModule(AppTier $tier, PermissionContext $ctx, array $args): array
    {
        $target = strtolower(trim((string) ($args['module'] ?? '')));
        if ($target === '' || !$this->permissionGuard->canView($ctx, 'module', $target)) {
            return DefaultAiSchemaFactory::formatMcpToolResult(
                ['error' => 'Module is not accessible on active tier.'],
                true
            );
        }
        $matched = null;
        foreach ($this->atlasCompiler->collectPermittedModules($tier, $ctx) as $item) {
            if ($item['name'] === $target) {
                $matched = $item;
                break;
            }
        }
        if ($matched === null) {
            return DefaultAiSchemaFactory::formatMcpToolResult(
                ['error' => 'Module was not found on active tier.'],
                true
            );
        }

        $uiCatalog = DefaultAiSchemaFactory::uiTypeReferenceCatalog();
        $fields = [];
        foreach ($matched['fields'] as $f) {
            $key = trim((string) ($f['field_key'] ?? ''));
            if ($key === '' || !$this->permissionGuard->canField($ctx, $target, $key, 'read')) {
                continue;
            }
            $uiId = (int) ($f['uitype_id'] ?? UiTypeId::StringInput->value);
            $fields[] = [
                'field_key'    => $key,
                'label'        => trim((string) ($f['label'] ?? $key)),
                'uitype_id'    => $uiId,
                'uitype_label' => $uiCatalog[$uiId] ?? 'Field',
                'is_mandatory' => (int) ($f['is_mandatory'] ?? 0) === 1,
                'is_readonly'  => (int) ($f['is_readonly'] ?? 0) === 1,
            ];
        }
        $row = $matched['row'];
        $rawRoute = trim((string) ($row['route_url'] ?? ''));

        return DefaultAiSchemaFactory::formatMcpToolResult([
            'tier'         => $tier->value,
            'name'         => $target,
            'label'        => (string) ($row['label'] ?? $target),
            'type'         => strtolower(trim((string) ($row['type'] ?? 'crud'))),
            'route_url'    => '/' . ltrim($rawRoute !== '' ? $rawRoute : ('/' . $target), '/'),
            'api_endpoint' => '/api/v1/engine/' . $target,
            'operations'   => $matched['operations'],
            'fields'       => $fields,
        ], false);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callSearchRecords(PermissionContext $ctx, array $args): array
    {
        $rawQuery = trim((string) ($args['query'] ?? $args['q'] ?? ''));
        if ($rawQuery === '') {
            return DefaultAiSchemaFactory::formatMcpToolResult(
                ['error' => 'Non-empty search query is required.'],
                true
            );
        }
        $mode = SearchMode::fromInput(is_string($args['mode'] ?? null) ? $args['mode'] : null);
        $rawMods = is_array($args['modules'] ?? null) ? $args['modules'] : [];
        $modules = array_values(array_filter(array_map(
            static fn(mixed $m): string => is_scalar($m) ? strtolower(trim((string) $m)) : '',
            $rawMods
        )));
        $limit = max(1, min(25, (int) ($args['limit'] ?? 10)));
        $resultSet = $this->searchService->search(new SearchQuery($rawQuery, $mode, $modules, $limit), $ctx);

        $groups = [];
        $totalAccessible = 0;
        foreach ($resultSet->groups as $group) {
            if (!$this->permissionGuard->canView($ctx, 'module', $group->moduleName)) {
                continue;
            }
            $visibleItems = [];
            foreach ($group->results as $item) {
                if ($item->isAccessible) {
                    $visibleItems[] = $item->jsonSerialize();
                }
            }
            if ($visibleItems !== []) {
                $totalAccessible += count($visibleItems);
                $groups[] = [
                    'module_name'  => $group->moduleName,
                    'module_label' => $group->moduleLabel,
                    'count'        => count($visibleItems),
                    'results'      => $visibleItems,
                ];
            }
        }

        return DefaultAiSchemaFactory::formatMcpToolResult([
            'query'         => $resultSet->query,
            'mode'          => $resultSet->mode,
            'total_results' => $totalAccessible,
            'groups'        => $groups,
        ], false);
    }

    private function authorizeMcpAccess(ServerRequestInterface $request, PermissionContext $ctx): ?ResponseInterface
    {
        if (!$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->jsonError($this->factory, 'Authentication is required.', 401);
        }
        $isApiKeyRequest = strtolower(trim((string) $request->getAttribute('auth_type', ''))) === 'token'
            || $request->getAttribute('api_key') !== null
            || is_array($request->getAttribute('scopes'));
        $isPermitted = $isApiKeyRequest
            ? $this->hasMcpReadScope($request)
            : $this->permissionGuard->canTool($ctx, 'ai_chat');

        return $isPermitted
            ? null
            : $this->jsonError($this->factory, 'Access denied to Model Context Protocol endpoint.', 403);
    }

    private function hasMcpReadScope(ServerRequestInterface $request): bool
    {
        $scopes = $request->getAttribute('scopes');
        if (!is_array($scopes)) {
            $apiKey = $request->getAttribute('api_key');
            $scopes = (is_object($apiKey) && isset($apiKey->scopes) && is_array($apiKey->scopes))
                ? $apiKey->scopes
                : [];
        }

        return in_array(self::REQUIRED_SCOPE, $scopes, true) || in_array('*', $scopes, true);
    }

    private function resolvePermissionContext(
        ServerRequestInterface $request,
        ?PermissionContext $ctx,
    ): PermissionContext {
        if ($ctx !== null) {
            return $ctx;
        }
        $attr = $request->getAttribute('permission_context') ?? $request->getAttribute(PermissionContext::class);

        return $attr instanceof PermissionContext ? $attr : PermissionContext::anonymous('0.0.0.0');
    }

    private function resolveCurrentTier(ServerRequestInterface $request, PermissionContext $ctx): AppTier
    {
        $hdr = trim($request->getHeaderLine('X-App-Tier'));
        if ($hdr !== '') {
            $parsed = AppTier::tryFromProfile($hdr);
            $isControlActor = AppTier::tryFromTierId($ctx->actorTierId)?->isControlPlane() === true;
            if ($parsed !== null && ($parsed->tierId() === $ctx->actorTierId || $isControlActor)) {
                return $parsed;
            }
        }

        return AppTier::tryFromTierId($ctx->actorTierId) ?? AppTier::controlPlane();
    }

    /** @return array{name: string, version: string, tier: string} */
    private function buildServerInfo(AppTier $tier): array
    {
        return ['name' => 'ammonly-' . $tier->value . '-mcp', 'version' => '1.0.0', 'tier' => $tier->value];
    }

    /** @return list<array<string, mixed>> */
    private function buildToolDefinitions(): array
    {
        return [
            [
                'name'        => 'ammonly_list_modules',
                'description' => 'List active tier modules permitted for the authenticated user.',
                'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass()],
            ],
            [
                'name'        => 'ammonly_describe_module',
                'description' => 'Describe permitted fields, UITypes, and operations of an active tier module.',
                'inputSchema' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['module'],
                    'properties' => ['module' => ['type' => 'string']],
                ],
            ],
            [
                'name'        => 'ammonly_search_records',
                'description' => 'Search accessible records across permitted modules on the active tier.',
                'inputSchema' => [
                    'type' => 'object', 'additionalProperties' => false, 'required' => ['query'],
                    'properties' => [
                        'query'   => ['type' => 'string'],
                        'mode'    => ['type' => 'string'],
                        'modules' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'limit'   => ['type' => 'integer'],
                    ],
                ],
            ],
        ];
    }

    private function jsonRpcSuccess(string|int|null $id, mixed $result): ResponseInterface
    {
        return $this->buildJsonResponse($this->factory, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function jsonRpcError(string|int|null $id, int $code, string $message): ResponseInterface
    {
        return $this->buildJsonResponse($this->factory, [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => ['code' => $code, 'message' => $message],
        ], 400);
    }
}
