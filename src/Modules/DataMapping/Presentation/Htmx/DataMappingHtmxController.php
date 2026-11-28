<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\DataMapping\Presentation\Htmx;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Bootstrap\Configurator\SecurityAndTemplateConfigurator;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\DataMappingApplicationService;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Modules\DataMapping\Application\DTO\SaveDataMappingRequestDto;
use App\Shared\Infrastructure\Validation\RequestValidationService;
use Exception;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Twig\Environment as TwigEnvironment;
use Yiisoft\Session\SessionInterface;

/**
 * HTMX controller for interactive data mapping configuration editor and partials.
 */
final readonly class DataMappingHtmxController
{
    private const string HTML_CONTENT_TYPE = 'text/html; charset=utf-8';
    private const string MODULE_NAME = 'data_mapping';

    /** @var list<string> Protected security/system columns forbidden from field mapping. */
    private const array PROTECTED_COLUMNS = [
        'id', 'password', 'password_hash', 'is_superuser', 'profile_id', 'access_id',
        'special_access', 'company_id', 'mfa_secret', 'mfa_enabled', 'is_mfa_enabled',
        'mfa_recovery_codes', 'api_key_hash', 'token_hash', 'scopes', 'owner',
        'created_by', 'is_system', 'auth_mode', 'role',
    ];

    private ?PermissionGuard $permissionGuard;
    private RequestValidationService $requestValidator;

    public function __construct(
        private DataMappingApplicationService $mappingService,
        private MetadataRepositoryInterface $metadataRepository,
        private TwigEnvironment $twig,
        private Psr17Factory $psr17Factory,
        ?PermissionGuard $permissionGuard = null,
        private ?SessionInterface $session = null,
        ?RequestValidationService $requestValidator = null,
    ) {
        $this->permissionGuard = $permissionGuard;
        $this->requestValidator = $requestValidator ?? new RequestValidationService();
    }

    public function editor(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $denied] = $this->authorize($request);
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->htmlResponse('Forbidden', 403);
        }

        $params = $request->getQueryParams();
        $sourceId = (int) ($params['source_id'] ?? 0);
        $targetId = (int) ($params['target_id'] ?? 0);
        if ($sourceId <= 0 || $targetId <= 0) {
            return $this->htmlResponse(
                '<div class="alert alert-info">Please select both source and target modules to configure.</div>'
            );
        }

        return $this->renderEditorForModules($sourceId, $targetId, $ctx);
    }

    private function renderEditorForModules(int $sourceId, int $targetId, PermissionContext $ctx): ResponseInterface
    {
        $sourceModule = $this->metadataRepository->findModuleById($sourceId);
        $targetModule = $this->metadataRepository->findModuleById($targetId);
        if (
            $this->permissionGuard === null
            || !$this->permissionGuard->canView($ctx, $sourceModule->name)
            || !$this->permissionGuard->canView($ctx, $targetModule->name)
        ) {
            return $this->htmlResponse('Forbidden', 403);
        }
        $existing = $this->mappingService->getMapping($sourceId, $targetId);
        [$savedRules, $copyInventory] = $this->extractSavedMappingRules($existing);
        $html = $this->twig->render('data_mapping/partials/editor.twig', [
            'source_module'  => $sourceModule,
            'target_module'  => $targetModule,
            'source_fields'  => $this->metadataRepository->findFields($sourceId),
            'target_fields'  => $this->metadataRepository->findFields($targetId),
            'saved_rules'    => $savedRules,
            'copy_inventory' => $copyInventory,
            'mapping_name'   => $existing['mapping_name'] ?? ($sourceModule->name . ' to ' . $targetModule->name),
        ]);

        return $this->htmlResponse($html);
    }

    /**
     * @param array<string, mixed>|null $existing
     * @return array{0: array<string, string>, 1: bool}
     */
    private function extractSavedMappingRules(?array $existing): array
    {
        $savedRules = [];
        $copyInventory = false;
        $rules = is_array($existing['mapping_rules'] ?? null) ? $existing['mapping_rules'] : [];
        if ($rules !== []) {
            $copyInventory = !empty($rules['copy_inventory_items']);
            $fieldList = is_array($rules['fields'] ?? null) ? $rules['fields'] : $rules;
            foreach ($fieldList as $rule) {
                if (is_array($rule) && isset($rule['target_field'], $rule['source_field'])) {
                    $savedRules[(string) $rule['target_field']] = (string) $rule['source_field'];
                }
            }
        }

        return [$savedRules, $copyInventory];
    }

    public function save(ServerRequestInterface $request): ResponseInterface
    {
        [$ctx, $denied] = $this->authorize($request, 'edit');
        if ($denied !== null || $ctx === null) {
            return $denied ?? $this->htmlResponse('Forbidden', 403);
        }

        $validation = $this->requestValidator->validateRequest($request, SaveDataMappingRequestDto::class);
        if (!$validation->isValid || !$validation->dto instanceof SaveDataMappingRequestDto) {
            return $this->htmlResponse(
                "<div class='alert alert-danger mb-3'>Invalid data mapping configuration payload.</div>",
                422
            );
        }

        return $this->persistValidatedMapping($request, $validation->dto, $ctx);
    }

    private function persistValidatedMapping(
        ServerRequestInterface $request,
        SaveDataMappingRequestDto $dto,
        PermissionContext $ctx
    ): ResponseInterface {
        try {
            $sourceModule = $this->metadataRepository->findModuleById($dto->sourceModuleId);
            $targetModule = $this->metadataRepository->findModuleById($dto->targetModuleId);
            if (
                $this->permissionGuard === null
                || !$this->permissionGuard->canView($ctx, $sourceModule->name)
                || !$this->permissionGuard->canView($ctx, $targetModule->name)
                || !$this->permissionGuard->canAction($ctx, 'edit', $targetModule->name)
            ) {
                return $this->htmlResponse('Forbidden', 403);
            }
            $fieldsRules = $this->buildValidatedFieldRules(
                $dto->sourceModuleId, $dto->targetModuleId,
                $sourceModule->name, $targetModule->name, $dto->rules, $ctx
            );
            if ($fieldsRules === null) {
                return $this->htmlResponse(
                    "<div class='alert alert-danger mb-3'>Protected or unauthorized field in mapping rules.</div>",
                    422
                );
            }
            $this->mappingService->saveMapping([
                'source_module_id' => $dto->sourceModuleId,
                'target_module_id' => $dto->targetModuleId,
                'mapping_name'     => trim($dto->mappingName) !== '' ? trim($dto->mappingName) : 'Data Mapping',
                'mapping_rules'    => ['copy_inventory_items' => $dto->shouldCopyInventory(), 'fields' => $fieldsRules],
            ]);
            $editorResponse = $this->editor($request->withQueryParams([
                'source_id' => $dto->sourceModuleId, 'target_id' => $dto->targetModuleId,
            ]));
            $alert = '<div class="d-none" data-auto-toast="success"'
                . ' data-toast-msg="Mapping saved successfully!"></div>';
            $response = $editorResponse->getStatusCode() !== 200
                ? $editorResponse
                : $this->htmlResponse($alert . (string) $editorResponse->getBody());
        } catch (Exception $e) {
            error_log('[DataMappingHtmxController::save] ' . $e->getMessage());
            $response = $this->htmlResponse(
                "<div class='alert alert-danger mb-3'>Failed to save data mapping configuration.</div>",
                400
            );
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $rawRules
     * @return list<array{source_field: string, target_field: string, type: string}>|null
     */
    private function buildValidatedFieldRules(
        int $sourceId,
        int $targetId,
        string $sourceModuleName,
        string $targetModuleName,
        array $rawRules,
        PermissionContext $ctx
    ): ?array {
        $srcAllowed = [];
        foreach ($this->metadataRepository->findFields($sourceId) as $f) {
            if (!in_array(strtolower($f->fieldKey), self::PROTECTED_COLUMNS, true)) {
                $srcAllowed[$f->fieldKey] = true;
            }
        }
        $dstAllowed = [];
        foreach ($this->metadataRepository->findFields($targetId) as $f) {
            if (
                !$f->isSystem
                && !$f->isReadonly
                && !in_array(strtolower($f->fieldKey), self::PROTECTED_COLUMNS, true)
            ) {
                $dstAllowed[$f->fieldKey] = true;
            }
        }

        $rules = [];
        foreach ($rawRules as $targetField => $sourceField) {
            if (!is_string($sourceField) || trim($sourceField) === '') {
                continue;
            }
            $src = trim($sourceField);
            $dst = trim((string) $targetField);
            if (
                !isset($srcAllowed[$src], $dstAllowed[$dst])
                || $this->permissionGuard === null
                || !$this->permissionGuard->canField($ctx, $sourceModuleName, $src, 'read')
                || !$this->permissionGuard->canField($ctx, $targetModuleName, $dst, 'write')
            ) {
                return null;
            }
            $rules[] = ['source_field' => $src, 'target_field' => $dst, 'type' => 'copy'];
        }

        return $rules;
    }

    /** @return array{0: ?PermissionContext, 1: ?ResponseInterface} */
    private function authorize(ServerRequestInterface $request, ?string $action = null): array
    {
        $attrCtx = $request->getAttribute('permission_context');
        $session = $this->session ?? SecurityAndTemplateConfigurator::getActiveSession();
        $ctx = $attrCtx instanceof PermissionContext
            ? $attrCtx
            : (new PermissionContextFactory($session))->createFromRequest($request);

        if (
            !$ctx->isAuthenticated()
            || $this->permissionGuard === null
            || !$this->permissionGuard->canView($ctx, self::MODULE_NAME)
        ) {
            return [null, $this->htmlResponse('Forbidden', 403)];
        }
        if ($action !== null && !$this->permissionGuard->canAction($ctx, $action, self::MODULE_NAME)) {
            return [null, $this->htmlResponse('Forbidden', 403)];
        }

        return [$ctx, null];
    }

    private function htmlResponse(string $html, int $status = 200): ResponseInterface
    {
        $response = $this->psr17Factory->createResponse($status)
            ->withHeader('Content-Type', self::HTML_CONTENT_TYPE);
        $response->getBody()->write($html);

        return $response;
    }
}
