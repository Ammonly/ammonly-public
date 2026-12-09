<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Admin\SyncProfiles\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Sync\Domain\Repository\SyncProfileRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Admin\SyncProfiles\Application\DTO\AddSyncModulePairRequestDto;
use App\Modules\Admin\SyncProfiles\Application\Service\SyncProfileStudioService;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;

/** HTMX Controller for the 4-Step Synchronization Profile Configuration Studio (`#1061`). */
final readonly class SyncProfilesHtmxController
{
    private const string CONTENT_TYPE_HTML = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'sync_profiles';
    private const string ALERT_ACCESS_DENIED_HTML = '<div class="alert alert-danger m-3">Access denied.</div>';

    public function __construct(
        private TwigEnvironment $twig,
        private ResponseFactoryInterface $responseFactory,
        private SyncProfileStudioService $studioService,
        private SyncProfileRepositoryInterface $profileRepo,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    public function renderWidget(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        if (!$this->canAccess($request, false)) {
            return $this->htmlResponse(self::ALERT_ACCESS_DENIED_HTML, 403);
        }

        $profile = $this->profileRepo->findById($profileId);
        if ($profile === null || !$this->canAccessLoadedProfile($request, $profile, false)) {
            return $profile === null
                ? $this->htmlResponse('<div class="alert alert-danger m-3">Sync profile not found.</div>', 404)
                : $this->htmlResponse(self::ALERT_ACCESS_DENIED_HTML, 403);
        }

        $params = $request->getQueryParams();
        $modules = $this->studioService->fetchProfileModules($profileId);
        [$selectedModuleId, $activeStep, $simRecordId, $simDir] = $this->resolveRenderQueryOptions($params, $modules);
        $modData = $this->resolveSelectedModuleData($modules, $selectedModuleId);
        $selectedModule = $modData['selected_module'];

        $srcTierCode = $profile->sourceTier !== '' ? $profile->sourceTier : 'crm';
        $dstTierCode = $profile->targetTier !== '' ? $profile->targetTier : 'helpdesk';
        $catalog = $this->studioService->fetchStudioCatalog($srcTierCode, $dstTierCode);
        $simulationResult = $simRecordId > 0
            ? $this->studioService->simulateDryRun(
                $selectedModule,
                $simRecordId,
                $simDir,
                $this->resolvePanelActorContext($request),
                $this->permissionGuard
            )
            : null;
        $ownershipPolicy = $this->studioService->resolveOwnershipPolicy($selectedModule);

        return $this->htmlResponse($this->twig->render('modules/sync_profiles/partials/widget_content.twig', [
            'profile' => $profile, 'modules' => $modules, 'selected_module' => $selectedModule,
            'active_step' => $activeStep, 'ownership_policy' => $ownershipPolicy,
            'simulation_result' => $simulationResult, 'source_tier' => $srcTierCode, 'target_tier' => $dstTierCode,
            'available_tiers' => $catalog['available_tiers'], 'available_source_modules' => $catalog['source_modules'],
            'available_target_modules' => $catalog['target_modules'], 'crm_fields' => $modData['crm_fields'],
            'helpdesk_fields' => $modData['helpdesk_fields'], 'mappings' => $modData['mappings'],
            'unmapped_crm' => $modData['unmapped_crm'], 'unmapped_helpdesk' => $modData['unmapped_helpdesk'],
        ]));
    }

    public function addModule(ServerRequestInterface $request, int $profileId): ResponseInterface
    {
        $denied = $this->authorizeProfileAction($request, $profileId, true);
        if ($denied !== null) {
            return $denied;
        }

        $val = (new RequestValidationService())->validateRequest($request, AddSyncModulePairRequestDto::class);
        if (!$val->isValid || !$val->dto instanceof AddSyncModulePairRequestDto) {
            return $this->htmlResponse(
                '<div class="alert alert-danger m-3">Invalid module pair parameters.</div>',
                422
            );
        }
        $dto = $val->dto;
        $dstMod = $dto->targetModule !== '' ? $dto->targetModule : $dto->sourceModule;
        $newId = $this->studioService->addModulePair(
            $profileId, $dto->sourceModule, $dstMod, $dto->direction, $dto->sourceTier, $dto->targetTier
        );
        $nextReq = $newId > 0
            ? $request->withQueryParams([...$request->getQueryParams(), 'module_id' => $newId])
            : $request;

        return $this->renderWidget($nextReq, $profileId);
    }

    public function deleteModule(ServerRequestInterface $request, int $profileId, int $moduleId): ResponseInterface
    {
        return $this->mutateAndRender(
            $request, $profileId, fn() => $this->studioService->deleteModulePair($profileId, $moduleId)
        );
    }

    public function toggleModule(ServerRequestInterface $request, int $profileId, int $moduleId): ResponseInterface
    {
        return $this->mutateAndRender(
            $request, $profileId, fn() => $this->studioService->toggleModule($profileId, $moduleId)
        );
    }

    public function updateModule(ServerRequestInterface $request, int $profileId, int $moduleId): ResponseInterface
    {
        $denied = $this->authorizeProfileAction($request, $profileId, true);
        if ($denied !== null) {
            return $denied;
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $direction = (string) ($body['direction'] ?? 'bidirectional');
        $syncSub = !empty($body['sync_sub_entities']) ? 1 : 0;
        $filter = isset($body['filter_criteria']) && trim((string) $body['filter_criteria']) !== ''
            ? trim((string) $body['filter_criteria'])
            : null;
        $srcTier = (string) ($body['source_tier'] ?? 'crm');
        $dstTier = (string) ($body['target_tier'] ?? 'helpdesk');
        $ownershipPolicyJson = $this->studioService->buildOwnershipPolicyJsonFromForm($body, $srcTier, $dstTier);

        $this->studioService->updateModule($profileId, $moduleId, $direction, $syncSub, $filter, $ownershipPolicyJson);

        $query = $request->getQueryParams();
        $query['module_id'] = $moduleId;
        if (isset($body['return_step']) && is_numeric($body['return_step'])) {
            $query['step'] = max(1, min(4, (int) $body['return_step']));
        }

        return $this->renderWidget($request->withQueryParams($query), $profileId);
    }

    public function autoMapFields(ServerRequestInterface $request, int $profileId, int $moduleId): ResponseInterface
    {
        return $this->mutateAndRender(
            $request, $profileId, fn() => $this->studioService->autoMapFields($profileId, $moduleId)
        );
    }

    public function addFieldMapping(ServerRequestInterface $request, int $profileId, int $moduleId): ResponseInterface
    {
        $denied = $this->authorizeProfileAction($request, $profileId, true);
        if ($denied !== null) {
            return $denied;
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $srcField = trim((string) ($body['source_field'] ?? ''));
        $dstField = trim((string) ($body['target_field'] ?? ''));
        $transType = (string) ($body['transformation_type'] ?? 'direct');
        $transRule = !empty($body['transformation_rule']) ? trim((string) $body['transformation_rule']) : null;
        $direction = (string) ($body['direction'] ?? '');
        $isBi = ($direction === 'bidirectional' || ($direction === '' && !empty($body['is_bidirectional']))) ? 1 : 0;

        $this->studioService->addFieldMapping(
            $profileId, $moduleId, $srcField, $dstField, $transType, $transRule, $isBi
        );

        return $this->renderWidget($request, $profileId);
    }

    public function toggleFieldDirection(
        ServerRequestInterface $request, int $profileId, int $fieldId
    ): ResponseInterface {
        return $this->mutateAndRender(
            $request, $profileId, fn() => $this->studioService->toggleFieldDirection($profileId, $fieldId)
        );
    }

    public function deleteFieldMapping(ServerRequestInterface $request, int $profileId, int $fieldId): ResponseInterface
    {
        return $this->mutateAndRender(
            $request, $profileId, fn() => $this->studioService->deleteFieldMapping($profileId, $fieldId)
        );
    }

    private function mutateAndRender(
        ServerRequestInterface $request, int $profileId, callable $mutation
    ): ResponseInterface {
        $denied = $this->authorizeProfileAction($request, $profileId, true);
        if ($denied !== null) {
            return $denied;
        }
        $mutation();

        return $this->renderWidget($request, $profileId);
    }

    /**
     * @param list<array<string, mixed>> $modules
     * @return array<string, mixed>
     */
    private function resolveSelectedModuleData(array $modules, ?int $selectedModuleId): array
    {
        foreach ($modules as $mod) {
            if ((int) $mod['id'] !== $selectedModuleId) {
                continue;
            }
            $srcTier = (string) ($mod['source_tier'] ?? 'crm');
            $dstTier = (string) ($mod['target_tier'] ?? 'helpdesk');
            $crmFields = $this->studioService->fetchTierModuleFields((string) $mod['source_module'], $srcTier);
            $hdFields = $this->studioService->fetchTierModuleFields((string) $mod['target_module'], $dstTier);
            $rawMappings = $this->studioService->fetchModuleFields((int) $mod['id']);

            return [
                'selected_module'   => $mod,
                'crm_fields'        => $crmFields,
                'helpdesk_fields'   => $hdFields,
                'mappings'          => $this->enrichMappings($rawMappings, $crmFields, $hdFields),
                'unmapped_crm'      => $this->computeUnmapped($crmFields, array_column($rawMappings, 'source_field')),
                'unmapped_helpdesk' => $this->computeUnmapped($hdFields, array_column($rawMappings, 'target_field')),
            ];
        }

        return [
            'selected_module' => null, 'crm_fields' => [], 'helpdesk_fields' => [],
            'mappings' => [], 'unmapped_crm' => [], 'unmapped_helpdesk' => [],
        ];
    }

    /**
     * @param array<string, mixed>       $params
     * @param list<array<string, mixed>> $modules
     * @return array{0: int|null, 1: int, 2: int, 3: string}
     */
    private function resolveRenderQueryOptions(array $params, array $modules): array
    {
        $simRecordId = isset($params['simulate_record_id']) && is_numeric($params['simulate_record_id'])
            ? max(0, (int) $params['simulate_record_id'])
            : 0;
        $simDir = ($params['simulate_dir'] ?? '') === 'target_to_source' ? 'target_to_source' : 'source_to_target';
        $defaultStep = $simRecordId > 0 ? 4 : 2;
        $activeStep = isset($params['step']) && is_numeric($params['step'])
            ? max(1, min(4, (int) $params['step']))
            : $defaultStep;
        $firstModId = !empty($modules) ? (int) $modules[0]['id'] : null;
        $selectedModuleId = isset($params['module_id']) && is_numeric($params['module_id'])
            ? (int) $params['module_id']
            : $firstModId;

        return [$selectedModuleId, $activeStep, $simRecordId, $simDir];
    }

    private function authorizeProfileAction(
        ServerRequestInterface $request,
        int $profileId,
        bool $isMutating
    ): ?ResponseInterface {
        if (!$this->canAccess($request, $isMutating)) {
            return $this->htmlResponse(self::ALERT_ACCESS_DENIED_HTML, 403);
        }
        $profile = $this->profileRepo->findById($profileId);
        if ($profile === null) {
            return $this->htmlResponse('<div class="alert alert-danger m-3">Sync profile not found.</div>', 404);
        }

        return $this->canAccessLoadedProfile($request, $profile, $isMutating)
            ? null
            : $this->htmlResponse(self::ALERT_ACCESS_DENIED_HTML, 403);
    }

    private function canAccess(ServerRequestInterface $request, bool $isMutating): bool
    {
        $ctx = $this->resolvePanelActorContext($request);

        return $ctx !== null && $this->hasModulePermission($ctx, $isMutating);
    }

    private function canAccessLoadedProfile(
        ServerRequestInterface $request,
        \App\Core\Sync\Domain\Model\SyncProfile $profile,
        bool $isMutating
    ): bool {
        $ctx = $this->resolvePanelActorContext($request);
        if ($ctx === null || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canRecord($ctx, [
            'id'             => $profile->id,
            'owner'          => $profile->owner,
            'special_access' => $profile->specialAccess,
            'module_name'    => self::MODULE_NAME,
        ], $isMutating ? 'edit' : 'view');
    }

    private function resolvePanelActorContext(ServerRequestInterface $request): ?PermissionContext
    {
        if (!$this->resolveActiveTier($request)->isPanel() || $this->permissionGuard === null) {
            return null;
        }
        $ctxAttr = $request->getAttribute('permission_context');
        $ctx = $ctxAttr instanceof PermissionContext ? $ctxAttr : $this->contextFactory?->createFromRequest($request);

        return ($ctx instanceof PermissionContext
            && $ctx->isAuthenticated()
            && $ctx->actorTierId === AppTier::panel()->tierId()) ? $ctx : null;
    }

    private function hasModulePermission(PermissionContext $ctx, bool $isMutating): bool
    {
        $guard = $this->permissionGuard;
        if ($guard === null) {
            return false;
        }
        if ($guard->canAction($ctx, 'edit', self::MODULE_NAME) || $guard->canTool($ctx, 'system_console')) {
            return true;
        }

        return !$isMutating
            && ($guard->canView($ctx, self::MODULE_NAME) || $guard->canView($ctx, 'module', self::MODULE_NAME));
    }

    private function resolveActiveTier(ServerRequestInterface $request): AppTier
    {
        $attr = $request->getAttribute('tier') ?? $request->getAttribute('request_tier');
        if ($attr instanceof AppTier) {
            return $attr;
        }
        $candidate = is_string($attr) && $attr !== '' ? AppTier::tryFromProfile($attr) : null;

        return $candidate ?? (new TierPrefixResolver())->resolveTier();
    }

    /**
     * @param list<array<string, mixed>> $raw
     * @param list<array<string, mixed>> $crm
     * @param list<array<string, mixed>> $hd
     * @return list<array<string, mixed>>
     */
    private function enrichMappings(array $raw, array $crm, array $hd): array
    {
        $crmMap = [];
        foreach ($crm as $cf) {
            $crmMap[$cf['field_key']] = $cf;
        }
        $hdMap = [];
        foreach ($hd as $hf) {
            $hdMap[$hf['field_key']] = $hf;
        }

        $enriched = [];
        foreach ($raw as $m) {
            $srcKey = (string) $m['source_field'];
            $dstKey = (string) $m['target_field'];
            $enriched[] = [
                ...$m,
                'src_label'     => $crmMap[$srcKey]['label'] ?? $srcKey,
                'src_type'      => $crmMap[$srcKey]['type_badge'] ?? 'Field',
                'src_mandatory' => $crmMap[$srcKey]['is_mandatory'] ?? false,
                'dst_label'     => $hdMap[$dstKey]['label'] ?? $dstKey,
                'dst_type'      => $hdMap[$dstKey]['type_badge'] ?? 'Field',
                'dst_mandatory' => $hdMap[$dstKey]['is_mandatory'] ?? false,
            ];
        }
        return $enriched;
    }

    /**
     * @param list<array<string, mixed>> $all
     * @param list<string> $mappedKeys
     * @return list<array<string, mixed>>
     */
    private function computeUnmapped(array $all, array $mappedKeys): array
    {
        return array_values(array_filter(
            $all,
            static fn(array $f): bool => !in_array($f['field_key'], $mappedKeys, true)
        ));
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $res = $this->responseFactory->createResponse($status);
        $res->getBody()->write($html);
        return $res->withHeader('Content-Type', self::CONTENT_TYPE_HTML);
    }
}
