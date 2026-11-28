<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\FieldVisibilityPolicyInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Domain\Repository\UserSavedFilterCreatorInterface;
use App\Core\Engine\Presentation\Api\Dto\SaveFilterFromColumnsRequestDto;
use App\Core\Engine\Presentation\Api\Support\FilterCustomizationGuard;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Persists active DataGrid column filters as a named reusable filter view across all 4 tiers.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class FilterSaveFromColumnsApiController
{
    use ApiResponseTrait;

    private FilterCustomizationGuard $accessGuard;
    private RequestValidationService $validationService;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepo,
        private UserSavedFilterCreatorInterface $filterCreator,
        private ResponseFactoryInterface $factory,
        private ?PermissionGuard $guard = null,
        private ?FieldVisibilityPolicyInterface $securityPolicy = null,
        ?RequestValidationService $validationService = null,
    ) {
        $psr17 = $this->factory instanceof Psr17Factory ? $this->factory : new Psr17Factory();
        $this->accessGuard = new FilterCustomizationGuard($this->metadataRepo, $psr17, $this->guard);
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    public function actionCreate(
        ServerRequestInterface $request,
        string $moduleName,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->accessGuard->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated() || $ctx->actorUserId <= 0) {
            return $this->jsonError($this->factory, 'Authentication required.', 401);
        }

        try {
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $ctx);
            $valResult = $this->validationService->validateRequest($request, SaveFilterFromColumnsRequestDto::class);
            $dto = $valResult->getDto();

            return ($valResult->isValid() && $dto instanceof SaveFilterFromColumnsRequestDto)
                ? $this->persistAuthorizedFilter($module, $dto, $ctx)
                : $this->jsonError(
                    $this->factory,
                    $valResult->getFirstError() ?? 'Invalid filter payload.',
                    422
                );
        } catch (Exception $e) {
            return $this->handleApiException($this->factory, $e);
        }
    }

    private function persistAuthorizedFilter(
        ModuleMetadata $module,
        SaveFilterFromColumnsRequestDto $dto,
        PermissionContext $ctx,
    ): ResponseInterface {
        $allFields = $this->metadataRepo->findFields($module->id);
        $permittedFields = $this->securityPolicy !== null
            ? $this->securityPolicy->filterVisibleFieldsByProfile($module->name, $allFields, $ctx)
            : $allFields;

        $conditions = $this->buildConditionsFromColumns($dto->columnFilters ?? [], $permittedFields);
        if ($conditions === []) {
            return $this->jsonError($this->factory, 'At least one active column filter is required.', 422);
        }

        $visibleFields = $this->resolveVisibleFields($module, $dto->sourceFilterId, $permittedFields, $ctx);
        $canSharePublic = $this->guard !== null && (
            $this->guard->canView($ctx, 'system_filters', 'system_filters')
            || $this->guard->canAction($ctx, 'manage_grid_tabs', $module->name)
        );
        $scope = ($dto->isShared && $canSharePublic) ? 'public' : 'private';

        $newId = $this->filterCreator->createSavedFilter($module->id, $dto->label, $visibleFields, $conditions, [
            'actor_user_id' => $ctx->actorUserId,
            'scope'         => $scope,
            'sort_by'       => $dto->sortBy ?? 'id',
            'sort_order'    => $dto->sortOrder ?? 'DESC',
        ]);
        $this->accessGuard->invalidateFilterMetadata($module->id, $newId, $ctx->actorUserId);

        return $this->jsonSuccess($this->factory, [
            'id'     => $newId,
            'label'  => $dto->label,
            'scope'  => $scope,
            'module' => $module->name,
        ], 201);
    }

    /**
     * @param array<string, mixed>      $rawColumns
     * @param array<int, FieldMetadata> $permittedFields
     * @return list<array<string, string>>
     */
    private function buildConditionsFromColumns(array $rawColumns, array $permittedFields): array
    {
        $fieldMap = [];
        foreach ($permittedFields as $field) {
            if ($field->isFilterable || $field->isVisibleInList()) {
                $fieldMap[$field->fieldKey] = $field;
            }
        }

        $conditions = [];
        foreach ($rawColumns as $key => $rawVal) {
            if (!is_string($key) || str_starts_with($key, '_') || !isset($fieldMap[$key])) {
                continue;
            }
            if (!is_string($rawVal) && !is_numeric($rawVal)) {
                continue;
            }
            $val = trim((string) $rawVal);
            if ($val === '') {
                continue;
            }
            $conditions[] = $this->mapColumnValueToCondition($key, $val, $fieldMap[$key]);
        }

        return $conditions;
    }

    /** @return array<string, string> */
    private function mapColumnValueToCondition(string $fieldKey, string $val, FieldMetadata $field): array
    {
        if (str_starts_with($val, '@')) {
            return ['field' => $fieldKey, 'operator' => 'eq', 'value' => $val];
        }
        if (str_contains($val, ',')) {
            return ['field' => $fieldKey, 'operator' => 'in', 'value' => $val];
        }
        $isExactField = $field->isNumeric()
            || $field->picklistId !== null
            || $field->hasRelation()
            || in_array($field->uitypeName, [
                '5001', '6001', '6010', '7001', '7004', '8001',
                'boolean_toggle', 'single_select', 'record_status', 'badge_status',
            ], true);

        return [
            'field'    => $fieldKey,
            'operator' => $isExactField ? 'eq' : 'contains',
            'value'    => $val,
        ];
    }

    /**
     * @param array<int, FieldMetadata> $permittedFields
     * @return list<string>
     */
    private function resolveVisibleFields(
        ModuleMetadata $module,
        ?int $sourceFilterId,
        array $permittedFields,
        PermissionContext $ctx,
    ): array {
        $permittedKeys = [];
        foreach ($permittedFields as $f) {
            if ($f->isVisibleInList()) {
                $permittedKeys[$f->fieldKey] = true;
            }
        }

        if ($sourceFilterId !== null && $sourceFilterId > 0) {
            try {
                $baseFilter = $this->metadataRepo->findFilter($module->id, $sourceFilterId, $ctx->actorUserId);
                $inherited = array_values(array_filter(
                    $baseFilter->visibleFields,
                    static fn(string $k): bool => isset($permittedKeys[$k])
                ));
                if ($inherited !== []) {
                    return $inherited;
                }
            } catch (Exception $e) {
                error_log('[FilterSaveFromColumns] Base filter fallback: ' . $e->getMessage());
            }
        }

        $defaults = array_slice(array_keys($permittedKeys), 0, 8);

        return $defaults !== [] ? $defaults : ['id'];
    }
}
