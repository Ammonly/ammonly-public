<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Pdf\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Template\Application\Service\TemplateCompilerService;
use App\Core\Template\Application\Service\TemplateVariableResolverInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\ChromiumRendererDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\HtmlPrintRendererDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\MinimalBinaryPdfFallbackDriver;
use App\Modules\Panel\System\Pdf\Infrastructure\Driver\PdfRendererDriverInterface;
use App\Modules\Panel\System\Pdf\Infrastructure\Repository\SqlPdfMetadataLookupRepository;
use InvalidArgumentException;
use PDO;

/**
 * PDF Document Generator Orchestrator.
 *
 * Resolves record context, executes Twig template compilation, registers digital
 * verification records, and delegates PDF rendering to the configured driver.
 */
final class PdfGeneratorService implements PdfGeneratorServiceInterface
{
    private PdfRendererDriverInterface $driver;
    private ?PDO $pdo;

    public function __construct(
        private readonly PdfTemplateRepositoryInterface $repository,
        private readonly TemplateVariableResolverInterface $resolver,
        private readonly TemplateCompilerService $compiler,
        ?PdfRendererDriverInterface $driver = null,
        ?PDO $pdo = null,
        private readonly ?string $tablePrefix = null
    ) {
        $this->driver = $driver ?? new ChromiumRendererDriver(new MinimalBinaryPdfFallbackDriver());
        $this->pdo = $pdo ?? FallbackPdoResolver::resolveDefaultConnection();
    }

