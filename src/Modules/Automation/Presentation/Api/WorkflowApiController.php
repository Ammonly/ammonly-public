<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Http\Application\Service\FileDownloadService;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Automation\Application\Security\WorkflowGraphDefinitionGuard;
use App\Modules\Automation\Application\Service\{
    WorkflowDagEngine, WorkflowPackageSerializer, WorkflowSummaryBuilder,
};
use App\Modules\Automation\Domain\{
    Model\Workflow, Repository\WorkflowRepositoryInterface, Service\WorkflowBlueprintCatalog,
};
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use App\Shared\Utils\JsonArrayHelper;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Workflow Graph, Summary, Package Import/Export, Wizard, PinData, Blueprints & Replay REST API Controller.
 */
final readonly class WorkflowApiController
{
    use ApiResponseTrait;

    private const string ERROR_WORKFLOW_NOT_FOUND = WorkflowApiRecordAuthorizer::ERROR_WORKFLOW_NOT_FOUND;
    private const string EXPORT_CSP_HEADER = "sandbox; default-src 'none'";

    private WorkflowPackageSerializer $serializer;
    private WorkflowSummaryBuilder $summaryBuilder;
    private FileDownloadService $fileDownloadService;
    private WorkflowApiRecordAuthorizer $recordAuthorizer;

    public function __construct(
        private WorkflowRepositoryInterface $workflowRepo,
        private WorkflowDagEngine $dagEngine,
        private Psr17Factory $psr17,
        ModuleAccessAuthorizer $authorizer,
        UniversalCrudServiceInterface $crudService,
        ?WorkflowPackageSerializer $serializer = null,
        private ?WorkflowExecutionApiController $executionApi = null,
        ?PermissionGuard $permissionGuard = null,
    ) {
        $this->serializer = $serializer ?? new WorkflowPackageSerializer();
        $this->summaryBuilder = new WorkflowSummaryBuilder($this->serializer);
        $this->fileDownloadService = new FileDownloadService(null, $this->psr17, $this->psr17);
        $this->recordAuthorizer = new WorkflowApiRecordAuthorizer(
            $this->workflowRepo, $authorizer, $crudService, $this->psr17, $permissionGuard
        );
    }

    public function getExecutionController(): ?WorkflowExecutionApiController
    {
        return $this->executionApi;
    }

    public function actionGetGraph(int $id, PermissionContext $context): ResponseInterface
    {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $context, false, 'read');
        if ($err !== null || $workflow === null) {
            return $err ?? $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404);
        }

        return $this->jsonSuccess($this->psr17, [
            'id' => $workflow->id, 'name' => $workflow->name, 'target_module' => $workflow->targetModule,
            'trigger_type' => $workflow->triggerType,
            'graph_data' => $workflow->graphData !== null ? JsonArrayHelper::decode($workflow->graphData) : [],
            'compiled_flow' => $workflow->compiledFlow, 'total_runs' => $workflow->totalRuns,
            'last_run_at' => $workflow->lastRunAt,
        ]);
    }

    public function actionSaveGraph(ServerRequestInterface $req, int $id, PermissionContext $ctx): ResponseInterface
    {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $ctx, true, 'edit');
        $payload = (new RequestValidationService())->extractSanitizedBody($req);
        if ($err !== null || $workflow === null) {
            return $err ?? $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404);
        }
        [$canonicalGraph, $guardErr] = $this->recordAuthorizer->normalizeAndAuthorizeGraph(
            $payload['graph_data'] ?? null, $workflow->targetModule, $ctx
        );
        if ($guardErr !== null || $canonicalGraph === null) {
            return $guardErr ?? $this->jsonError($this->psr17, 'Missing graph_data payload.', 422);
        }
        $this->workflowRepo->saveGraph($id, $canonicalGraph, $canonicalGraph);

        return $this->jsonSuccess($this->psr17, ['message' => 'Workflow graph persisted successfully.', 'id' => $id]);
    }

    public function actionExecuteManual(ServerRequestInterface $req, int $id, PermissionContext $ctx): ResponseInterface
    {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $ctx, true, 'read');
        if ($err !== null || $workflow === null) {
            return $err ?? $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404);
        }
        $recordId = (int) (((new RequestValidationService())->extractSanitizedBody($req))['record_id'] ?? 0);
        $record = $this->recordAuthorizer->readAuthorizedTargetRecord($workflow->targetModule, $recordId, $ctx, true);
        if ($record === null) {
            return $this->jsonError($this->psr17, 'Permission denied for the target record.', 403);
        }
        $executed = $this->dagEngine->executeManualWorkflow($workflow, $recordId, $record, $ctx);

        return $this->jsonSuccess($this->psr17, [
            'message' => $executed ? 'Manual workflow execution completed.' : 'Workflow is not runnable.',
            'workflow_id' => $id, 'record_id' => $recordId, 'executed' => $executed,
        ]);
    }

    public function actionGetSummary(int $id, PermissionContext $context): ResponseInterface
    {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $context, false, 'read');
        if ($err !== null || $workflow === null) {
            return $err ?? $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404);
        }
        $summary = $this->summaryBuilder->buildSummary($workflow);
        if ($this->executionApi !== null) {
            $live = $this->executionApi->getControlService()->buildLiveStatus($workflow, $context);
            $summary['active_run'] = $live['active_run'];
            $summary['capabilities'] = $live['capabilities'];
        }

        return $this->jsonSuccess($this->psr17, $summary);
    }

    public function actionExport(ServerRequestInterface $req, int $id, PermissionContext $ctx): ResponseInterface
    {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $ctx, false, 'read');
        if ($err !== null || $workflow === null) {
            return $err ?? $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404);
        }

        return $this->renderExportPayload($workflow, $id, $req->getQueryParams());
    }

    /** @param array<string, mixed> $query */
    private function renderExportPayload(Workflow $workflow, int $id, array $query): ResponseInterface
    {
        $format = strtolower((string) ($query['format'] ?? 'json'));
        $download = !empty($query['download']);
        $safeSlug = preg_replace('/[^a-z0-9_-]+/i', '_', strtolower($workflow->name)) ?: ('workflow_' . $id);
        if ($format === 'xml') {
            $name = $download ? ($safeSlug . '.workflow.xml') : null;

            return $this->createRawDownloadResponse(
                $this->serializer->exportToXml($workflow), 'application/xml; charset=utf-8', $name
            );
        }
        if ($download) {
            return $this->createRawDownloadResponse(
                $this->serializer->exportToJson($workflow),
                'application/json; charset=utf-8',
                $safeSlug . '.workflow.json'
            );
        }

        return $this->applyExportSecurityHeaders(
            $this->jsonSuccess($this->psr17, $this->serializer->exportToArray($workflow))
        );
    }

    private function createRawDownloadResponse(string $body, string $mime, ?string $filename): ResponseInterface
    {
        if ($filename !== null) {
            return $this->applyExportSecurityHeaders(
                $this->fileDownloadService->sendContent($body, $filename, false, $mime)
            );
        }
        $res = $this->psr17->createResponse(200)->withHeader('Content-Type', $mime);
        $res->getBody()->write($body);

        return $this->applyExportSecurityHeaders($res);
    }

    private function applyExportSecurityHeaders(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Content-Security-Policy', self::EXPORT_CSP_HEADER)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('X-Frame-Options', 'DENY');
    }

    public function actionImport(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $payload = (new RequestValidationService())->extractSanitizedBody($request);
        $targetId = isset($payload['workflow_id']) && (int) $payload['workflow_id'] > 0
            ? (int) $payload['workflow_id'] : null;
        $denied = $this->recordAuthorizer->assertModuleAccess($context, true)
            ?? $this->recordAuthorizer->assertOverwriteAllowed($targetId, $context);
        if ($denied !== null) {
            return $denied;
        }
        $rawContent = (string) ($payload['content'] ?? '');
        $format = (string) ($payload['format'] ?? 'auto');
        if (trim($rawContent) === '' && isset($payload['spec']) && is_array($payload['spec'])) {
            $rawContent = (string) json_encode($payload['spec']);
            $format = 'json';
        }
        try {
            $normalized = $this->serializer->importFromString($rawContent, $format);
            $targetErr = $this->recordAuthorizer->normalizeAndAuthorizeDefinition($normalized, $context);
            if ($targetErr === null) {
                $normalized['actor_id'] = $context->actorUserId;
                $savedId = $this->workflowRepo->saveWorkflowDefinition($normalized, $targetId);
                $response = $this->jsonSuccess($this->psr17, [
                    'message' => 'Workflow package imported successfully.', 'workflow_id' => $savedId,
                    'name' => $normalized['name'], 'spec' => $normalized['spec'],
                ]);
            } else {
                $response = $targetErr;
            }
        } catch (InvalidArgumentException $e) {
            error_log('[WorkflowApiController] Import error: ' . $e->getMessage());
            $response = $this->jsonError($this->psr17, 'Invalid workflow package payload.', 422);
        }

        return $response;
    }

    public function actionSaveWizard(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $payload = (new RequestValidationService())->extractSanitizedBody($request);
        $targetId = isset($payload['workflow_id']) && (int) $payload['workflow_id'] > 0
            ? (int) $payload['workflow_id'] : null;
        $denied = $this->recordAuthorizer->assertModuleAccess($context, true)
            ?? $this->recordAuthorizer->assertOverwriteAllowed($targetId, $context);
        if ($denied !== null) {
            return $denied;
        }
        $normalized = $this->serializer->buildFromWizardPayload($payload);
        $targetErr = $this->recordAuthorizer->normalizeAndAuthorizeDefinition($normalized, $context);
        if ($targetErr !== null) {
            return $targetErr;
        }
        $normalized['actor_id'] = $context->actorUserId;
        $savedId = $this->workflowRepo->saveWorkflowDefinition($normalized, $targetId);

        return $this->jsonSuccess($this->psr17, [
            'message' => 'Synchronization workflow saved successfully.', 'workflow_id' => $savedId,
            'name' => $normalized['name'], 'redirect' => $this->resolveWorkflowRedirectUrl($savedId),
        ]);
    }

    public function actionSavePinData(ServerRequestInterface $req, int $id, PermissionContext $ctx): ResponseInterface
    {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $ctx, true, 'edit');
        $payload = (new RequestValidationService())->extractSanitizedBody($req);
        $nodeId = trim((string) ($payload['node_id'] ?? ''));
        if ($err !== null || $workflow === null || $nodeId === '') {
            return $err ?? $this->jsonError($this->psr17, 'Missing node_id for pinData.', 422);
        }
        $rawPin = is_array($payload['pin_data'] ?? null) ? $payload['pin_data'] : null;
        $pinData = WorkflowGraphDefinitionGuard::sanitizePinPayload($rawPin);
        $normalized = $this->serializer->updatePinData($workflow, $nodeId, $pinData);
        $pinErr = $this->recordAuthorizer->normalizeAndAuthorizeDefinition($normalized, $ctx);
        if ($pinErr !== null) {
            return $pinErr;
        }
        $normalized['actor_id'] = $ctx->actorUserId;
        $this->workflowRepo->saveWorkflowDefinition($normalized, $id);

        return $this->jsonSuccess($this->psr17, [
            'message' => $pinData !== null ? 'Node output pinned successfully.' : 'Node pin removed.',
            'workflow_id' => $id, 'node_id' => $nodeId, 'pin_data' => $normalized['spec']['pinData'] ?? [],
        ]);
    }

    public function actionListBlueprints(PermissionContext $context): ResponseInterface
    {
        return $this->recordAuthorizer->assertModuleAccess($context, false)
            ?? $this->jsonSuccess($this->psr17, ['blueprints' => WorkflowBlueprintCatalog::listAll()]);
    }

    public function actionApplyBlueprint(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $payload = (new RequestValidationService())->extractSanitizedBody($request);
        $blueprintKey = trim((string) ($payload['blueprint_key'] ?? ''));
        $targetId = isset($payload['workflow_id']) && (int) $payload['workflow_id'] > 0
            ? (int) $payload['workflow_id'] : null;
        $denied = $this->recordAuthorizer->assertModuleAccess($context, true)
            ?? $this->recordAuthorizer->assertOverwriteAllowed($targetId, $context);
        if ($denied !== null) {
            return $denied;
        }
        try {
            $normalized = $this->serializer->buildFromBlueprint($blueprintKey);
            $targetErr = $this->recordAuthorizer->normalizeAndAuthorizeDefinition($normalized, $context);
            if ($targetErr !== null) {
                $response = $targetErr;
            } else {
                $normalized['actor_id'] = $context->actorUserId;
                $savedId = $this->workflowRepo->saveWorkflowDefinition($normalized, $targetId);
                $response = $this->jsonSuccess($this->psr17, [
                    'message' => 'Workflow blueprint applied successfully.', 'blueprint_key' => $blueprintKey,
                    'workflow_id' => $savedId, 'name' => $normalized['name'], 'spec' => $normalized['spec'],
                    'redirect' => $this->resolveWorkflowRedirectUrl($savedId),
                ]);
            }
        } catch (InvalidArgumentException $e) {
            error_log('[WorkflowApiController] Apply blueprint error: ' . $e->getMessage());
            $response = $this->jsonError($this->psr17, 'Invalid workflow blueprint selection.', 422);
        }

        return $response;
    }

    public function actionGetMonitor(int $id, PermissionContext $context): ResponseInterface
    {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $context, false, 'read');
        if ($err !== null || $workflow === null) {
            return $err ?? $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404);
        }
        $rawRuns = $this->workflowRepo->findRecentRuns($id, 25);
        $runs = $this->recordAuthorizer->sanitizeMonitorRuns($workflow, $rawRuns, $context);

        return $this->jsonSuccess($this->psr17, [
            'workflow_id' => $id, 'name' => $workflow->name, 'total_runs' => $workflow->totalRuns,
            'last_run_at' => $workflow->lastRunAt, 'runs' => $runs,
        ]);
    }

    public function actionReplayRun(
        ServerRequestInterface $req, int $id, int $runId, PermissionContext $ctx
    ): ResponseInterface {
        [$workflow, $err] = $this->recordAuthorizer->requireWorkflow($id, $ctx, true, 'read');
        if ($err !== null || $workflow === null) {
            return $err ?? $this->jsonError($this->psr17, self::ERROR_WORKFLOW_NOT_FOUND, 404);
        }

        $body = (new RequestValidationService())->extractSanitizedBody($req);

        return $this->executeReplayPayload($workflow, $id, $runId, $body, $ctx);
    }

    /** @param array<string, mixed> $payload */
    private function executeReplayPayload(
        Workflow $workflow, int $id, int $runId, array $payload, PermissionContext $context
    ): ResponseInterface {
        [$historicalRun, $runRecordId, $err] = $this->resolveReplayRunAndRecordId($id, $runId, $payload);
        if ($err !== null) {
            return $err;
        }
        $targetRecord = $this->recordAuthorizer->readAuthorizedTargetRecord(
            $workflow->targetModule, $runRecordId, $context, true
        );
        if ($targetRecord === null) {
            return $this->jsonError($this->psr17, 'Permission denied for the target record.', 403);
        }
        $historicalRun ??= [
            'id' => null, 'record_id' => $runRecordId, 'context_snapshot' => ['input_data' => $targetRecord],
        ];

        return $this->jsonSuccess($this->psr17, [
            'message'     => 'Workflow execution replayed successfully.',
            'workflow_id' => $id,
            'replayed_id' => $runId,
            'trace'       => $this->dagEngine->replayWorkflowRun($workflow, $historicalRun, $context),
        ]);
    }

    private function resolveWorkflowRedirectUrl(int $workflowId): string
    {
        $pfx = (new TierPrefixResolver())->resolvePrefix();
        $tier = \App\Core\Tier\Domain\Model\AppTier::tryFromPrefix($pfx);
        $base = ($tier !== null && !$tier->isControlPlane()) ? ('/' . $tier->folderName()) : '/panel';

        return $base . '/automation/workflows/' . $workflowId;
    }

    /** @param array<string, mixed> $payload @return array{0: ?array<string, mixed>, 1: int, 2: ?ResponseInterface} */
    private function resolveReplayRunAndRecordId(int $id, int $runId, array $payload): array
    {
        $historicalRun = $runId > 0 ? $this->workflowRepo->findRunById($id, $runId) : null;
        if ($runId > 0 && $historicalRun === null) {
            return [null, 0, $this->jsonError($this->psr17, 'Workflow execution run not found.', 404)];
        }
        $reqRecordId = isset($payload['record_id']) ? (int) $payload['record_id'] : 0;
        $runRecordId = $historicalRun !== null && isset($historicalRun['record_id'])
            ? (int) $historicalRun['record_id'] : $reqRecordId;

        return $runRecordId <= 0
            ? [null, 0, $this->jsonError($this->psr17, 'A valid target record_id is required.', 422)]
            : [$historicalRun, $runRecordId, null];
    }
}
