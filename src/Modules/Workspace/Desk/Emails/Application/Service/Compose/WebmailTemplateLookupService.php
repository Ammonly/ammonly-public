<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Compose;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Mail\Infrastructure\Repository\SqlSystemMailTemplateRepository;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Template\Application\Service\TemplateRowSecurityFilter;
use App\Core\Template\Application\Service\TemplateVariableResolverInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailTemplateRepositoryInterface;
use Exception;

/**
 * Service resolving and compiling email templates for the webmail composer.
 *
 * @package App\Modules\Workspace\Desk\Emails\Presentation\Htmx
 */
final readonly class WebmailTemplateLookupService
{
    private const string SHARE_TEMPLATE_CODE = 'DOCUMENT_EMAIL_SHARE';
    public function __construct(
        private ?MailTemplateRepositoryInterface $templateRepository = null,
        private ?TemplateVariableResolverInterface $variableResolver = null,
        private ?PermissionGuard $permissionGuard = null,
    ) {
    }

    /**
     * Finds active mail templates matching given module name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findActiveMailTemplatesForModule(
        string $module,
        ?PermissionContext $permContext = null
    ): array {
        if ($this->templateRepository === null) {
            return [];
        }

        if (
            $permContext !== null
            && $module !== ''
            && ($this->permissionGuard === null || !$this->permissionGuard->canView($permContext, $module, $module))
        ) {
            return [];
        }

        return $permContext !== null
            ? $this->templateRepository->findActiveByCategory($module, $permContext)
            : $this->templateRepository->findActiveByCategory($module);
    }

    /**
     * Returns all active email templates (#22 mail_templates) available in the current tier for the composer.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAvailableComposeTemplates(?PermissionContext $permContext = null): array
    {
        if ($this->templateRepository === null) {
            return [];
        }

        return $this->templateRepository->findActiveByCategory('', $permContext);
    }

    /**
     * Persists a sanitized Webmail Quick Response into `#22 mail_templates` after CBAC check.
     *
     * @return array{id: int, code: string, name: string, subject: string, body_html: string}|null
     */
    public function saveQuickComposeTemplate(
        string $name,
        string $subject,
        string $rawBodyHtml,
        int $actorUserId,
        ?PermissionContext $permContext = null,
    ): ?array {
        if (
            $actorUserId <= 0
            || $this->templateRepository === null
            || $permContext === null
            || !$permContext->isAuthenticated()
            || $this->permissionGuard === null
            || !$this->permissionGuard->canAction($permContext, 'create', 'mail_templates')
        ) {
            return null;
        }

        $sanitizedHtml = HtmlSanitizerService::sanitizeOutgoingEmail($rawBodyHtml);
        if (trim(strip_tags($sanitizedHtml)) === '' && !str_contains($sanitizedHtml, '<img')) {
            return null;
        }

        return $this->templateRepository->createQuickTemplate($name, $subject, $sanitizedHtml, $actorUserId);
    }

    /**
     * Finds single mail template by its ID enforcing the same owner scope as list queries.
     *
     * @return array<string, mixed>|null
     */
    public function findMailTemplateById(int $templateId, ?PermissionContext $permContext = null): ?array
    {
        if ($this->templateRepository === null) {
            return null;
        }

        $tpl = $permContext !== null
            ? $this->templateRepository->findById($templateId, null, $permContext)
            : $this->templateRepository->findById($templateId);
        $isActive = $tpl !== null && (!isset($tpl['special_access']) || (int) $tpl['special_access'] === 1);
        $isReadable = $isActive && ($permContext === null || $this->isTemplateReadableByActor($tpl, $permContext));

        return $isReadable ? $tpl : null;
    }

    /** @param array<string, mixed> $tpl */
    private function isTemplateReadableByActor(array $tpl, PermissionContext $permContext): bool
    {
        $owner = isset($tpl['owner']) ? (int) $tpl['owner'] : 0;
        $isPrivateQuick = strtolower(trim((string) ($tpl['category'] ?? ''))) === 'quick_response';
        if ($owner <= 0 || (!$permContext->ownerScopeEnabled && !$isPrivateQuick)) {
            return true;
        }
        if ($this->permissionGuard !== null) {
            return $this->permissionGuard->canRecord($permContext, $tpl + ['module_name' => 'mail_templates'], 'read');
        }

        return $permContext->actorUserId > 0 && $owner === $permContext->actorUserId;
    }

    /**
     * Resolves and compiles subject and body from template data if available,
     * enforcing module/record read access and rich-text HTML sanitization.
     *
     * @return array{0: string, 1: string} [subject, body]
     */
    public function compileTemplate(
        int $templateId,
        string $module,
        int $recordId,
        string $subject,
        string $replyBody,
        ?PermissionContext $permContext = null
    ): array {
        if ($templateId <= 0 || $this->templateRepository === null) {
            return [$subject, $replyBody !== '' ? HtmlSanitizerService::sanitizeOutgoingEmail($replyBody) : ''];
        }

        $tplData = $this->findMailTemplateById($templateId, $permContext);
        if ($tplData === null) {
            return [$subject, $replyBody !== '' ? HtmlSanitizerService::sanitizeOutgoingEmail($replyBody) : ''];
        }

        $tplSubject = (string) ($tplData['subject'] ?? '');
        $tplBody = (string) ($tplData['body_html'] ?? '');

        if ($module !== '' && $recordId > 0 && $this->variableResolver !== null) {
            [$tplSubject, $tplBody] = $this->compileWithRecordContext(
                $module,
                $recordId,
                $tplSubject,
                $tplBody,
                $permContext
            );
        }

        if ($tplSubject !== '') {
            $subject = $tplSubject;
        }
        if ($tplBody !== '') {
            $replyBody = HtmlSanitizerService::sanitizeOutgoingEmail($tplBody);
        } elseif ($replyBody !== '') {
            $replyBody = HtmlSanitizerService::sanitizeOutgoingEmail($replyBody);
        }

        return [$subject, $replyBody];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function compileWithRecordContext(
        string $module,
        int $recordId,
        string $tplSubject,
        string $tplBody,
        ?PermissionContext $permContext
    ): array {
        if (
            $this->permissionGuard === null
            || $permContext === null
            || !$permContext->isAuthenticated()
            || !$this->permissionGuard->canView($permContext, $module, $module)
        ) {
            return ['', ''];
        }

        try {
            $context = $this->variableResolver->resolveContext(
                $module,
                $recordId,
                [],
                null,
                $permContext,
                $this->permissionGuard
            );
            $record = is_array($context['record'] ?? null) ? $context['record'] : [];
            $isActive = !isset($record['special_access']) || (int) $record['special_access'] === 1;
            $canRead = $record !== []
                && $this->permissionGuard->canRecord($permContext, $record + ['module_name' => $module], 'read');
            if (!$isActive || !$canRead) {
                return ['', ''];
            }

            $compiler = new TemplateCompilerService();
            if ($tplSubject !== '') {
                $tplSubject = $compiler->render($tplSubject, $context);
            }
            if ($tplBody !== '') {
                $tplBody = $compiler->render($tplBody, $context);
            }
        } catch (Exception $e) {
            error_log('[WebmailTemplateLookupService] Template compilation: ' . $e->getMessage());
        }

        return [$tplSubject, $tplBody];
    }

    /**
     * Builds Webmail compose prefill payload for a record PDF share using `#22 DOCUMENT_EMAIL_SHARE`.
     *
     * @param array<string, mixed> $record
     * @return array{to: string, subject: string, body: string}
     */
    public function buildRecordSharePrefill(
        string $module,
        int $recordId,
        array $record,
        ?PermissionContext $permContext = null
    ): array {
        if ($permContext === null || !$permContext->isAuthenticated() || $this->permissionGuard === null) {
            return ['to' => '', 'subject' => '', 'body' => ''];
        }
        $safeRecord = TemplateRowSecurityFilter::filterRowFields(
            $record,
            $module,
            $permContext,
            $this->permissionGuard
        );
        $to = GlobalInputSanitizer::sanitizeString(
            (string) ($safeRecord['contact_email'] ?? $safeRecord['company_email'] ?? $safeRecord['email'] ?? '')
        );
        $companyName = GlobalInputSanitizer::sanitizeString((string) ($safeRecord['company_name'] ?? ''));
        $docLabel = $this->resolveDocumentLabel($module, $recordId, $safeRecord);
        $tpl = $this->resolveShareTemplate($module, $permContext);
        $compiler = new TemplateCompilerService();
        $vars = [
            'record'       => $safeRecord,
            'doc_label'    => $docLabel,
            'company_name' => $companyName,
            'module'       => $module,
            'record_id'    => $recordId,
        ];
        $subject = trim($compiler->render($tpl['subject'], $vars));
        $body = $compiler->render($tpl['body_html'], $vars);

        return [
            'to'      => $to,
            'subject' => GlobalInputSanitizer::sanitizeString($subject !== '' ? $subject : $docLabel),
            'body'    => HtmlSanitizerService::sanitizeOutgoingEmail($body),
        ];
    }

    /** @param array<string, mixed> $record */
    private function resolveDocumentLabel(string $module, int $recordId, array $record): string
    {
        $pdfDefaultsFile = dirname(__DIR__, 8) . '/config/pdf/defaults.php';
        $pdfDefaults = is_file($pdfDefaultsFile) ? require $pdfDefaultsFile : [];
        $labels = is_array($pdfDefaults['module_document_labels'] ?? null)
            ? $pdfDefaults['module_document_labels']
            : [];
        $spec = is_array($labels[$module] ?? null) ? $labels[$module] : null;
        if ($spec === null) {
            return ucfirst($module) . ' #' . $recordId;
        }
        $numField = (string) ($spec['number_field'] ?? '');
        $rawNum = ($numField !== '' && isset($record[$numField]) && trim((string) $record[$numField]) !== '')
            ? (string) $record[$numField]
            : '#' . $recordId;
        $prefixLabel = (string) ($spec['label'] ?? ucfirst($module));

        return trim($prefixLabel . ' ' . GlobalInputSanitizer::sanitizeString($rawNum));
    }

    /** @return array{subject: string, body_html: string} */
    private function resolveShareTemplate(string $module, ?PermissionContext $permContext): array
    {
        $dbFound = $this->findDbShareTemplate($module, $permContext);
        if ($dbFound !== null) {
            return $dbFound;
        }
        $locale = strtolower(substr(RuntimeSettingResolver::getString('default_locale', null, null, 'en'), 0, 2));
        $picked = SqlSystemMailTemplateRepository::resolveFallbackTemplate(self::SHARE_TEMPLATE_CODE, $locale) ?? [];

        return [
            'subject'   => (string) ($picked['subject'] ?? '{{ doc_label }}'),
            'body_html' => (string) ($picked['body_html'] ?? '{{ doc_label }}'),
        ];
    }

    /** @return array{subject: string, body_html: string}|null */
    private function findDbShareTemplate(string $module, ?PermissionContext $permContext): ?array
    {
        if ($this->templateRepository === null) {
            return null;
        }
        $candidates = array_merge(
            $this->templateRepository->findActiveByCategory($module, $permContext),
            $this->templateRepository->findActiveByCategory('system', $permContext)
        );
        foreach ($candidates as $row) {
            if (($row['code'] ?? '') === self::SHARE_TEMPLATE_CODE) {
                return [
                    'subject'   => (string) ($row['subject'] ?? ''),
                    'body_html' => (string) ($row['body_html'] ?? ''),
                ];
            }
        }

        return null;
    }
}
