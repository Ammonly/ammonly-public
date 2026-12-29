<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate;

/**
 * Application-layer CBAC policy for PDF export actions and template record ACLs.
 *
 * Shared across PDF web controllers, queue controllers, and Webmail compose attachment
 * staging so Application services never depend on Presentation guards.
 */
final readonly class PdfExportAccessPolicy
{
    public const string MODULE_PDF_TEMPLATES = 'pdf_templates';
    private const string MODULE_NAME_PATTERN = '/^[a-z0-9_]{1,64}$/';

    /**
     * Checks whether the authenticated actor holds every required action on `$module`.
     *
     * @param list<string> $requiredActions
     */
    public function canExportModule(
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        string $module,
        array $requiredActions = ['export_pdf']
    ): bool {
        $cleanModule = strtolower(trim($module));
        if (
            $context === null
            || $guard === null
            || !$context->isAuthenticated()
            || preg_match(self::MODULE_NAME_PATTERN, $cleanModule) !== 1
        ) {
            return false;
        }

        foreach ($requiredActions as $action) {
            if (!$guard->canAction($context, $action, $cleanModule)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks whether `$template` is active (`special_access === 1`), matches `$module`,
     * and passes `canRecord($context, $subject, 'read')`.
     */
    public function canReadTemplate(
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        object $template,
        string $module
    ): bool {
        if (
            !$template instanceof PdfTemplate
            || $context === null
            || $guard === null
            || !$context->isAuthenticated()
            || !$template->isActive
            || $template->recordStatus !== 1
            || !$this->isTemplateCompatibleWithModule($template, $module)
        ) {
            return false;
        }

        return $guard->canRecord($context, $this->buildTemplateRecordSubject($template), 'read');
    }

    /**
     * Filters templates down to active records compatible with `$module` that the actor can read.
     *
     * @param array<int, PdfTemplate> $templates
     * @return list<PdfTemplate>
     */
    public function filterReadableTemplates(
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        string $module,
        array $templates
    ): array {
        if ($context === null || $guard === null || !$context->isAuthenticated()) {
            return [];
        }

        $allowed = [];
        foreach ($templates as $template) {
            if ($this->canReadTemplate($context, $guard, $template, $module)) {
                $allowed[] = $template;
            }
        }

        return $allowed;
    }

    /**
     * Returns the first active template compatible with `$module` that the actor may read.
     *
     * @param array<int, PdfTemplate> $templates
     */
    public function findFirstReadableTemplate(
        ?PermissionContext $context,
        ?PermissionGuard $guard,
        string $module,
        array $templates
    ): ?PdfTemplate {
        $readable = $this->filterReadableTemplates($context, $guard, $module, $templates);

        return $readable[0] ?? null;
    }

    public function isTemplateCompatibleWithModule(PdfTemplate $template, string $module): bool
    {
        $cleanModule = strtolower(trim($module));
        $tplModule = strtolower(trim($template->targetModule));

        return $tplModule === '' || $tplModule === 'global' || $tplModule === $cleanModule;
    }

    /** @return array<string, mixed> */
    public function buildTemplateRecordSubject(PdfTemplate $template): array
    {
        $subject = $template->toArray();
        $subject['module'] = self::MODULE_PDF_TEMPLATES;
        $subject['module_name'] = self::MODULE_PDF_TEMPLATES;
        $subject['special_access'] = $template->recordStatus;
        $subject['co_owners'] = $template->coOwners;

        return $subject;
    }
}
