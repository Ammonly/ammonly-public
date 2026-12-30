<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Factory;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Client\TierApiClientInterface;
use App\Core\Api\Client\TierApiResponse;
use App\Core\Api\Domain\Model\ApiPlane;
use App\Core\Assistant\Application\Schema\TierAiContextCompiler;
use App\Core\Assistant\Application\Security\AiChatAvailabilityGate;
use App\Core\Assistant\Application\Security\AiOutputAndPromptSanitizer;
use App\Core\Assistant\Application\Security\AiSchemaPolicyGuard;
use App\Core\Assistant\Application\Service\AiAdminManagementService;
use App\Core\Assistant\Application\Service\AiChatOrchestratorService;
use App\Core\Assistant\Application\Service\AiCostInvoiceChatInterceptorService;
use App\Core\Assistant\Application\Service\AiFormPrefillResolverService;
use App\Core\Assistant\Application\Service\AiMutationProposalCreatorService;
use App\Core\Assistant\Application\Service\AiPreflightEnricherService;
use App\Core\Assistant\Application\Service\AiProposalConfirmationService;
use App\Core\Assistant\Application\Service\AiQuotaAndCircuitBreakerService;
use App\Core\Assistant\Application\Service\AiRuntimeLimitsConfig;
use App\Core\Assistant\Application\Service\AiSpeechTranscriptionService;
use App\Core\Assistant\Application\Service\AiWorkspaceActionBuilderService;
use App\Core\Assistant\Application\Service\LlmGatewayService;
use App\Core\Assistant\Application\Service\RemoteTierAiAdminProxyService;
use App\Core\Assistant\Application\Service\TierAiUserProvisioner;
use App\Core\Assistant\Infrastructure\Llm\PinnedCurlJsonTransport;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Assistant\Infrastructure\Repository\SqlAiIntegrationRepository;
use App\Core\Assistant\Infrastructure\Repository\SqlAiThreadAndProposalRepository;
use App\Core\Assistant\Presentation\Api\AiCopilotApiController;
use App\Core\Assistant\Presentation\Api\AiSpeechApiController;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\CentralEngineApiController;
use App\Core\Security\StepUp\Middleware\SudoModeMiddleware;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierTopologyService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Identity\Profiles\Domain\Repository\ProfileMfaPermissionRepositoryInterface;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\AiCostInvoiceDocumentExtractor;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\CostInvoiceIntakeOrchestrator;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionObject;
use Yiisoft\Session\SessionInterface;

/**
 * Composition-root factory wiring `AiCopilotApiController` outside Presentation route groups.
 *
 * @package App\Core\Api\Factory
 */
