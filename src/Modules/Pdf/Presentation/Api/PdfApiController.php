<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Presentation\Api;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\ModuleAccessAuthorizer;
use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Template\Application\Service\TemplateVariableResolver;
use App\Core\Template\Application\Service\TemplateVariableResolverInterface;
use App\Modules\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Modules\Pdf\Domain\Repository\PdfTemplateVersionRepositoryInterface;
use App\Shared\Infrastructure\{Http\ApiResponseTrait, Validation\RequestValidationService};
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * REST API Controller for PDF Templates, Versions, and Document Generation.
 *
 * @package App\Modules\Pdf\Presentation\Api
 */
final readonly class PdfApiController
{
    use ApiResponseTrait;

    private const string TEMPLATES_MODULE = 'pdf_templates';
    private const string MODULE_NAME_PATTERN = '/^[a-z0-9_]{1,64}$/';
    private const string ERR_INVALID_MODULE = 'Invalid module name.';
    private const string ERR_TEMPLATE_NOT_FOUND = 'PDF template not found.';
    private const string ERR_TEMPLATE_FORBIDDEN = 'Permission denied for the requested PDF template.';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private PdfTemplateRepositoryInterface $repository,
        private PdfGeneratorServiceInterface $generator,
        private TemplateVariableResolverInterface $resolver,
        private TemplateCompilerService $compiler,
        private ModuleAccessAuthorizer $authorizer,
        private UniversalCrudServiceInterface $crudService,
        private ?PdfTemplateVersionRepositoryInterface $versionRepo = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?PermissionContextFactory $contextFactory = null,
    ) {
    }

    /**
     * Handles GET /api/v1/pdf/templates?module={moduleName}
     */
    public function listTemplates(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $queryParams = $request->getQueryParams();
        $module = strtolower(trim((string) ($queryParams['module'] ?? 'global')));
        $lang = (string) ($queryParams['lang'] ?? 'pl');

        if (preg_match(self::MODULE_NAME_PATTERN, $module) !== 1) {
            return $this->jsonError($this->responseFactory, self::ERR_INVALID_MODULE, 400);
        }

        $ctx = $this->resolveContext($request, $context);
        $targetView = $module === 'global' ? self::TEMPLATES_MODULE : $module;
        if (!$this->canViewPdfModule($ctx, $targetView)) {
            return $this->jsonError($this->responseFactory, 'Permission denied for PDF templates.', 403);
        }

        $templates = $this->repository->findAllActiveByModule($module, $lang);
        $guard = $this->permissionGuard;
        $data = [];
        foreach ($templates as $tpl) {
            if ($guard === null) {
                continue;
            }
            $subject = array_merge($tpl->toArray(), [
                'module'         => self::TEMPLATES_MODULE,
                'module_name'    => self::TEMPLATES_MODULE,
                'special_access' => $tpl->recordStatus,
                'co_owners'      => $tpl->coOwners,
            ]);
            if ($guard->canRecord($ctx, $subject, 'read')) {
                $data[] = $tpl->toArray();
            }
        }

        return $this->jsonSuccess($this->responseFactory, $data);
    }

    /**
     * Handles GET /api/v1/pdf/variables?module={moduleName}
     */
    public function listVariables(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $queryParams = $request->getQueryParams();
        $module = strtolower(trim((string) ($queryParams['module'] ?? 'tickets')));

        if (preg_match(self::MODULE_NAME_PATTERN, $module) !== 1) {
            return $this->jsonError($this->responseFactory, self::ERR_INVALID_MODULE, 400);
        }

        $ctx = $this->resolveContext($request, $context);
        $denied = match (true) {
            !$ctx->isAuthenticated() =>
                $this->jsonError($this->responseFactory, 'Authentication required.', 401),
            $this->permissionGuard === null || !$this->permissionGuard->canView($ctx, $module) =>
                $this->jsonError($this->responseFactory, 'Permission denied for PDF variables.', 403),
            default => null,
        };
        if ($denied !== null) {
            return $denied;
        }

        $tree = $this->resolver->getAvailableVariables($module);

        return $this->jsonSuccess($this->responseFactory, $this->filterVariableTreeByPermissions($tree, $ctx, $module));
    }

    /**
     * Handles POST /api/v1/pdf/compile-blocks
     */
    public function compileBlocks(
        ServerRequestInterface $request,
        ?PermissionContext $context = null
    ): ResponseInterface {
        $ctx = $this->resolveContext($request, $context);
        if (!$this->canViewPdfModule($ctx, self::TEMPLATES_MODULE)) {
            return $this->jsonError($this->responseFactory, 'Permission denied to compile PDF blocks.', 403);
        }

        $payload = (new RequestValidationService())->extractSanitizedBody($request);
        $compiledHtml = $this->compiler->compileBlocks($payload);

        return $this->jsonSuccess($this->responseFactory, ['compiled_html' => $compiledHtml]);
    }

    /**
     * Handles GET /api/v1/pdf/templates/{id}/versions
     */
    public function listVersions(int $templateId, PermissionContext $context): ResponseInterface
    {
        $denied = $this->denyTemplatesAccess($context, false)
            ?? $this->authorizeTemplateRecord($templateId, $context, 'read');
        if ($denied !== null) {
            return $denied;
        }
        if ($this->versionRepo === null) {
            return $this->jsonSuccess($this->responseFactory, []);
        }

        $data = [];
        foreach ($this->versionRepo->findVersionsByTemplateId($templateId) as $v) {
            $data[] = [
                'id'             => $v->id,
                'version_number' => $v->versionNumber,
                'change_summary' => $v->changeSummary,
                'created_at'     => $v->createdAt,
                'created_by'     => $v->createdBy,
            ];
        }

        return $this->jsonSuccess($this->responseFactory, $data);
    }

    /**
     * Handles POST /api/v1/pdf/templates/{id}/versions/{versionId}/rollback
     */
    public function rollbackVersion(int $templateId, int $versionId, PermissionContext $context): ResponseInterface
    {
        $denied = $this->denyTemplatesAccess($context, true)
            ?? $this->authorizeTemplateRecord($templateId, $context, 'edit')
            ?? ($this->versionRepo === null
                ? $this->jsonError($this->responseFactory, 'Version repository unavailable.', 503)
                : null);
        if ($denied !== null || $this->versionRepo === null) {
            return $denied ?? $this->jsonError($this->responseFactory, 'Version repository unavailable.', 503);
        }

        try {
            $updated = $this->versionRepo->rollbackToVersion($templateId, $versionId, $context->actorUserId);

            return $this->jsonSuccess($this->responseFactory, [
                'status'   => 'restored',
                'template' => $updated->toArray(),
            ]);
        } catch (Exception $e) {
            error_log('[PdfApiController] rollbackVersion error: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'Template version rollback failed.', 400);
        }
    }

    /**
     * Handles GET /api/v1/pdf/generate/{templateId}/{recordId}
     */
    public function generate(
        ServerRequestInterface $request,
        int $templateId,
        int $recordId,
        PermissionContext $context
    ): ResponseInterface {
        $module = strtolower(trim((string) ($request->getQueryParams()['module'] ?? 'tickets')));
        $authErr = $this->authorizePdfGeneration($templateId, $module, $recordId, $context);
        if ($authErr !== null) {
            return $authErr;
        }

        try {
            $result = $this->generator->generateForRecord(
                $templateId,
                $module,
                $recordId,
                ['id' => $context->actorUserId],
                [
                    'permission_context' => $context,
                    'permission_guard'   => $this->permissionGuard,
                ]
            );

            return $this->jsonSuccess($this->responseFactory, [
                'filename'          => $result['filename'],
                'download_url'      => sprintf('/pdf/download/%d/%d?module=%s', $templateId, $recordId, $module),
                'verification_hash' => $result['verification_hash'] ?? null,
                'checksum_sha256'   => $result['checksum_sha256'] ?? null,
                'status'            => 'generated',
            ]);
        } catch (Exception $e) {
            error_log('[PdfApiController] generate error: ' . $e->getMessage());

            return $this->jsonError($this->responseFactory, 'PDF generation failed.', 400);
        }
    }

    private function authorizePdfGeneration(
        int $templateId,
        string $module,
        int $recordId,
        PermissionContext $context
    ): ?ResponseInterface {
        $preErr = match (true) {
            preg_match(self::MODULE_NAME_PATTERN, $module) !== 1 =>
                $this->jsonError($this->responseFactory, self::ERR_INVALID_MODULE, 400),
            !$context->isAuthenticated() =>
                $this->jsonError($this->responseFactory, 'Authentication required.', 401),
            $this->permissionGuard === null || !$this->permissionGuard->canAction($context, 'export_pdf', $module) =>
                $this->jsonError($this->responseFactory, 'Permission denied for PDF export action.', 403),
            default => null,
        };
        if ($preErr !== null) {
            return $preErr;
        }

        return $this->authorizeTemplateRecord($templateId, $context, 'read', $module)
            ?? ($this->canReadRecord($module, $recordId, $context)
                ? null
                : $this->jsonError($this->responseFactory, 'Permission denied for the target record.', 403));
    }

    private function authorizeTemplateRecord(
        int $templateId,
        PermissionContext $context,
        string $operation,
        ?string $expectedModule = null
    ): ?ResponseInterface {
        $template = $this->repository->findById($templateId);
        if ($template === null) {
            return $this->jsonError($this->responseFactory, self::ERR_TEMPLATE_NOT_FOUND, 404);
        }
        $tplModule = strtolower(trim($template->targetModule));
        $mismatch = $expectedModule !== null
            && $tplModule !== ''
            && $tplModule !== 'global'
            && $tplModule !== $expectedModule;
        if ($mismatch) {
            return $this->jsonError($this->responseFactory, 'Template does not match requested module.', 403);
        }

        $subject = array_merge($template->toArray(), [
            'module'         => self::TEMPLATES_MODULE,
            'module_name'    => self::TEMPLATES_MODULE,
            'special_access' => $template->recordStatus,
            'co_owners'      => $template->coOwners,
        ]);

        return ($this->permissionGuard !== null && $this->permissionGuard->canRecord($context, $subject, $operation))
            ? null
            : $this->jsonError($this->responseFactory, self::ERR_TEMPLATE_FORBIDDEN, 403);
    }

    /**
     * @param array<string, mixed> $tree
     * @return array<string, mixed>
     */
    private function filterVariableTreeByPermissions(array $tree, PermissionContext $ctx, string $module): array
    {
        if (!isset($tree['groups']) || !is_array($tree['groups']) || $this->permissionGuard === null) {
            return ['groups' => []];
        }
        $guard = $this->permissionGuard;
        foreach ($tree['groups'] as $idx => $group) {
            if (!is_array($group) || !isset($group['variables']) || !is_array($group['variables'])) {
                continue;
            }
            $tree['groups'][$idx]['variables'] = array_values(array_filter(
                $group['variables'],
                fn(mixed $var): bool => $this->isVariableReadable($guard, $ctx, $module, $var)
            ));
        }

        return $tree;
    }

    private function isVariableReadable(
        PermissionGuard $guard,
        PermissionContext $ctx,
        string $module,
        mixed $variable
    ): bool {
        if (!is_array($variable)) {
            return false;
        }
        $token = (string) ($variable['token'] ?? '');
        if (!str_starts_with($token, 'record.')) {
            return true;
        }
        $field = substr($token, 7);

        return $field !== ''
            && !TemplateVariableResolver::isSensitiveColumn($field)
            && $guard->canField($ctx, $module, $field, 'read');
    }

    private function canViewPdfModule(PermissionContext $context, string $targetView): bool
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            return false;
        }

        return $this->permissionGuard->canView($context, $targetView)
            || $this->permissionGuard->canView($context, self::TEMPLATES_MODULE);
    }

    private function resolveContext(ServerRequestInterface $request, ?PermissionContext $context): PermissionContext
    {
        if ($context !== null) {
            return $context;
        }
        $attr = $request->getAttribute('permission_context');
        if ($attr instanceof PermissionContext) {
            return $attr;
        }

        return ($this->contextFactory ?? new PermissionContextFactory())->createFromRequest($request);
    }

    private function denyTemplatesAccess(PermissionContext $context, bool $requiresWrite): ?ResponseInterface
    {
        return $this->authorizer->isAllowed(self::TEMPLATES_MODULE, $context, $requiresWrite)
            ? null
            : $this->jsonError($this->responseFactory, 'Permission denied for PDF templates module.', 403);
    }

    private function canReadRecord(string $module, int $recordId, PermissionContext $context): bool
    {
        try {
            $this->crudService->read($module, $recordId, $context);
        } catch (Exception $e) {
            error_log(sprintf(
                '[PdfApiController] record access denied for %s#%d: %s',
                $module,
                $recordId,
                $e->getMessage()
            ));

            return false;
        }

        return true;
    }
}