    /**
     * Generates a PDF document for a single record.
     *
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>      $options
     * @return array<string, string>
     */
    public function generateForRecord(
        int $templateId,
        string $moduleName,
        int $recordId,
        ?array $user = null,
        array $options = []
    ): array {
        $template = $this->repository->findById($templateId);
        if ($template === null) {
            throw new InvalidArgumentException("PDF Template ID {$templateId} not found.");
        }

        $verificationHash = (string) ($options['verification_hash'] ?? bin2hex(random_bytes(16)));
        $overrides = [
            'verification_hash'      => $verificationHash,
            'template_language_code' => $template->languageCode,
        ];
        [$permCtx, $permGuard, $driverOptions] = $this->extractPermissionScope($options);
        $context = $template->templateScope === 'list'
            ? $this->resolver->resolveListContext($moduleName, [$recordId], $user, $permCtx, $permGuard)
            : $this->resolver->resolveContext($moduleName, $recordId, $overrides, $user, $permCtx, $permGuard);

        [$bodyHtml, $headerHtml, $footerHtml] = $this->compileTemplateParts(
            $template,
            $moduleName,
            $recordId,
            $context,
        );
        $filename = $this->resolveOutputFilename(
            $moduleName,
            $recordId,
            $context,
            $template->filenamePattern,
            $options
        );

        $renderOptions = array_merge([
            'format'         => $template->pageFormat,
            'orientation'    => $template->pageOrientation,
            'margin_top'     => $template->marginTop,
            'margin_bottom'  => $template->marginBottom,
            'margin_left'    => $template->marginLeft,
            'margin_right'   => $template->marginRight,
            'watermark_text' => $template->watermarkText,
            'header_html'    => $headerHtml,
            'footer_html'    => $footerHtml,
            'css_styles'     => $template->cssStyles ?? '',
            'title'          => $template->name,
            'language_code'  => $template->languageCode,
        ], $driverOptions);

        $binary = $this->driver->renderPdf($bodyHtml, $renderOptions);
        $checksum = hash('sha256', $binary);

        $permCtx = $options['permission_context'] ?? null;
        $ctxUser = is_array($context['user'] ?? null) ? $context['user'] : [];
        $actorId = isset($user['id']) ? (int) $user['id'] : (int) ($ctxUser['id'] ?? 0);
        if ($actorId <= 0 && $permCtx instanceof \App\Core\Engine\Domain\Model\PermissionContext) {
            $actorId = $permCtx->actorUserId;
        }
        if ($this->pdo !== null && $actorId <= 0) {
            throw new \InvalidArgumentException('PDF generation requires a valid authenticated actor user ID.');
        }

        (new SqlPdfMetadataLookupRepository($this->pdo, $this->tablePrefix))->saveVerificationRecord(
            $verificationHash,
            $templateId,
            $moduleName,
            $recordId,
            $filename,
            $checksum,
            $actorId
        );

        return [
            'filename'          => $filename,
            'content'           => $binary,
            'mime_type'         => 'application/pdf',
            'verification_hash' => $verificationHash,
            'checksum_sha256'   => $checksum,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $options
     */
    private function resolveOutputFilename(
        string $moduleName,
        int $recordId,
        array $context,
        ?string $filenamePattern,
        array $options,
    ): string {
        if (!empty($options['filename'])) {
            $rawName = str_replace(["\r", "\n", "\0", '/', '\\'], '_', basename((string) $options['filename']));
            $filename = trim(preg_replace('/[^A-Za-z0-9._-]/', '_', $rawName) ?? 'document.pdf', '.');
            if ($filename === '') {
                $filename = 'document';
            }
        } else {
            $recordRow = is_array($context['record'] ?? null) ? $context['record'] : [];
            $filename = (new PdfFilenameGenerator())->generate(
                $moduleName,
                $recordId,
                $recordRow,
                $filenamePattern,
                $this->pdo,
                $this->tablePrefix
            );
        }

        return str_ends_with(strtolower($filename), '.pdf') ? $filename : ($filename . '.pdf');
    }

    /**
     * Generates a consolidated multi-record PDF document for bulk actions.
     *
     * @param array<int>                $recordIds
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>      $options
     * @return array<string, string>
     */
    public function generateBulk(
        int $templateId,
        string $moduleName,
        array $recordIds,
        ?array $user = null,
        array $options = []
    ): array {
        $template = $this->repository->findById($templateId);
        if ($template === null) {
            throw new InvalidArgumentException("PDF Template ID {$templateId} not found.");
        }
        if ($template->templateScope === 'record_only') {
            throw new InvalidArgumentException('PDF template is restricted to single-record export.');
        }

        [$permCtx, $permGuard, $driverOptions] = $this->extractPermissionScope($options);
        $headerHtml = '';
        $footerHtml = '';
        if ($template->templateScope === 'list' || $template->category === 'list') {
            $context = $this->resolver->resolveListContext($moduleName, $recordIds, $user, $permCtx, $permGuard);
            $fullBody = $this->compiler->render($template->bodyHtml, $context);
            $headerHtml = $template->headerHtml !== null
                ? $this->compiler->render($template->headerHtml, $context)
                : '';
            $footerHtml = $template->footerHtml !== null
                ? $this->compiler->render($template->footerHtml, $context)
                : '';
        } else {
            $aggregatedBodies = [];
            foreach ($recordIds as $recId) {
                $context = $this->resolver->resolveContext($moduleName, (int) $recId, [], $user, $permCtx, $permGuard);
                [$singleBody] = $this->compileTemplateParts($template, $moduleName, (int) $recId, $context);
                $aggregatedBodies[] = $singleBody;
            }
            $pageBreak = '<div class="pdf-page-break" style="page-break-after: always; break-after: page;"></div>';
            $fullBody = implode($pageBreak, $aggregatedBodies);
        }

        $renderOptions = array_merge([
            'format'         => $template->pageFormat,
            'orientation'    => $template->pageOrientation,
            'margin_top'     => $template->marginTop,
            'margin_bottom'  => $template->marginBottom,
            'margin_left'    => $template->marginLeft,
            'margin_right'   => $template->marginRight,
            'watermark_text' => $template->watermarkText,
            'header_html'    => $headerHtml,
            'footer_html'    => $footerHtml,
            'css_styles'     => $template->cssStyles ?? '',
            'title'          => 'Bulk print - ' . $template->name,
            'language_code'  => $template->languageCode,
        ], $driverOptions);

        $binary = $this->driver->renderPdf($fullBody, $renderOptions);

        return [
            'filename'  => 'bulk_' . $moduleName . '_' . date('Ymd_His') . '.pdf',
            'content'   => $binary,
            'mime_type' => 'application/pdf',
        ];
    }

    /**
     * Renders self-contained HTML preview for in-browser modal dialog.
     *
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>      $options
     */
    public function renderHtmlPreview(
        int $templateId,
        string $moduleName,
        int $recordId,
        ?array $user = null,
        array $options = []
    ): string {
        $template = $this->repository->findById($templateId);
        if ($template === null) {
            return '<div class="alert alert-danger">PDF template not found.</div>';
        }

        [$permCtx, $permGuard] = $this->extractPermissionScope($options);
        $overrides = ['template_language_code' => $template->languageCode];
        $context = ($template->templateScope === 'list' || $template->category === 'list')
            ? $this->resolver->resolveListContext($moduleName, [$recordId], $user, $permCtx, $permGuard)
            : $this->resolver->resolveContext($moduleName, $recordId, $overrides, $user, $permCtx, $permGuard);
        [$bodyHtml, $headerHtml, $footerHtml] = $this->compileTemplateParts(
            $template,
            $moduleName,
            $recordId,
            $context,
        );

        return (new HtmlPrintRendererDriver())->renderPdf($bodyHtml, [
            'format'         => $template->pageFormat,
            'orientation'    => $template->pageOrientation,
            'margin_top'     => $template->marginTop,
            'margin_bottom'  => $template->marginBottom,
            'margin_left'    => $template->marginLeft,
            'margin_right'   => $template->marginRight,
            'header_html'    => $headerHtml,
            'footer_html'    => $footerHtml,
            'css_styles'     => $template->cssStyles ?? '',
            'title'          => $template->name,
            'language_code'  => $template->languageCode,
        ]);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{0: ?PermissionContext, 1: ?PermissionGuard, 2: array<string, mixed>}
     */
    private function extractPermissionScope(array $options): array
    {
        $permCtx = ($options['permission_context'] ?? null) instanceof PermissionContext
            ? $options['permission_context']
            : null;
        $permGuard = ($options['permission_guard'] ?? null) instanceof PermissionGuard
            ? $options['permission_guard']
            : null;
        unset($options['permission_context'], $options['permission_guard']);

        return [$permCtx, $permGuard, $options];
    }

    /**
     * @param array<string, mixed> $context
     * @return array{0: string, 1: string, 2: string}
     */
    private function compileTemplateParts(
        object $template,
        string $moduleName,
        int $recordId,
        array $context
    ): array {
        $custom = \App\Core\Installer\Service\WorkspaceExtensionBridge::renderPdfTemplate(
            $template,
            $moduleName,
            $recordId,
            $context,
            $this->pdo,
            $this->tablePrefix
        );
        if (is_array($custom) && isset($custom['body_html']) && is_string($custom['body_html'])) {
            return [
                $custom['body_html'],
                isset($custom['header_html']) && is_string($custom['header_html']) ? $custom['header_html'] : '',
                isset($custom['footer_html']) && is_string($custom['footer_html']) ? $custom['footer_html'] : '',
            ];
        }

        /** @var \App\Modules\Panel\System\Pdf\Domain\Model\PdfTemplate $template */
        $body = $this->compiler->render($template->bodyHtml, $context);
        $header = $template->headerHtml !== null ? $this->compiler->render($template->headerHtml, $context) : '';
        $footer = $template->footerHtml !== null ? $this->compiler->render($template->footerHtml, $context) : '';

        return [$body, $header, $footer];
    }
}
