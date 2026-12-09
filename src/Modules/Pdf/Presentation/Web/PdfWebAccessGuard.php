<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Pdf\Presentation\Web;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionContextFactory;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\UniversalCrudService;
use App\Core\Engine\Application\Service\UniversalCrudServiceInterface;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Application\Service\Contract\AdminTierContextServiceInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Pdf\Domain\Model\PdfTemplate;
use App\Modules\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use Exception;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Translator\TranslatorInterface;

/**
 * Enforces fail-closed authentication, CBAC action permissions, module-to-template affinity,
 * and record-level (`canRecord`) authorization for `PdfWebController`.
 */
final readonly class PdfWebAccessGuard
{
    public const string MODULE_PDF_TEMPLATES = 'pdf_templates';
    public const string MSG_TPL_NOT_FOUND = 'PDF template with specified ID does not exist.';
    private const string CONTENT_TYPE_PLAIN = 'text/plain; charset=utf-8';
    private const string MSG_AUTH_REQUIRED = 'Authentication is required.';
    private const string MSG_SERVICE_UNAVAILABLE = 'Permission verification service is unavailable.';
    private const string MSG_TEMPLATE_FORBIDDEN = 'Permission denied for the requested PDF template.';
    private const string MODULE_NAME_PATTERN = '/^[a-z0-9_]{1,64}$/';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?PdfTemplateRepositoryInterface $repository = null,
        private ?UniversalCrudServiceInterface $crudService = null,
        private ?PermissionContextFactory $contextFactory = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?AdminTierContextServiceInterface $tierContext = null,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    /** @return array{0: ?string, 1: string, 2: ?PdfTemplate, 3: ?ResponseInterface} */
    public function resolveAuthorizedTemplate(
        ?ServerRequestInterface $request,
        int $templateId,
        bool $requireEdit
    ): array {
        [$context, $guard, $authErr] = $this->authenticateAndResolveGuard($request);
        if ($authErr !== null || $context === null || $guard === null || $request === null) {
            return [null, '', null, $authErr ?? $this->plainTextResponse(self::MSG_SERVICE_UNAVAILABLE, 403)];
        }
        $moduleAllowed = $requireEdit
            ? $this->isTemplateEditAllowed($guard, $context)
            : ($guard->canView($context, self::MODULE_PDF_TEMPLATES)
                || $guard->canAction($context, 'edit', self::MODULE_PDF_TEMPLATES));
        if (!$moduleAllowed) {
            $msg = $requireEdit
                ? 'Permission denied to edit PDF templates.'
                : 'Permission denied to view PDF templates.';

            return [null, '', null, $this->plainTextResponse($msg, 403)];
        }

        return $this->fetchAndVerifyTemplateRecord($request, $context, $guard, $templateId, $requireEdit);
    }

    /**
     * @param list<int>    $recordIds
     * @param list<string> $requiredActions
     */
    public function checkExportPermission(
        ServerRequestInterface $request,
        string $module,
        array $recordIds,
        array $requiredActions,
        ?int $templateId = null
    ): ?ResponseInterface {
        [$context, $guard, $authErr] = $this->authenticateAndResolveGuard($request);
        if ($authErr !== null || $context === null || $guard === null) {
            return $authErr ?? $this->plainTextResponse(self::MSG_SERVICE_UNAVAILABLE, 403);
        }
        $actionOrTplErr = $this->validateModuleActionsAndTemplate(
            $module,
            $requiredActions,
            $templateId,
            $context,
            $guard
        );
        if ($actionOrTplErr !== null) {
            return $actionOrTplErr;
        }

        return $this->areRecordsReadable($recordIds, $module, $context, $guard)
            ? null
            : $this->plainTextResponse('Permission denied for the requested record.', 403);
    }

    /**
     * Filters active templates for `$module` down to those the authenticated actor is permitted to read.
     *
     * @param list<PdfTemplate> $templates
     * @return list<PdfTemplate>
     */
    public function filterReadableTemplates(
        ServerRequestInterface $request,
        string $module,
        array $templates
    ): array {
        [$context, $guard, $authErr] = $this->authenticateAndResolveGuard($request);
        if ($authErr !== null || $context === null || $guard === null) {
            return [];
        }
        $cleanModule = strtolower(trim($module));
        $allowed = [];
        foreach ($templates as $template) {
            $tplModule = strtolower(trim($template->targetModule));
            $matches = $tplModule === '' || $tplModule === 'global' || $tplModule === $cleanModule;
            if ($matches && $guard->canRecord($context, $this->buildTemplateRecordSubject($template), 'read')) {
                $allowed[] = $template;
            }
        }

        return $allowed;
    }

    public function plainTextResponse(string $message, int $status): ResponseInterface
    {
        $response = $this->responseFactory->createResponse($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE_PLAIN);
        $response->getBody()->write($message);

        return $response;
    }

    public function translate(string $key, string $default): string
    {
        if ($this->translator === null) {
            return $default;
        }
        $translated = $this->translator->translate($key, [], 'app');

        return ($translated !== '' && $translated !== $key) ? $translated : $default;
    }

    /** @param list<string> $requiredActions */
    private function validateModuleActionsAndTemplate(
        string $module,
        array $requiredActions,
        ?int $templateId,
        PermissionContext $context,
        PermissionGuard $guard
    ): ?ResponseInterface {
        if (preg_match(self::MODULE_NAME_PATTERN, $module) !== 1) {
            return $this->plainTextResponse('Invalid module name.', 400);
        }
        foreach ($requiredActions as $action) {
            if (!$guard->canAction($context, $action, $module)) {
                return $this->plainTextResponse('Permission denied for PDF action.', 403);
            }
        }

        return $templateId !== null
            ? $this->verifyTemplateForExport($templateId, $module, $context, $guard)
            : null;
    }

    private function verifyTemplateForExport(
        int $templateId,
        string $module,
        PermissionContext $context,
        PermissionGuard $guard
    ): ?ResponseInterface {
        if ($this->repository === null) {
            return $this->plainTextResponse(self::MSG_SERVICE_UNAVAILABLE, 403);
        }

        $template = $this->repository->findById($templateId);
        if ($template === null) {
            return $this->plainTextResponse(self::MSG_TPL_NOT_FOUND, 404);
        }
        $tplModule = strtolower(trim($template->targetModule));
        $moduleMismatch = $tplModule !== '' && $tplModule !== 'global' && $tplModule !== $module;
        $errorMsg = null;
        if ($moduleMismatch) {
            $errorMsg = 'PDF template does not belong to the requested module.';
        } elseif (!$guard->canRecord($context, $this->buildTemplateRecordSubject($template), 'read')) {
            $errorMsg = self::MSG_TEMPLATE_FORBIDDEN;
        }

        return $errorMsg !== null ? $this->plainTextResponse($errorMsg, 403) : null;
    }

    /** @return array{0: ?string, 1: string, 2: ?PdfTemplate, 3: ?ResponseInterface} */
    private function fetchAndVerifyTemplateRecord(
        ServerRequestInterface $request,
        PermissionContext $context,
        PermissionGuard $guard,
        int $templateId,
        bool $requireEdit
    ): array {
        [$prefixOverride, $tierQuerySuffix] = $this->resolveTierOverride($request, $context);
        $template = $this->repository?->findById($templateId, $prefixOverride);
        if ($template === null || ($requireEdit && $this->repository === null)) {
            return [$prefixOverride, $tierQuerySuffix, null, $this->plainTextResponse(self::MSG_TPL_NOT_FOUND, 404)];
        }
        $recordSubject = $this->buildTemplateRecordSubject($template);
        $recordOp = $requireEdit ? 'edit' : 'read';

        return $guard->canRecord($context, $recordSubject, $recordOp)
            ? [$prefixOverride, $tierQuerySuffix, $template, null]
            : [
                $prefixOverride,
                $tierQuerySuffix,
                null,
                $this->plainTextResponse(self::MSG_TEMPLATE_FORBIDDEN, 403),
            ];
    }

    /** @return array<string, mixed> */
    private function buildTemplateRecordSubject(PdfTemplate $template): array
    {
        return array_merge($template->toArray(), [
            'module'         => self::MODULE_PDF_TEMPLATES,
            'module_name'    => self::MODULE_PDF_TEMPLATES,
            'special_access' => $template->recordStatus,
            'co_owners'      => $template->coOwners,
        ]);
    }

    /** @param list<int> $recordIds */
    private function areRecordsReadable(
        array $recordIds,
        string $module,
        PermissionContext $context,
        PermissionGuard $guard
    ): bool {
        if ($recordIds === []) {
            return true;
        }
        if ($this->crudService === null) {
            return false;
        }
        $readable = true;
        foreach ($recordIds as $rid) {
            try {
                $record = $this->crudService->read($module, $rid, $context);
                if (!$guard->canRecord($context, ['module_name' => $module, 'module' => $module] + $record, 'read')) {
                    $readable = false;
                    break;
                }
            } catch (Exception $e) {
                error_log('[PdfWebController] Record read denied: ' . $e->getMessage());
                $readable = false;
                break;
            }
        }

        return $readable;
    }

    /** @return array{0: ?PermissionContext, 1: ?PermissionGuard, 2: ?ResponseInterface} */
    private function authenticateAndResolveGuard(?ServerRequestInterface $request): array
    {
        $guard = $this->permissionGuard
            ?? ($this->crudService instanceof UniversalCrudService ? $this->crudService->getGuard() : null);
        $attr = $request?->getAttribute('permission_context');
        $hasContextSource = $attr instanceof PermissionContext || $this->contextFactory !== null;
        if ($request === null || !$hasContextSource || $guard === null) {
            return [null, null, $this->plainTextResponse(self::MSG_SERVICE_UNAVAILABLE, 403)];
        }
        $context = $attr instanceof PermissionContext
            ? $attr
            : $this->contextFactory->createFromRequest($request);
        if (!$context->isAuthenticated()) {
            $msg = $this->translate('pdf.error.auth_required', self::MSG_AUTH_REQUIRED);

            return [null, null, $this->plainTextResponse($msg, 401)];
        }

        return [$context, $guard, null];
    }

    private function isTemplateEditAllowed(PermissionGuard $guard, PermissionContext $context): bool
    {
        if (!$this->crudService instanceof UniversalCrudService) {
            return $guard->canAction($context, 'edit', self::MODULE_PDF_TEMPLATES);
        }
        try {
            $modMeta = $this->crudService->getMetadataRepository()->findModule(self::MODULE_PDF_TEMPLATES);
            $guard->assertWriteAccess($modMeta, $context);

            return true;
        } catch (Exception $e) {
            error_log('[PdfWebController] Template edit access denied: ' . $e->getMessage());

            return false;
        }
    }

    /** @return array{0: ?string, 1: string} */
    private function resolveTierOverride(ServerRequestInterface $request, PermissionContext $ctx): array
    {
        if ($ctx->actorTierId !== AppTier::panel()->tierId()) {
            return [AppTier::tryFromTierId($ctx->actorTierId)?->prefix(), ''];
        }
        $query = $request->getQueryParams();
        $rawTier = $query['tier'] ?? $query['level'] ?? null;
        $explicitTier = (is_string($rawTier) && trim($rawTier) !== '') ? AppTier::tryFromProfile(trim($rawTier)) : null;
        if ($explicitTier !== null) {
            return [$explicitTier->prefix(), '?tier=' . rawurlencode($explicitTier->folderName())];
        }
        $activeTier = $this->tierContext?->getActiveTier($request);
        $suffix = ($activeTier !== null && $activeTier !== AppTier::panel())
            ? '?tier=' . rawurlencode($activeTier->folderName())
            : '';

        return [$activeTier?->prefix(), $suffix];
    }
}
