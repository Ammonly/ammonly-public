<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\FieldVisibilityPolicyInterface;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\CardViewConfigResolver;
use App\Core\Engine\Application\Service\FilterViewCustomizationService;
use App\Core\Engine\Domain\Model\CardViewConfig;
use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\FilterMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Presentation\Api\Dto\SaveFilterCardConfigRequestDto;
use App\Core\Engine\Presentation\Api\Support\FilterCustomizationGuard;
use App\Core\Grid\AlphabetFilterProvider;
use App\Shared\Infrastructure\Http\ApiResponseTrait;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Twig\Environment as TwigEnvironment;

/**
 * Controller for managing per-user Business Card (`cards`) field slots, density, and live-preview modal.
 *
 * @package App\Core\Engine\Presentation\Api
 */
final readonly class FilterCardConfigApiController
{
    use ApiResponseTrait;

    private const string ERROR_AUTH_REQUIRED = 'Authentication required.';

    private FilterViewCustomizationService $customizationService;
    private FilterCustomizationGuard $accessGuard;
    private CardViewConfigResolver $cardResolver;
    private AlphabetFilterProvider $alphabetProvider;
    private RequestValidationService $validationService;

    public function __construct(
        object $metadataRepo,
        ?object $userColumnsRepo,
        private Psr17Factory $psr17,
        private TwigEnvironment $twig,
        ?PermissionGuard $guard = null,
        ?FieldVisibilityPolicyInterface $securityPolicy = null,
        ?AlphabetFilterProvider $alphabetProvider = null,
        ?RequestValidationService $validationService = null,
        ?CardViewConfigResolver $cardResolver = null,
    ) {
        $this->customizationService = FilterViewCustomizationService::fromSources(
            $metadataRepo,
            $userColumnsRepo,
            $securityPolicy
        );
        $this->accessGuard = new FilterCustomizationGuard($this->customizationService, $this->psr17, $guard);
        $this->alphabetProvider = $alphabetProvider ?? new AlphabetFilterProvider();
        $this->validationService = $validationService ?? new RequestValidationService();
        $this->cardResolver = $cardResolver ?? new CardViewConfigResolver();
    }

    /** Renders the Customize Business Card modal HTML (or JSON state when requested via JSON Accept header). */
    public function actionModal(
        ServerRequestInterface $request,
        string $moduleName,
        int $filterId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->accessGuard->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERROR_AUTH_REQUIRED, 401);
        }
        try {
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $ctx);
            $resolvedId = $this->accessGuard->resolveTargetFilterId($module, $filterId, $ctx);
            $err = $this->accessGuard->assertFilterAccessibleForModule($module, $resolvedId, $ctx);

            return $err ?? $this->renderAuthorizedModalResponse($request, $module, $moduleName, $resolvedId, $ctx);
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    /** Persists customized Business Card slots and layout options for the active user and filter. */
    public function actionSave(
        ServerRequestInterface $request,
        string $moduleName,
        int $filterId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->accessGuard->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERROR_AUTH_REQUIRED, 401);
        }
        try {
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $ctx);
            $resolvedId = $this->accessGuard->resolveTargetFilterId($module, $filterId, $ctx);
            $err = $this->accessGuard->assertFilterAccessibleForModule($module, $resolvedId, $ctx);
            $validated = $err ?? $this->validateCardSavePayload($request, $module, $moduleName, $ctx);

            return $validated instanceof ResponseInterface
                ? $validated
                : $this->persistCardConfig($module, $resolvedId, $ctx, $validated);
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    /** Resets customized Business Card configuration back to module/heuristic defaults for the active user. */
    public function actionReset(
        ServerRequestInterface $request,
        string $moduleName,
        int $filterId,
        ?PermissionContext $context = null,
    ): ResponseInterface {
        $ctx = $this->accessGuard->resolveContext($request, $context);
        if ($ctx === null || !$ctx->isAuthenticated()) {
            return $this->jsonError($this->psr17, self::ERROR_AUTH_REQUIRED, 401);
        }
        try {
            $module = $this->accessGuard->authorizeModuleRead($moduleName, $ctx);
            $resolvedId = $this->accessGuard->resolveTargetFilterId($module, $filterId, $ctx);
            $err = $this->accessGuard->assertFilterAccessibleForModule($module, $resolvedId, $ctx);

            return $err ?? $this->executeCardConfigReset($module, $moduleName, $resolvedId, $ctx);
        } catch (Exception $e) {
            return $this->handleApiException($this->psr17, $e);
        }
    }

    private function renderAuthorizedModalResponse(
        ServerRequestInterface $request,
        ModuleMetadata $module,
        string $moduleName,
        int $filterId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $eligibleFields = $this->resolveEligibleFields($module, $moduleName, $ctx);
        $isModDef = ($request->getQueryParams()['scope'] ?? '') === 'module_default';
        $filter = $this->customizationService->findFilter($module->id, $filterId, $isModDef ? 0 : $ctx->actorUserId);
        $cardConfig = $this->cardResolver->resolve($module, $filter, $eligibleFields);
        $activeLetter = $this->alphabetProvider->resolveActiveLetterField($filter, $eligibleFields);
        $letterKey = $activeLetter !== null
            ? $activeLetter->fieldKey
            : AlphabetFilterProvider::DISABLED_SENTINEL;

        if ($this->wantsJsonOnly($request)) {
            return $this->jsonSuccess($this->psr17, [
                'filter_id'           => $filter->id,
                'card_config'         => $cardConfig->toArray(),
                'active_letter_field' => $letterKey,
                'has_custom'          => $filter->cardConfig !== null,
            ]);
        }

        return $this->renderHtmlModal($request, $module, $filter, $cardConfig, $eligibleFields, $letterKey);
    }

    /** @param list<FieldMetadata> $eligibleFields */
    private function renderHtmlModal(
        ServerRequestInterface $request,
        ModuleMetadata $module,
        FilterMetadata $filter,
        CardViewConfig $cardConfig,
        array $eligibleFields,
        string $letterKey,
    ): ResponseInterface {
        $qParams = $request->getQueryParams();
        $cfgScope = ($qParams['scope'] ?? '') === 'module_default' ? 'module_default' : 'user';
        $hdrTier = trim($request->getHeaderLine('X-Ammonly-Tier'));
        $attrTier = $request->getAttribute('managed_tier');
        $fallbackTier = is_string($attrTier) && $attrTier !== '' ? $attrTier : null;
        $managedTier = $hdrTier !== '' ? $hdrTier : $fallbackTier;
        $html = $this->twig->render('engine/components/customizers/modal_customize_cards.twig', [
            'module'              => $module,
            'filter'              => $filter,
            'card_config'         => $cardConfig,
            'modal_fields'        => $this->buildOrderedBodyFields($eligibleFields, $cardConfig->bodyFields),
            'eligible_fields'     => $eligibleFields,
            'avatar_fields'       => $this->filterAvatarFields($eligibleFields),
            'letter_fields'       => $this->filterLetterEligibleFields($eligibleFields),
            'active_letter_field' => $letterKey,
            'has_custom'          => $filter->cardConfig !== null,
            'config_scope'        => $cfgScope,
            'managed_tier'        => $managedTier,
        ]);
        $response = $this->psr17->createResponse(200);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /** @param array{card_config: CardViewConfig, letter_field: ?string} $validated */
    private function persistCardConfig(
        ModuleMetadata $module,
        int $filterId,
        PermissionContext $ctx,
        array $validated,
    ): ResponseInterface {
        $cardConfig = $validated['card_config'];
        $letterField = $validated['letter_field'];
        $this->customizationService->saveCardConfig(
            $module->id,
            $filterId,
            $ctx->actorUserId,
            $cardConfig,
            $letterField
        );

        return $this->jsonSuccess($this->psr17, [
            'filter_id'    => $filterId,
            'card_config'  => $cardConfig->toArray(),
            'letter_field' => $letterField,
            'saved'        => true,
        ]);
    }

    private function executeCardConfigReset(
        ModuleMetadata $module,
        string $moduleName,
        int $filterId,
        PermissionContext $ctx,
    ): ResponseInterface {
        $freshFilter = $this->customizationService->resetCardConfig($module->id, $filterId, $ctx->actorUserId);
        $eligibleFields = $this->resolveEligibleFields($module, $moduleName, $ctx);
        $defaultConfig = $this->cardResolver->resolve($module, $freshFilter, $eligibleFields);

        return $this->jsonSuccess($this->psr17, [
            'filter_id'       => $filterId,
            'card_config'     => $defaultConfig->toArray(),
            'module_defaults' => $defaultConfig->toArray(),
            'reset'           => true,
        ]);
    }

    /**
     * @return array{card_config: CardViewConfig, letter_field: ?string}|ResponseInterface
     */
    private function validateCardSavePayload(
        ServerRequestInterface $request,
        ModuleMetadata $module,
        string $moduleName,
        PermissionContext $ctx,
    ): array|ResponseInterface {
        $valResult = $this->validationService->validateRequest($request, SaveFilterCardConfigRequestDto::class);
        $dto = $valResult->getDto();
        if (!$valResult->isValid() || !($dto instanceof SaveFilterCardConfigRequestDto)) {
            return $this->jsonError(
                $this->psr17,
                $valResult->getFirstError() ?? 'Invalid card configuration payload.',
                422
            );
        }
        $boundsErr = $this->checkSlotCountBounds($dto);
        if ($boundsErr !== null) {
            return $this->jsonError($this->psr17, $boundsErr, 422);
        }

        $eligibleFields = $this->resolveEligibleFields($module, $moduleName, $ctx);
        $permittedMap = $this->cardResolver->buildPermittedFieldMap($eligibleFields);
        $sanitized = CardViewConfig::fromArray($dto->toRawConfigArray())->filterPermitted($permittedMap);

        return $sanitized->titleFields === []
            ? $this->jsonError($this->psr17, 'At least one permitted title field must be selected.', 422)
            : [
                'card_config'  => $sanitized,
                'letter_field' => $this->resolveValidatedLetterField($dto->letterField, $eligibleFields),
            ];
    }

    private function checkSlotCountBounds(SaveFilterCardConfigRequestDto $dto): ?string
    {
        if (is_array($dto->titleFields) && count($dto->titleFields) > CardViewConfig::MAX_TITLE_FIELDS) {
            return 'At most 2 title fields may be selected.';
        }
        if (is_array($dto->bodyFields) && count($dto->bodyFields) > CardViewConfig::MAX_BODY_FIELDS) {
            return 'At most 12 card body fields may be selected.';
        }

        return null;
    }

    /** @return list<FieldMetadata> */
    private function resolveEligibleFields(
        ModuleMetadata $module,
        string $moduleName,
        PermissionContext $ctx,
    ): array {
        $permitted = $this->customizationService->findPermittedFields($module->id, $moduleName, $ctx);

        return $this->cardResolver->filterEligibleCardFields($permitted);
    }

    /**
     * @param list<FieldMetadata> $eligibleFields
     * @param list<string>        $activeBodyKeys
     * @return list<array{field: FieldMetadata, is_checked: bool}>
     */
    private function buildOrderedBodyFields(array $eligibleFields, array $activeBodyKeys): array
    {
        $fieldMap = [];
        foreach ($eligibleFields as $f) {
            $fieldMap[$f->fieldKey] = $f;
        }
        $ordered = [];
        $used = [];
        foreach ($activeBodyKeys as $key) {
            if (isset($fieldMap[$key])) {
                $ordered[] = ['field' => $fieldMap[$key], 'is_checked' => true];
                $used[$key] = true;
            }
        }
        foreach ($fieldMap as $key => $field) {
            if (!isset($used[$key])) {
                $ordered[] = ['field' => $field, 'is_checked' => false];
            }
        }

        return $ordered;
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return list<FieldMetadata>
     */
    private function filterAvatarFields(array $fields): array
    {
        return array_values(array_filter(
            $fields,
            static fn(FieldMetadata $f): bool => in_array(
                $f->uitypeName,
                ['avatar_picker', 'logo_thumbnail', 'image_upload'],
                true
            )
        ));
    }

    /**
     * @param list<FieldMetadata> $fields
     * @return list<FieldMetadata>
     */
    private function filterLetterEligibleFields(array $fields): array
    {
        return array_values(array_filter(
            $fields,
            fn(FieldMetadata $f): bool => $this->alphabetProvider->isFieldEligible($f)
        ));
    }

    /** @param list<FieldMetadata> $eligibleFields */
    private function resolveValidatedLetterField(?string $rawLetter, array $eligibleFields): ?string
    {
        if ($rawLetter === null) {
            return null;
        }
        $candidate = trim($rawLetter);
        if ($candidate === AlphabetFilterProvider::DISABLED_SENTINEL) {
            return $candidate;
        }
        $matched = null;
        foreach ($eligibleFields as $f) {
            if ($f->fieldKey === $candidate && $this->alphabetProvider->isFieldEligible($f)) {
                $matched = $candidate;
                break;
            }
        }

        return $matched;
    }

    private function wantsJsonOnly(ServerRequestInterface $request): bool
    {
        $accept = strtolower($request->getHeaderLine('Accept'));

        return str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
    }
}
