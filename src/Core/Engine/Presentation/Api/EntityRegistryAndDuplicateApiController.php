<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Dto\DuplicatePreviewRequestDto;
use App\Core\Engine\Application\Dto\MergeDuplicateRecordsRequestDto;
use App\Core\Engine\Application\Security\CrossTierBoundaryGuard;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\LiveDuplicateCheckService;
use App\Core\Engine\Application\Service\RecordDuplicateDetectorService;
use App\Core\Engine\Application\Service\SuspectedDuplicatesReportService;
use App\Core\Engine\Application\Service\UniversalRecordMergeService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Security\Http\WebRouteRateLimiter;
use App\Core\Security\StepUp\Exception\MfaStepUpRequiredException;
use App\Core\Security\StepUp\Http\MfaStepUpResponseBuilder;
use App\Modules\Panel\Automation\Integrations\Application\Service\EntityRegistryLookupService;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API controller for Zero-Hardcoding Company Registry Lookup (`vies_vat`, `mf_whitelist`,
 * `gus_bir1`) and Single-Record Duplicate Detection & Merge (`UniversalRecordMergeService`).
 *
 * Strictly adheres to Presentation Layer DI purity (zero PDO / raw SQL imports).
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class EntityRegistryAndDuplicateApiController
{
    use ApiResponseTrait;

    private const string ERR_UNAUTH = 'Authentication required.';
    private const string ERR_FORBIDDEN = 'Forbidden.';

    private ResponseFactoryInterface $factory;
    private RequestValidationService $validationService;

    public function __construct(
        private EntityRegistryLookupService $registryService,
        private RecordDuplicateDetectorService $duplicateDetector,
        private ?UniversalRecordMergeService $mergeService = null,
        ?ResponseFactoryInterface $factory = null,
        private ?PermissionGuard $guard = null,
        ?RequestValidationService $validationService = null,
        private ?LiveDuplicateCheckService $liveDuplicateService = null,
        private int $previewRateLimitPerMinute = 60,
        private ?SuspectedDuplicatesReportService $suspectedReportService = null,
    ) {
        $this->factory = $factory ?? new Psr17Factory();
        $this->validationService = $validationService ?? new RequestValidationService();
    }

    /**
     * `GET /api/v1/engine/{module}/registry-lookup`
     */
    public function actionRegistryLookup(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context,
    ): ResponseInterface {
        $denied = $this->guardModuleView($context, $module);
        if ($denied !== null) {
            return $denied;
        }

        $q = $request->getQueryParams();
        if (!empty($q['describe'])) {
            return $this->jsonSuccess($this->factory, $this->registryService->describeModuleLookup($module));
        }

        return $this->executeIdentifierLookup($module, $q);
    }

    /**
     * `GET /api/v1/engine/{module}/{id}/duplicates`
     */
    public function actionDetectDuplicates(
        string $module,
        int $id,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $denied = $this->guardModuleView($context, $module);
        if ($denied !== null) {
            return $denied;
        }

        try {
            $candidates = $this->duplicateDetector->detectDuplicates($module, $id, $context, null, $tablePrefix);
        } catch (PermissionDeniedException $e) {
            error_log('[EntityRegistryAndDuplicateApiController] Duplicate detection denied: ' . $e->getMessage());
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        $canMerge = $this->guard !== null && $this->guard->canAction($context, 'merge_records', $module);

        return $this->jsonSuccess($this->factory, [
            'duplicates' => $candidates,
            'can_merge'  => $canMerge,
        ]);
    }

    /**
     * `POST /api/v1/engine/{module}/duplicates-preview`
     */
    public function actionPreviewDuplicates(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $denied = $this->guardModuleView($context, $module) ?? $this->checkPreviewRateLimit($context);
        if ($denied !== null) {
            return $denied;
        }
        $validation = $this->validationService->validateRequest($request, DuplicatePreviewRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !$dto instanceof DuplicatePreviewRequestDto) {
            return $this->jsonValidation($this->factory, $validation->getErrors() ?: [
                'field_key' => ['Invalid duplicate preview payload.'],
            ]);
        }

        return $this->executeLiveDuplicatePreview($module, $dto, $context, $tablePrefix);
    }

    /**
     * `GET /api/v1/engine/{module}/suspected-duplicates`
     */
    public function actionSuspectedDuplicates(
        ServerRequestInterface $request,
        string $module,
        PermissionContext $context,
        ?string $tablePrefix = null,
    ): ResponseInterface {
        $denied = $this->guardModuleView($context, $module);
        if ($denied !== null || $this->suspectedReportService === null) {
            return $denied ?? $this->jsonSuccess($this->factory, [
                'module_name' => $module, 'can_merge' => false, 'total_groups' => 0, 'groups' => [],
            ]);
        }
        $limit = max(1, min(100, (int) ($request->getQueryParams()['limit'] ?? 25)));
        try {
            $report = $this->suspectedReportService->listSuspectedDuplicateGroups(
                $module,
                $context,
                $tablePrefix,
                $limit
            );
            return $this->jsonSuccess($this->factory, $report);
        } catch (PermissionDeniedException $e) {
            error_log('[EntityRegistryAndDuplicateApiController] Suspected report denied: ' . $e->getMessage());
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }
    }

    private function executeLiveDuplicatePreview(
        string $module,
        DuplicatePreviewRequestDto $dto,
        PermissionContext $context,
        ?string $tablePrefix,
    ): ResponseInterface {
        if ($this->liveDuplicateService === null) {
            return $this->jsonSuccess($this->factory, ['duplicate_mode' => 'none', 'matches' => []]);
        }
        try {
            $preview = $this->liveDuplicateService->previewFieldDuplicates($module, $dto, $context, $tablePrefix);
        } catch (PermissionDeniedException $e) {
            error_log('[EntityRegistryAndDuplicateApiController] Live duplicate preview denied: ' . $e->getMessage());
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        return $this->jsonSuccess($this->factory, $preview);
    }

    /** `POST /api/v1/engine/{module}/{id}/merge` */
    public function actionMergeIntoRecord(
        ServerRequestInterface $request,
        string $module,
        int $masterId,
        string $tableName,
        PermissionContext $context,
    ): ResponseInterface {
        $precheckError = $this->guardMergePermissions($context, $module)
            ?? ($this->mergeService === null ? $this->jsonError($this->factory, 'Database unavailable.', 503) : null);
        if ($precheckError !== null) {
            return $precheckError;
        }
        $validation = $this->validationService->validateRequest($request, MergeDuplicateRecordsRequestDto::class);
        $dto = $validation->getDto();
        if (!$validation->isValid() || !($dto instanceof MergeDuplicateRecordsRequestDto)) {
            return $this->jsonValidation($this->factory, $validation->getErrors() ?: [
                'merged_ids' => ['Invalid merge request payload.'],
            ]);
        }

        return $this->executeMerge($request, $module, $tableName, $masterId, $dto, $context);
    }

    private function executeMerge(
        ServerRequestInterface $request,
        string $module,
        string $tableName,
        int $masterId,
        MergeDuplicateRecordsRequestDto $dto,
        PermissionContext $context,
    ): ResponseInterface {
        $rawList = is_array($dto->mergedIds) ? $dto->mergedIds : explode(',', $dto->mergedIds);
        $mergedIds = array_values(array_filter(array_map('intval', $rawList), static fn(int $v): bool => $v > 0));
        if ($mergedIds === []) {
            return $this->jsonError($this->factory, 'At least one duplicate record ID is required.', 422);
        }

        $response = null;
        try {
            $res = $this->mergeService?->mergeRecords(
                $module,
                $tableName,
                $masterId,
                $mergedIds,
                $context,
                $dto->fieldOverrides
            ) ?? [];
            $response = $this->jsonSuccess($this->factory, $res);
        } catch (MfaStepUpRequiredException $e) {
            $response = MfaStepUpResponseBuilder::buildFromException($this->factory, $e, $request);
        } catch (PermissionDeniedException $e) {
            error_log('[EntityRegistryAndDuplicateApiController] Merge denied: ' . $e->getMessage());
            $response = $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        } catch (InvalidArgumentException $e) {
            error_log('[EntityRegistryAndDuplicateApiController] Invalid merge input: ' . $e->getMessage());
            $response = $this->jsonError($this->factory, 'Invalid merge parameters.', 422);
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $q
     */
    private function executeIdentifierLookup(string $module, array $q): ResponseInterface
    {
        $identifier = trim((string) ($q['identifier'] ?? ''));
        if ($identifier === '') {
            return $this->jsonError($this->factory, 'Identifier parameter is required.', 422);
        }

        $driver = isset($q['driver']) && is_string($q['driver']) ? trim($q['driver']) : null;
        try {
            $result = $this->registryService->lookupForModule($module, $identifier, $driver);
            return $this->jsonSuccess($this->factory, $result);
        } catch (InvalidArgumentException $e) {
            error_log('[EntityRegistryAndDuplicateApiController] Lookup error: ' . $e->getMessage());
            return $this->jsonError($this->factory, 'Invalid lookup identifier or driver.', 422);
        }
    }

    private function checkPreviewRateLimit(PermissionContext $context): ?ResponseInterface
    {
        if ($this->previewRateLimitPerMinute <= 0) {
            return null;
        }
        $rateKey = sprintf('t%d:u%d:%s', $context->actorTierId, $context->actorUserId, $context->actorIp);
        $throttled = WebRouteRateLimiter::checkKeyOrReject(
            $this->factory, 'api_duplicates_preview', $rateKey, $this->previewRateLimitPerMinute, 60, true
        );

        return $throttled !== null
            ? $this->jsonError($this->factory, 'Rate limit exceeded. Please try again later.', 429)
                ->withHeader('Retry-After', '60')
            : null;
    }

    private function guardModuleView(PermissionContext $context, string $module): ?ResponseInterface
    {
        if (!$context->isAuthenticated()) {
            return $this->jsonError($this->factory, self::ERR_UNAUTH, 401);
        }
        $permitted = false;
        try {
            CrossTierBoundaryGuard::assertModuleTierBoundary($module, $context);
            $permitted = $this->guard !== null && $this->guard->canView($context, 'module', $module);
        } catch (PermissionDeniedException $e) {
            error_log('[EntityRegistryAndDuplicateApiController] Tier boundary denied: ' . $e->getMessage());
        }

        return $permitted ? null : $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
    }

    private function guardMergePermissions(PermissionContext $context, string $module): ?ResponseInterface
    {
        $viewDenied = $this->guardModuleView($context, $module);
        if ($viewDenied !== null) {
            return $viewDenied;
        }
        if ($this->guard === null || !$this->guard->canAction($context, 'merge_records', $module)) {
            return $this->jsonError($this->factory, self::ERR_FORBIDDEN, 403);
        }

        return null;
    }
}
