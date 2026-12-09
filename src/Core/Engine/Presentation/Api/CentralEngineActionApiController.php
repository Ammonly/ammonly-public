<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Presentation\Controller\AbstractTierApiController;
use App\Core\Engine\Application\Dto\EngineActionRequestDto;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Contract\DomainActionHandlerInterface;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Universal REST API Controller for Single-Record & Bulk Actions (`core_action_records`).
 *
 * Dispatches:
 * - `POST /api/v1/engine/{module}/{id}/actions/{action}`
 * - `POST /api/v1/engine/{module}/bulk-actions/{action}`
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class CentralEngineActionApiController extends AbstractTierApiController
{
    /** @var list<DomainActionHandlerInterface> */
    private array $handlers;

    /**
     * @param list<DomainActionHandlerInterface> $handlers
     */
    public function __construct(
        ResponseFactoryInterface $responseFactory,
        ?PermissionGuard $permissionGuard = null,
        array $handlers = [],
    ) {
        parent::__construct($responseFactory, $permissionGuard);
        $this->handlers = array_values($handlers);
    }

    public function executeSingleAction(
        ServerRequestInterface $request,
        string $moduleName,
        int $recordId,
        string $actionName,
        PermissionContext $context,
    ): ResponseInterface {
        if ($recordId <= 0) {
            return $this->jsonError($this->responseFactory, 'Positive record ID is required.', 422);
        }

        return $this->dispatchToMatchingHandler(
            $request,
            $moduleName,
            $actionName,
            'single',
            [$recordId],
            $context
        );
    }

    public function executeBulkAction(
        ServerRequestInterface $request,
        string $moduleName,
        string $actionName,
        PermissionContext $context,
    ): ResponseInterface {
        $val = $this->validateDto($request, EngineActionRequestDto::class);
        if (!$val->isValid() || !($val->dto instanceof EngineActionRequestDto)) {
            return $this->jsonValidation(
                $this->responseFactory,
                $val->getErrors() ?: ['ids' => ['Invalid action request payload.']]
            );
        }
        $ids = $val->dto->positiveIds();
        if ($ids === []) {
            return $this->jsonError($this->responseFactory, 'Non-empty "ids" array is required for bulk action.', 422);
        }

        return $this->dispatchToMatchingHandler(
            $request,
            $moduleName,
            $actionName,
            'bulk',
            $ids,
            $context
        );
    }

    /** @param list<int> $recordIds */
    private function dispatchToMatchingHandler(
        ServerRequestInterface $request,
        string $moduleName,
        string $actionName,
        string $targetType,
        array $recordIds,
        PermissionContext $context,
    ): ResponseInterface {
        $denied = $this->authorizeActionDispatch($request, $context, $moduleName, $actionName);
        if ($denied !== null) {
            return $denied;
        }
        $handler = $this->findHandler($moduleName, $actionName, $targetType);
        if ($handler === null) {
            return $this->jsonError(
                $this->responseFactory,
                sprintf('No registered handler found for action [%s] on [%s].', $actionName, $moduleName),
                404
            );
        }

        return $this->invokeHandlerSafely($handler, $moduleName, $actionName, $recordIds, $request, $context);
    }

    private function authorizeActionDispatch(
        ServerRequestInterface $request,
        PermissionContext $context,
        string $moduleName,
        string $actionName
    ): ?ResponseInterface {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->responseFactory, 'Authentication required.', 401);
        }
        $denied = null;
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($moduleName, $context);
            $denied = $this->guardView($context, $moduleName)
                ?? $this->guardAction($context, $actionName, $moduleName);
            if ($denied === null) {
                $this->permissionGuard?->assertActionMfaStepUp($context, $actionName, $moduleName);
            }
        } catch (MfaStepUpRequiredException $e) {
            $denied = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (PermissionDeniedException $e) {
            error_log('[CentralEngineActionApiController] Tier boundary denied: ' . $e->getMessage());
            $denied = $this->jsonError($this->responseFactory, 'Forbidden.', 403);
        }

        return $denied;
    }

    /** @param list<int> $recordIds */
    private function invokeHandlerSafely(
        DomainActionHandlerInterface $handler,
        string $moduleName,
        string $actionName,
        array $recordIds,
        ServerRequestInterface $request,
        PermissionContext $context,
    ): ResponseInterface {
        $val = $this->validateDto($request, EngineActionRequestDto::class);
        if (!$val->isValid() || !($val->dto instanceof EngineActionRequestDto)) {
            return $this->jsonValidation(
                $this->responseFactory,
                $val->getErrors() ?: ['payload' => ['Invalid action payload.']]
            );
        }
        $payload = $val->dto->toActionPayload();
        try {
            $result = $handler->execute($moduleName, $actionName, $recordIds, $payload, $context);
            $response = $this->jsonSuccess($this->responseFactory, $result);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->responseFactory, $e, $request);
        } catch (PermissionDeniedException $e) {
            error_log('[CentralEngineActionApiController] Handler denied: ' . $e->getMessage());
            $response = $this->jsonError($this->responseFactory, 'Forbidden.', 403);
        }

        return $response;
    }

    private function findHandler(
        string $moduleName,
        string $actionName,
        string $targetType,
    ): ?DomainActionHandlerInterface {
        foreach ($this->handlers as $handler) {
            if ($handler->supports($moduleName, $actionName, $targetType)) {
                return $handler;
            }
        }

        return null;
    }
}
