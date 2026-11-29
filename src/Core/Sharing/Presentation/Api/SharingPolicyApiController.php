<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sharing\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sharing\Application\Dto\BulkUpdateSharingPolicyDto;
use App\Core\Sharing\Application\Dto\UpdateSharingPolicyDto;
use App\Core\Sharing\Application\Service\SharingFieldPolicyService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller serving `/api/v1/security/sharing-policies` for the Sharing (`#245`) panel.
 *
 * @package App\Core\Sharing\Presentation\Api
 */
final readonly class SharingPolicyApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTHORIZED = 'Authentication is required.';
    private const string ERR_FORBIDDEN_MANAGE = 'Insufficient permissions to modify sharing policies.';
    private const string ERR_CROSS_TIER = 'Cross-tier sharing policy access is forbidden.';

    private ResponseFactoryInterface $factory;
    private RequestValidationService $validator;

    public function __construct(
        private SharingFieldPolicyService $service,
        ?RequestValidationService $validator = null,
        private ?PermissionGuard $permissionGuard = null,
        ?ResponseFactoryInterface $factory = null,
    ) {
        $this->validator = $validator ?? new RequestValidationService();
        $this->factory = $factory ?? new Psr17Factory();
    }

    public function matrix(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $denied = $this->authorizeAccess($context, false);
        if ($denied !== null) {
            return $denied;
        }

        $params = $request->getQueryParams();
        $rawTier = isset($params['tier']) && is_scalar($params['tier']) ? (string) $params['tier'] : null;
        $tierParam = $this->resolveAuthorizedTierOrError($rawTier, $context);
        if ($tierParam instanceof ResponseInterface) {
            return $tierParam;
        }

        return $this->jsonSuccess($this->factory, $this->service->getMatrixForTier($tierParam));
    }

    public function update(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $denied = $this->authorizeAccess($context, true);
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, UpdateSharingPolicyDto::class);
        if (!$validation->isValid || !$validation->dto instanceof UpdateSharingPolicyDto) {
            return $this->jsonValidationFailed($validation->errors);
        }

        $tierCheck = $this->resolveAuthorizedTierOrError($validation->dto->tier, $context);

        return $tierCheck instanceof ResponseInterface
            ? $tierCheck
            : $this->jsonSuccess(
                $this->factory,
                $this->service->updateModuleField($validation->dto, $context->getAuditActorUserId())->toArray()
            );
    }

    public function bulkUpdate(ServerRequestInterface $request, PermissionContext $context): ResponseInterface
    {
        $denied = $this->authorizeAccess($context, true);
        if ($denied !== null) {
            return $denied;
        }

        $validation = $this->validator->validateRequest($request, BulkUpdateSharingPolicyDto::class);
        if (!$validation->isValid || !$validation->dto instanceof BulkUpdateSharingPolicyDto) {
            return $this->jsonValidationFailed($validation->errors);
        }

        $tierCheck = $this->resolveAuthorizedTierOrError($validation->dto->tier, $context);

        return $tierCheck instanceof ResponseInterface
            ? $tierCheck
            : $this->jsonSuccess($this->factory, [
                'tier'          => $this->service->resolveTier($validation->dto->tier)->value,
                'field'         => $validation->dto->field,
                'enabled'       => $validation->dto->isEnabled(),
                'updated_count' => $this->service->bulkUpdateColumn($validation->dto, $context->getAuditActorUserId()),
            ]);
    }

    private function authorizeAccess(PermissionContext $context, bool $requireManage): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->jsonErrorEnvelope(401, 'UNAUTHORIZED', self::ERR_UNAUTHORIZED);
        }
        $allowed = $requireManage ? $this->canManageMatrix($context) : $this->canAccessMatrix($context);
        if (!$allowed) {
            $msg = $requireManage
                ? self::ERR_FORBIDDEN_MANAGE
                : 'Insufficient permissions to inspect sharing policies.';

            return $this->jsonErrorEnvelope(403, 'FORBIDDEN', $msg);
        }

        return null;
    }

    private function resolveAuthorizedTierOrError(
        ?string $rawTier,
        PermissionContext $context
    ): string|ResponseInterface {
        $normalized = null;
        if ($rawTier !== null) {
            $trimmed = trim($rawTier);
            if ($trimmed !== '') {
                $digitTier = ctype_digit($trimmed) ? AppTier::tryFromTierId((int) $trimmed) : null;
                $normalized = $digitTier !== null ? $digitTier->value : $trimmed;
            }
        }

        try {
            $safeLevel = CrossTierBoundaryGuard::assertAndResolveLevel($normalized, $context);
        } catch (PermissionDeniedException) {
            return $this->jsonErrorEnvelope(403, 'FORBIDDEN', self::ERR_CROSS_TIER);
        }

        return $safeLevel ?? AppTier::panel()->value;
    }

    private function canAccessMatrix(PermissionContext $context): bool
    {
        if ($this->permissionGuard === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->permissionGuard->canView($context, 'system_sharing')
            || $this->permissionGuard->canView($context, 'matrix', 'access');
    }

    private function canManageMatrix(PermissionContext $context): bool
    {
        if ($this->permissionGuard === null || !$context->isAuthenticated()) {
            return false;
        }

        return $this->permissionGuard->canAction($context, 'sharing.manage', 'system_sharing')
            || $this->permissionGuard->canAction($context, 'edit', 'system_sharing');
    }

    private function jsonErrorEnvelope(int $status, string $code, string $message): ResponseInterface
    {
        return $this->buildJsonResponse($this->factory, [
            'success' => false,
            'error'   => ['code' => $code, 'message' => $message],
        ], $status);
    }

    /** @param array<string, array<int, string>> $errors */
    private function jsonValidationFailed(array $errors): ResponseInterface
    {
        $details = [];
        foreach ($errors as $field => $messages) {
            foreach ($messages as $msg) {
                $details[] = ['field' => $field, 'message' => $msg];
            }
        }

        return $this->buildJsonResponse($this->factory, [
            'success' => false,
            'error'   => [
                'code'    => 'VALIDATION_FAILED',
                'message' => 'Request validation failed.',
                'details' => $details,
            ],
        ], 422);
    }
}