final readonly class AiCopilotApiFactory
{
    public static function createApiController(
        ?CentralEngineApiController $engineApi,
        ResponseFactoryInterface $factory,
        ?PermissionGuard $guard,
        ?SessionInterface $session,
        ?SudoModeMiddleware $sudoMiddleware = null,
        ?TierApiClientInterface $tierApiClient = null,
    ): ?AiCopilotApiController {
        $pdo = ($engineApi !== null && self::hasCrudService($engineApi)) ? $engineApi->getPdo() : null;
        if ($engineApi === null || $guard === null || !$pdo instanceof \PDO) {
            return null;
        }

        try {
            $limits = new AiRuntimeLimitsConfig($pdo);
            $integRepo = new SqlAiIntegrationRepository($pdo);
            $threadRepo = new SqlAiThreadAndProposalRepository($pdo);
            $sanitizer = new AiOutputAndPromptSanitizer($limits);
            $auditLogger = new SqlAiChatAuditLogger($pdo, $sanitizer);
            $quotaService = new AiQuotaAndCircuitBreakerService($limits, $pdo);
            $llmGateway = new LlmGatewayService($quotaService, $limits, $integRepo);
            $availabilityGate = new AiChatAvailabilityGate($pdo, $integRepo, $guard, $limits);
            $policyGuard = new AiSchemaPolicyGuard();
            $compiler = new TierAiContextCompiler($pdo, $guard, $limits);

            $client = $tierApiClient ?? self::createEngineSubRequestAdapter($engineApi, $session, $pdo);
            $preflight = new AiPreflightEnricherService($pdo, $client);
            $prefillResolver = new AiFormPrefillResolverService($client);
            $workspaceBuilder = new AiWorkspaceActionBuilderService(
                $pdo, $guard, $policyGuard, $preflight, $prefillResolver, $sanitizer, $threadRepo, $auditLogger
            );
            $speechService = new AiSpeechTranscriptionService(
                $availabilityGate, $quotaService, $limits, new PinnedCurlJsonTransport(), $auditLogger
            );
            $speechCtrl = new AiSpeechApiController($speechService, $factory);
            $profileRepo = $guard->getProfileRepository();
            $mfaRepo = $profileRepo instanceof ProfileMfaPermissionRepositoryInterface ? $profileRepo : null;
            $proposalCreator = new AiMutationProposalCreatorService(
                $policyGuard, $preflight, $sanitizer, $threadRepo, $auditLogger, $limits
            );
            $aiDocExtractor = new AiCostInvoiceDocumentExtractor(
                $availabilityGate, $quotaService, $limits, new PinnedCurlJsonTransport(), auditLogger: $auditLogger
            );
            $invoiceInterceptor = new AiCostInvoiceChatInterceptorService(
                new CostInvoiceIntakeOrchestrator($pdo, $guard, $aiDocExtractor),
                $proposalCreator, $policyGuard, $sanitizer, $threadRepo, $auditLogger
            );

            $orchestrator = new AiChatOrchestratorService(
                $availabilityGate, $policyGuard, $compiler, $sanitizer, $llmGateway, $preflight,
                $threadRepo, $auditLogger, $client, $limits, $session, $proposalCreator, null,
                $workspaceBuilder, $invoiceInterceptor
            );
            $confirmationService = new AiProposalConfirmationService(
                $pdo, $threadRepo, $availabilityGate, $policyGuard, $preflight, $client, $auditLogger, $mfaRepo,
                $session
            );
            $adminService = new AiAdminManagementService(
                $integRepo, $threadRepo, $auditLogger, $llmGateway, new TierAiUserProvisioner($pdo, $guard), $compiler
            );

            $activeNodeTier = (new TierPrefixResolver(pdo: $pdo))->resolveTier();
            $remoteAdminProxy = new RemoteTierAiAdminProxyService(
                localNodeTier: $activeNodeTier,
                topologyService: new TierTopologyService($pdo),
                responseFactory: $factory,
            );

            return new AiCopilotApiController(
                availabilityGate: $availabilityGate,
                orchestrator: $orchestrator,
                confirmationService: $confirmationService,
                adminService: $adminService,
                limitsConfig: $limits,
                permissionGuard: $guard,
                factory: $factory,
                sudoMiddleware: $sudoMiddleware,
                speechController: $speechCtrl,
                remoteAdminProxy: $remoteAdminProxy,
            );
        } catch (Exception $e) {
            error_log('[AiCopilotApiFactory] Failed closed during wiring: ' . $e->getMessage());

            return null;
        }
    }

    private const string SUB_ROUTE_REGEX =
        '#^/api/v1/(?:(?:system|user)/)?(?:engine|records)/([a-zA-Z0-9_-]+)(?:/(\d+))?(?:/([a-z-]+))?$#';

    private static function hasCrudService(CentralEngineApiController $engineApi): bool
    {
        $ref = new ReflectionObject($engineApi);

        return $ref->hasProperty('crudService') && $ref->getProperty('crudService')->isInitialized($engineApi);
    }

    /**
     * Dispatches `/api/v1/engine/{module}[/...]` and `/api/v1/records/{module}[/{id}]` sub-requests
     * in-process through `CentralEngineApiController` strictly within the active tier using the
     * conversing human user's live `PermissionContext`.
     */
    public static function createEngineSubRequestAdapter(
        CentralEngineApiController $engineApi,
        ?SessionInterface $session,
        \PDO $pdo,
    ): TierApiClientInterface {
        return new readonly class($engineApi, $session, $pdo) implements TierApiClientInterface {
            private Psr17Factory $psr17;

            public function __construct(
                private CentralEngineApiController $engine,
                private ?SessionInterface $session,
                private \PDO $pdo,
            ) {
                $this->psr17 = new Psr17Factory();
            }

            public function get(AppTier $t, string $ep, array $q = [], ?ApiPlane $p = null): TierApiResponse
            {
                unset($p);
                return $this->dispatch('GET', $t, $ep, [], $q);
            }

            public function post(
                AppTier $t,
                string $ep,
                array $pay = [],
                ?ApiPlane $p = null,
                ?string $k = null,
            ): TierApiResponse {
                unset($p, $k);
                return $this->dispatch('POST', $t, $ep, $pay, []);
            }

            public function put(
                AppTier $t,
                string $ep,
                array $pay = [],
                ?ApiPlane $p = null,
                ?string $k = null,
            ): TierApiResponse {
                unset($p, $k);
                return $this->dispatch('PUT', $t, $ep, $pay, []);
            }

            public function delete(AppTier $t, string $ep, ?ApiPlane $p = null, ?string $k = null): TierApiResponse
            {
                unset($p, $k);
                return $this->dispatch('DELETE', $t, $ep, [], []);
            }

            /**
             * @param array<string, mixed> $payload
             * @param array<string, mixed> $query
             */
            private function dispatch(
                string $method,
                AppTier $targetTier,
                string $endpoint,
                array $payload,
                array $query,
            ): TierApiResponse {
                $activeTier = (new TierPrefixResolver(pdo: $this->pdo))->resolveTier();
                $routeMatch = AiCopilotApiFactory::matchEngineSubRoute($activeTier, $targetTier, $endpoint);
                if ($routeMatch instanceof TierApiResponse) {
                    return $routeMatch;
                }
                $req = AiCopilotApiFactory::buildPsrSubRequest(
                    $this->psr17,
                    $method,
                    $activeTier,
                    $endpoint,
                    $payload,
                    $query
                );
                $ctx = (new PermissionContextFactory($this->session, $this->pdo, $activeTier->value))
                    ->createFromRequest($req);
                $req = $req->withAttribute('permission_context', $ctx);
                $resp = $this->invokeEngineAction(
                    $method,
                    $req,
                    $routeMatch['module'],
                    $routeMatch['record_id'],
                    $routeMatch['sub_action'],
                    $ctx
                );

                return AiCopilotApiFactory::parseEngineResponse($resp);
            }

            private function invokeEngineAction(
                string $m,
                ServerRequestInterface $req,
                string $mod,
                ?int $id,
                string $sub,
                PermissionContext $ctx,
            ): ResponseInterface {
                if ($m === 'GET' && $sub !== '') {
                    return $this->invokeReadSubAction($req, $mod, $id, $sub, $ctx);
                }

                return match (true) {
                    $m === 'GET' && $id !== null    => $this->engine->actionRead($mod, $id, $ctx, $req),
                    $m === 'GET'                    => $this->engine->actionList($req, $mod, $ctx),
                    $m === 'POST'                   => $this->engine->actionCreate($req, $mod, $ctx),
                    $m === 'PUT' && $id !== null    => $this->engine->actionUpdate($req, $mod, $id, $ctx),
                    $m === 'DELETE' && $id !== null => $this->engine->actionDelete($mod, $id, $ctx, $req),
                    default                         => $this->psr17->createResponse(405),
                };
            }

            private function invokeReadSubAction(
                ServerRequestInterface $req,
                string $mod,
                ?int $id,
                string $sub,
                PermissionContext $ctx,
            ): ResponseInterface {
                return match (true) {
                    $sub === 'list' && $id === null            => $this->engine->actionList($req, $mod, $ctx),
                    $sub === 'schema' && $id === null           => $this->engine->actionSchema($mod, $ctx, $req),
                    $sub === 'fields' && $id === null           => $this->engine->actionFields($mod, $ctx),
                    $sub === 'relation-options' && $id === null
                        => $this->engine->actionRelationOptions($req, $mod, $ctx),
                    $sub === 'calendar-events' && $id === null => $this->engine->actionCalendarEvents($req, $mod, $ctx),
                    $sub === 'calendar-events' && $id !== null
                        => $this->engine->actionRelatedCalendarEvents($req, $mod, $id, $ctx),
                    $sub === 'timeline' && $id !== null        => $this->engine->actionTimeline($mod, $id, $ctx, $req),
                    $sub === 'hierarchy' && $id !== null       => $this->engine->actionHierarchy($mod, $id, $ctx, $req),
                    default                                    => $this->psr17->createResponse(404),
                };
            }
        };
    }

    /**
     * @return array{module: string, record_id: ?int, sub_action: string}|TierApiResponse
     */
    public static function matchEngineSubRoute(
        AppTier $activeTier,
        AppTier $targetTier,
        string $endpoint,
    ): array|TierApiResponse {
        if ($targetTier !== $activeTier) {
            return new TierApiResponse(403, [], [], 'Cross-tier sub-request denied.');
        }
        if (preg_match(self::SUB_ROUTE_REGEX, $endpoint, $m) !== 1) {
            return new TierApiResponse(404, [], [], 'Unsupported internal sub-request endpoint.');
        }
        $recordId = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
        $subAction = isset($m[3]) ? strtolower($m[3]) : '';

        return ['module' => $m[1], 'record_id' => $recordId, 'sub_action' => $subAction];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $query
     */
    public static function buildPsrSubRequest(
        Psr17Factory $psr17,
        string $method,
        AppTier $activeTier,
        string $endpoint,
        array $payload,
        array $query,
    ): ServerRequestInterface {
        $uri = $endpoint;
        if ($query !== []) {
            $uri .= '?' . http_build_query($query);
        }
        $req = $psr17->createServerRequest($method, $uri)
            ->withHeader('X-App-Tier', $activeTier->value)
            ->withQueryParams($query);
        if ($payload !== []) {
            $raw = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $req->getBody()->write($raw);
            $req->getBody()->rewind();
            $req = $req->withHeader('Content-Type', 'application/json')->withParsedBody($payload);
        }

        return $req;
    }

    public static function parseEngineResponse(ResponseInterface $resp): TierApiResponse
    {
        $code = $resp->getStatusCode();
        $body = (string) $resp->getBody();
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            $fallbackText = $body !== '' ? $body : 'HTTP ' . $code;

            return new TierApiResponse($code, [], [], $code >= 400 ? $fallbackText : null, $body);
        }
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;

        return new TierApiResponse($code, $data, [], self::extractDecodedError($decoded, $code), $body);
    }

    /** @param array<string, mixed> $decoded */
    private static function extractDecodedError(array $decoded, int $code): ?string
    {
        $err = $code >= 400 ? 'Request failed' : null;
        if (isset($decoded['error'])) {
            $err = is_array($decoded['error'])
                ? (string) ($decoded['error']['message'] ?? 'Error')
                : (string) $decoded['error'];
        } elseif ($code >= 400 && is_string($decoded['message'] ?? null)) {
            $err = $decoded['message'];
        }

        return $err;
    }
}
