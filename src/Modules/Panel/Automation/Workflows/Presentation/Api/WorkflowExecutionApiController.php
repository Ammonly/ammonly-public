<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\Automation\Workflows\Application\DTO\AbortWorkflowRequestDto;
use App\Modules\Panel\Automation\Workflows\Application\DTO\RunWorkflowRequestDto;
use App\Modules\Panel\Automation\Workflows\Application\DTO\UpdateWorkflowModeRequestDto;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowExecutionControlService;
use App\Modules\Panel\Automation\Workflows\Application\Service\WorkflowManagementApplicationService;
use App\Modules\Panel\Automation\Workflows\Domain\Model\Workflow;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionMode;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for Workflow Execution Mode (`disabled`, `manual`, `automatic`),
 * Live Heartbeat Status, On-Demand Execution (`run`), and Cooperative/Forced Cancellation (`abort`).
 *
 * @package App\Modules\Panel\Automation\Workflows\Presentation\Api
 */
final readonly class WorkflowExecutionApiController
{
    use ApiResponseTrait;

    private const string WORKFLOWS_MODULE = 'workflows';
    private const string ERROR_NOT_FOUND = 'Workflow not found.';

    private WorkflowManagementApplicationService $workflowService;
    private RequestValidationService $validator;

    public function __construct(
        object $workflowRepo,
        private WorkflowExecutionControlService $controlService,
        private ModuleAccessAuthorizer $authorizer,
        private Psr17Factory $psr17,
        ?RequestValidationService $validator = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
        $this->workflowService = WorkflowManagementApplicationService::fromSource($workflowRepo);
        $this->validator = $validator ?? new RequestValidationService();
    }

    public function getControlService(): WorkflowExecutionControlService
    {
        return $this->controlService;
    }

    public function actionGetStatus(int $id, PermissionContext $context): ResponseInterface
    {
        $denied = $this->assertModuleReadable($context);
        if ($denied !== null) {
            return $denied;
        }
        $workflow = $this->workflowService->findWorkflowById($id);
        if ($workflow === null) {
            return $this->jsonError($this->psr17, self::ERROR_NOT_FOUND, 404);
        }

        return $this->canReadWorkflowRecord($workflow, $context)
            ? $this->jsonSuccess($this->psr17, $this->controlService->buildLiveStatus($workflow, $context))
            : $this->jsonError($this->psr17, 'Access denied to workflow record.', 403);
    }

    public function actionUpdateMode(
        ServerRequestInterface $request,
        int $id,
        PermissionContext $context,
    ): ResponseInterface {
        $denied = $this->assertModuleReadable($context);
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validator->validateRequest($request, UpdateWorkflowModeRequestDto::class);
        if (!$validation->isValid || !$validation->dto instanceof UpdateWorkflowModeRequestDto) {
            return $this->jsonValidationFailed($validation->errors);
        }

        return $this->executeProtectedAction(function () use ($id, $validation, $context): ResponseInterface {
            $mode = WorkflowExecutionMode::from($validation->dto->executionMode);
            $result = $this->controlService->updateMode($id, $mode, $context);

            return $this->jsonSuccess($this->psr17, array_merge(
                ['message' => 'Workflow execution mode updated.'],
                $result
            ));
        }, 'Insufficient permissions to change workflow execution mode.');
    }

    public function actionRunNow(
        ServerRequestInterface $request,
        int $id,
        PermissionContext $context,
    ): ResponseInterface {
        $denied = $this->assertModuleReadable($context);
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validator->validateRequest($request, RunWorkflowRequestDto::class);
        if (!$validation->isValid || !$validation->dto instanceof RunWorkflowRequestDto) {
            return $this->jsonValidationFailed($validation->errors);
        }

        return $this->executeProtectedAction(function () use ($id, $validation, $context): ResponseInterface {
            $result = $this->controlService->runNow($id, $validation->dto, $context);
            $msg = $result['status'] === 'aborted'
                ? 'Workflow execution was aborted.'
                : 'Workflow executed successfully.';

            return $this->jsonSuccess($this->psr17, array_merge(['message' => $msg], $result));
        }, 'Insufficient permissions to execute this workflow.');
    }

    public function actionAbortRun(
        ServerRequestInterface $request,
        int $id,
        PermissionContext $context,
    ): ResponseInterface {
        $denied = $this->assertModuleReadable($context);
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validator->validateRequest($request, AbortWorkflowRequestDto::class);
        $dto = $validation->dto instanceof AbortWorkflowRequestDto
            ? $validation->dto
            : new AbortWorkflowRequestDto(false);

        return $this->executeProtectedAction(function () use ($id, $dto, $context): ResponseInterface {
            $result = $this->controlService->abortRun($id, $dto, $context);
            $msg = $result['aborted']
                ? 'Workflow abort signal dispatched.'
                : 'No active workflow execution found.';

            return $this->jsonSuccess($this->psr17, array_merge(['message' => $msg], $result));
        }, 'Insufficient permissions to abort this workflow.');
    }

    private function assertModuleReadable(PermissionContext $context): ?ResponseInterface
    {
        return $this->authorizer->isAllowed(self::WORKFLOWS_MODULE, $context, false)
            ? null
            : $this->jsonError($this->psr17, 'Permission denied for workflows module.', 403);
    }

    private function canReadWorkflowRecord(Workflow $workflow, PermissionContext $context): bool
    {
        if ($this->permissionGuard === null || $workflow->specialAccess !== 1) {
            return false;
        }
        $subject = [
            'module'         => self::WORKFLOWS_MODULE,
            'module_name'    => self::WORKFLOWS_MODULE,
            'id'             => $workflow->id,
            'owner'          => $workflow->owner,
            'created_by'     => $workflow->createdBy,
            'special_access' => $workflow->specialAccess,
        ];

        return $this->permissionGuard->canRecord($context, $subject, 'read');
    }

    /**
     * @param callable(): ResponseInterface $operation
     */
    private function executeProtectedAction(callable $operation, string $forbiddenMsg): ResponseInterface
    {
        try {
            return $operation();
        } catch (PermissionDeniedException) {
            return $this->jsonError($this->psr17, $forbiddenMsg, 403);
        } catch (Exception $e) {
            return $this->mapRuntimeFailure($e);
        }
    }

    private function mapRuntimeFailure(Exception $e): ResponseInterface
    {
        error_log('[WorkflowExecutionApiController] Execution failure: ' . $e->getMessage());
        if ($e instanceof InvalidArgumentException) {
            return $this->jsonError($this->psr17, self::ERROR_NOT_FOUND, 404);
        }
        if ($e instanceof LogicException) {
            return $this->jsonError($this->psr17, 'Workflow execution conflict or invalid state.', 409);
        }

        return $this->jsonError($this->psr17, 'Workflow execution failed.', 500);
    }

    /**
     * @param array<string, list<string>> $errors
     */
    private function jsonValidationFailed(array $errors): ResponseInterface
    {
        $first = 'Request validation failed.';
        foreach ($errors as $fieldErrors) {
            if ($fieldErrors !== []) {
                $first = $fieldErrors[0];
                break;
            }
        }

        return $this->jsonError($this->psr17, $first, 422);
    }
}
