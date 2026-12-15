<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\{FieldVisibilityPolicyInterface, PermissionGuard};
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext};
use App\Core\Engine\Domain\Repository\{FilterUserColumnsRepositoryInterface, MetadataRepositoryInterface};
use App\Core\Engine\Presentation\Api\Dto\SaveFilterColumnsRequestDto;
use App\Core\Engine\Presentation\Api\Support\FilterCustomizationGuard;
use App\Core\Grid\AlphabetFilterProvider;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;

/** Controller for managing per-user DataGrid custom columns and Customize Modal. */
final readonly class FilterColumnsApiController
{
    use ApiResponseTrait;

    private FilterCustomizationGuard $accessGuard;
    private FilterCardConfigApiController $cardController;
    private AlphabetFilterProvider $alphabetProvider;
    private RequestValidationService $validationService;

    public function __construct(
        private MetadataRepositoryInterface $metadataRepo,
        private FilterUserColumnsRepositoryInterface $userColumnsRepo,
        private Psr17Factory $psr17,
        private TwigEnvironment $twig,
        ?PermissionGuard $guard = null,
        private ?FieldVisibilityPolicyInterface $securityPolicy = null,
        ?AlphabetFilterProvider $alphabetProvider = null,
        ?RequestValidationService $validationService = null,
        ?FilterCardConfigApiController $cardController = null,
    ) {
        $this->accessGuard = new FilterCustomizationGuard($this->metadataRepo, $this->psr17, $guard);
        $this->alphabetProvider = $alphabetProvider ?? new AlphabetFilterProvider();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->cardController = $cardController ?? new FilterCardConfigApiController(
            $this->metadataRepo,
            $this->userColumnsRepo,
            $this->psr17,
            $this->twig,
            $guard,
            $this->securityPolicy,
            $this->alphabetProvider,
            $this->validationService
        );
    }

    public function getCardConfigController(): FilterCardConfigApiController
    {
        return $this->cardController;
    }

    /** Renders the Customize Columns modal HTML for the given module and filter. */
    public function actionModal(
        ServerRequestInterface $request, string $moduleName, int $filterId, ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->accessGuard->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, 'Authentication required.', 401);
        }
        try {
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $ctx);
            $resolvedId = $this->accessGuard->resolveTargetFilterId($module, $filterId, $ctx);
            $allFields = $this->metadataRepo->findFields($module->id);
            $permittedFields = $this->securityPolicy !== null
                ? $this->securityPolicy->filterVisibleFieldsByProfile($moduleName, $allFields, $ctx) : $allFields;
            $filter = $this->metadataRepo->findFilter(
                $module->id,
                $resolvedId > 0 ? $resolvedId : null,
                $ctx->actorUserId
            );
            $activeLetter = $this->alphabetProvider->resolveActiveLetterField($filter, $permittedFields);
            $html = $this->twig->render('engine/partials/modal_customize_columns.twig', [
                'module' => $module, 'filter' => $filter,
                'modal_fields' => $this->buildOrderedModalFields($permittedFields, $filter->visibleFields),
                'active_letter_field' => $activeLetter !== null
                    ? $activeLetter->fieldKey : AlphabetFilterProvider::DISABLED_SENTINEL,
                'has_custom' => $this->userColumnsRepo->hasUserColumns($filter->id, $ctx->actorUserId),
                'current_user' => $ctx->actorUserId, 'request_params' => $request->getQueryParams(),
            ]);
            $response = $this->psr17->createResponse(200);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    /**
     * @param array<int, FieldMetadata> $permittedFields
     * @param array<int, string>        $activeColumnKeys
     * @return list<array<string, mixed>>
     */
    private function buildOrderedModalFields(array $permittedFields, array $activeColumnKeys): array
    {
        $fieldMap = [];
        foreach ($permittedFields as $f) {
            if ($f->isVisibleInList()) {
                $fieldMap[$f->fieldKey] = $f;
            }
        }
        $ordered = [];
        $usedKeys = [];
        foreach ($activeColumnKeys as $key) {
            if (isset($fieldMap[$key])) {
                $ordered[] = [
                    'field' => $fieldMap[$key], 'is_checked' => true,
                    'is_letter_eligible' => $this->alphabetProvider->isFieldEligible($fieldMap[$key]),
                ];
                $usedKeys[$key] = true;
            }
        }
        foreach ($fieldMap as $key => $field) {
            if (!isset($usedKeys[$key])) {
                $ordered[] = [
                    'field' => $field, 'is_checked' => false,
                    'is_letter_eligible' => $this->alphabetProvider->isFieldEligible($field),
                ];
            }
        }

        return $ordered;
    }

    /** Persists customized visible columns and their order for the active user. */
    public function actionSave(
        ServerRequestInterface $request, string $moduleName, int $filterId, ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->accessGuard->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, 'Authentication required.', 401);
        }
        try {
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $ctx);
            $resolvedId = $this->accessGuard->resolveTargetFilterId($module, $filterId, $ctx);
            $err = $this->accessGuard->assertFilterAccessibleForModule($module, $resolvedId, $ctx);
            $parsedOrError = $err ?? $this->parseAndValidatePayload($request, $module, $moduleName, $ctx);

            return $parsedOrError instanceof ResponseInterface
                ? $parsedOrError
                : $this->persistValidatedPayload($module, $resolvedId, $ctx, $parsedOrError);
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    /** @param array<string, mixed> $parsed */
    private function persistValidatedPayload(
        ModuleMetadata $module, int $filterId, PermissionContext $ctx, array $parsed
    ): ResponseInterface {
        if (($parsed['state_only'] ?? false) === true) {
            /** @var array<string, mixed> $statePayload */
            $statePayload = $parsed['state'];
            $this->userColumnsRepo->saveUserFilterState($filterId, $ctx->actorUserId, $statePayload);
            $this->accessGuard->invalidateFilterMetadata($module->id, $filterId, $ctx->actorUserId);

            return $this->jsonSuccess($this->psr17, [
                'filter_id' => $filterId, 'state' => $statePayload, 'saved' => true,
            ]);
        }
        $columns = $parsed['columns'];
        $letterField = $parsed['letter_field'];
        if ($letterField !== null) {
            $this->userColumnsRepo->saveUserColumns($filterId, $ctx->actorUserId, $columns, $letterField);
        } else {
            $this->userColumnsRepo->saveUserColumns($filterId, $ctx->actorUserId, $columns);
        }
        $this->accessGuard->invalidateFilterMetadata($module->id, $filterId, $ctx->actorUserId);

        return $this->jsonSuccess($this->psr17, [
            'filter_id' => $filterId, 'columns' => $columns, 'letter_field' => $letterField, 'saved' => true,
        ]);
    }

    /** @return array<string, mixed>|ResponseInterface */
    private function parseAndValidatePayload(
        ServerRequestInterface $request, ModuleMetadata $module, string $moduleName, PermissionContext $context
    ): array|ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, SaveFilterColumnsRequestDto::class);
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !($dto instanceof SaveFilterColumnsRequestDto)) {
            return $this->jsonError(
                $this->psr17, $valResult->getFirstError() ?? 'Invalid filter columns payload.', 422
            );
        }
        $allFields = $this->metadataRepo->findFields($module->id);
        $permittedFields = $this->securityPolicy !== null
            ? $this->securityPolicy->filterVisibleFieldsByProfile($moduleName, $allFields, $context)
            : $allFields;
        if ($dto->columns === null) {
            $state = $dto->hasStateKeys()
                ? $this->extractValidatedState($dto->toStateInputArray(), $permittedFields)
                : null;

            return $state !== null
                ? ['state_only' => true, 'state' => $state]
                : $this->jsonError($this->psr17, 'Invalid request payload. Expected "columns" array.', 400);
        }

        return $this->validateColumnsSelection($dto->columns, $dto->letterField, $permittedFields);
    }

    /**
     * @param list<mixed>               $rawColumns
     * @param array<int, FieldMetadata> $permittedFields
     * @return array<string, mixed>|ResponseInterface
     */
    private function validateColumnsSelection(
        array $rawColumns, ?string $letterField, array $permittedFields
    ): array|ResponseInterface {
        [$validFieldKeys, $eligibleLetterKeys] = $this->collectColumnMaps($permittedFields);
        $sanitizedColumns = [];
        foreach ($rawColumns as $col) {
            if (is_string($col) && isset($validFieldKeys[$col])) {
                $sanitizedColumns[] = $col;
            }
        }
        if ($sanitizedColumns === []) {
            return $this->jsonError($this->psr17, 'At least one visible column must be selected.', 422);
        }

        return [
            'columns'      => array_values(array_unique($sanitizedColumns)),
            'letter_field' => $this->resolveValidatedLetterField($letterField, $eligibleLetterKeys),
        ];
    }

    /**
     * @param array<int, FieldMetadata> $permittedFields
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function collectColumnMaps(array $permittedFields): array
    {
        $validFieldKeys = [];
        $eligibleLetterKeys = [];
        foreach ($permittedFields as $f) {
            if ($f->isVisibleInList()) {
                $validFieldKeys[$f->fieldKey] = true;
                if ($this->alphabetProvider->isFieldEligible($f)) {
                    $eligibleLetterKeys[$f->fieldKey] = true;
                }
            }
        }

        return [$validFieldKeys, $eligibleLetterKeys];
    }

    /** @param array<string, bool> $eligibleLetterKeys */
    private function resolveValidatedLetterField(?string $rawLetter, array $eligibleLetterKeys): ?string
    {
        if ($rawLetter === null) {
            return null;
        }
        $candidate = trim($rawLetter);

        return ($candidate === AlphabetFilterProvider::DISABLED_SENTINEL || isset($eligibleLetterKeys[$candidate]))
            ? $candidate : null;
    }

    /**
     * @param array<string, mixed>      $data
     * @param array<int, FieldMetadata> $permittedFields
     * @return array<string, mixed>
     */
    private function extractValidatedState(array $data, array $permittedFields): array
    {
        [$sortableKeys, $filterableKeys] = $this->buildFieldCapabilityMaps($permittedFields);
        $state = [];
        $this->applyScalarStateOverrides($state, $data, $sortableKeys);
        if (isset($data['filters']) && is_array($data['filters'])) {
            $state['filters'] = $this->sanitizeStateFilters($data['filters'], $filterableKeys);
        }
        if (array_key_exists('record_status', $data)) {
            $state['record_status'] = is_numeric($data['record_status']) ? (int) $data['record_status'] : null;
        }

        return $state;
    }

    /**
     * @param array<int, FieldMetadata> $permittedFields
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function buildFieldCapabilityMaps(array $permittedFields): array
    {
        $sortableKeys = ['id' => true, 'created_at' => true, 'updated_at' => true];
        $filterableKeys = ['_letter' => true, '_letter_field' => true];
        foreach ($permittedFields as $f) {
            if ($f->isSortable) {
                $sortableKeys[$f->fieldKey] = true;
            }
            if ($f->isFilterable || $f->isVisibleInList()) {
                $filterableKeys[$f->fieldKey] = true;
            }
        }

        return [$sortableKeys, $filterableKeys];
    }

    /** @param array<string, mixed> $state @param array<string, mixed> $data @param array<string, bool> $sortableKeys */
    private function applyScalarStateOverrides(array &$state, array $data, array $sortableKeys): void
    {
        $sortCandidate = is_string($data['sort_by'] ?? null) ? trim($data['sort_by']) : '';
        if ($sortCandidate !== '' && isset($sortableKeys[$sortCandidate])) {
            $state['sort_by'] = $sortCandidate;
        }
        $dir = is_string($data['sort_order'] ?? null) ? strtoupper(trim($data['sort_order'])) : '';
        if (in_array($dir, ['ASC', 'DESC'], true)) {
            $state['sort_order'] = $dir;
        }
        $limit = is_numeric($data['per_page'] ?? null) ? (int) $data['per_page'] : 0;
        if ($limit >= 1 && $limit <= 500) {
            $state['per_page'] = $limit;
        }
    }

    /**
     * @param array<mixed, mixed> $rawFilters
     * @param array<string, bool> $filterableKeys
     * @return array<string, string>
     */
    private function sanitizeStateFilters(array $rawFilters, array $filterableKeys): array
    {
        $cleanFilters = [];
        foreach ($rawFilters as $k => $v) {
            if (is_string($k) && isset($filterableKeys[$k]) && (is_string($v) || is_numeric($v))) {
                $val = trim((string) $v);
                if ($val !== '') {
                    $cleanFilters[$k] = $val;
                }
            }
        }

        return $cleanFilters;
    }

    /** Resets customized columns to filter defaults for the active user. */
    public function actionReset(
        ServerRequestInterface $request, string $moduleName, int $filterId, ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->accessGuard->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, 'Unauthenticated request.', 401);
        }
        try {
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $ctx);
            $resolvedId = $this->accessGuard->resolveTargetFilterId($module, $filterId, $ctx);
            $err = $this->accessGuard->assertFilterAccessibleForModule($module, $resolvedId, $ctx);
            if ($err === null) {
                $this->userColumnsRepo->resetUserColumns($resolvedId, $ctx->actorUserId);
                $this->accessGuard->invalidateFilterMetadata($module->id, $resolvedId, $ctx->actorUserId);
                $err = $this->jsonSuccess($this->psr17, [
                    'filter_id' => $resolvedId, 'reset' => true, 'method' => $request->getMethod(),
                ]);
            }

            return $err;
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }
}
