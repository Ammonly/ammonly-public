<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Application\Service\Compose;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\{Application\Security\PermissionGuard, Domain\Model\PermissionContext};
use App\Core\Security\Sanitizer\{GlobalInputSanitizer, HtmlSanitizerService};
use App\Core\Security\Validation\FileValidatorService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Template\Application\Service\TemplateVariableResolverInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentFileValidator;
use App\Modules\Workspace\Desk\Emails\Application\Service\WebmailAuthServiceInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Model\UserMailbox;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\MailTemplateRepositoryInterface;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailRecipientLookupRepositoryInterface;
use App\Modules\Panel\System\Pdf\Application\Service\PdfExportAccessPolicy;
use App\Modules\Panel\System\Pdf\Application\Service\PdfGeneratorServiceInterface;
use App\Modules\Panel\System\Pdf\Domain\Repository\PdfTemplateRepositoryInterface;
use App\Shared\Infrastructure\Filesystem\{SafeDirectory, SafeFile};
use App\Shared\Utils\JsonArrayHelper;
use Exception;
use InvalidArgumentException;
use Psr\Http\Message\{ServerRequestInterface, UploadedFileInterface};

/** Handles staging, preloading, and persisting attachments for webmail compose. */
readonly class WebmailAttachmentStagingService
{
    private ?PermissionGuard $permissionGuard;
    private FileValidatorService|DocumentFileValidator|null $fileValidator;
    private ?MailTemplateRepositoryInterface $mailTemplateRepo;
    private PdfExportAccessPolicy $pdfAccessPolicy;

    public function __construct(
        private MailRepositoryInterface|WebmailAuthServiceInterface|null $mailRepo = null,
        private ?PdfGeneratorServiceInterface $pdfGenerator = null,
        private ?PdfTemplateRepositoryInterface $pdfTemplateRepo = null,
        private ?WebmailRecipientLookupRepositoryInterface $recipientRepo = null,
        private ?TemplateVariableResolverInterface $variableResolver = null,
        private ?string $stagingBaseDir = null,
        mixed ...$extraDeps
    ) {
        $guard = $extraDeps['permissionGuard'] ?? ($extraDeps[0] ?? null);
        $this->permissionGuard = $guard instanceof PermissionGuard ? $guard : null;
        $val = $extraDeps['fileValidator'] ?? ($extraDeps[1] ?? null);
        $this->fileValidator = ($val instanceof FileValidatorService || $val instanceof DocumentFileValidator)
            ? $val
            : null;
        $tplRepo = $extraDeps['mailTemplateRepo'] ?? ($extraDeps[2] ?? null);
        $this->mailTemplateRepo = $tplRepo instanceof MailTemplateRepositoryInterface ? $tplRepo : null;
        $policy = $extraDeps['pdfAccessPolicy'] ?? ($extraDeps[3] ?? null);
        $this->pdfAccessPolicy = $policy instanceof PdfExportAccessPolicy ? $policy : new PdfExportAccessPolicy();
    }

    private const string EXT_META = '.meta';
    private const string EXT_BIN = '.bin';
    private const string MIME_PDF = 'application/pdf';
    private const int STAGING_TTL_SECONDS = 3600;

    /** @return array{token: string, filename: string, size_formatted: string} */
    public function stageFile(
        string $token, string $filename, string $mimeType, string $content, ?int $userId = null
    ): array {
        if (!preg_match('/^[a-zA-Z0-9_\-]{8,64}$/', $token)) {
            throw new InvalidArgumentException('Invalid staging token format. Expected safe alphanumeric string.');
        }
        $cleanFilename = GlobalInputSanitizer::sanitizeFilename($filename);
        $tempDir = $this->resolveTierStagingDir();
        SafeDirectory::ensure($tempDir, 0700);
        $metaFile = $tempDir . DIRECTORY_SEPARATOR . $token . self::EXT_META;
        $binFile = $tempDir . DIRECTORY_SEPARATOR . $token . self::EXT_BIN;
        SafeFile::write($metaFile, json_encode([
            'filename' => $cleanFilename, 'mimeType' => $mimeType,
            'user_id' => $userId, 'expires_at' => time() + self::STAGING_TTL_SECONDS,
        ], JSON_THROW_ON_ERROR));
        SafeFile::write($binFile, $content);
        if (DIRECTORY_SEPARATOR === '/') {
            chmod($metaFile, 0600);
            chmod($binFile, 0600);
        }
        $bytes = strlen($content);
        $fmt = $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024, 1) . ' KB';
        return ['token' => $token, 'filename' => $cleanFilename, 'size_formatted' => $fmt];
    }

    /** @param array<string, mixed> $body @return list<array{filename: string, content: string, mimeType: string}> */
    public function extractPreloadedAttachments(array $body, ?int $currentUserId = null): array
    {
        return $this->readStagedTokens($body, true, $currentUserId);
    }

    /** @param array<string, mixed> $body @return list<array{filename: string, content: string, mimeType: string}> */
    public function peekPreloadedAttachments(array $body, ?int $currentUserId = null): array
    {
        return $this->readStagedTokens($body, false, $currentUserId);
    }

    /** @param array<string, mixed> $body */
    public function purgePreloadedAttachments(array $body, ?int $currentUserId = null): void
    {
        $tempDir = $this->resolveTierStagingDir();
        foreach ((array) ($body['preloaded_attachment_tokens'] ?? []) as $token) {
            if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
                continue;
            }
            $metaFile = $tempDir . DIRECTORY_SEPARATOR . $token . self::EXT_META;
            if (is_file($metaFile) && !$this->isStagedOwnerMatch(
                JsonArrayHelper::decode((string) file_get_contents($metaFile)),
                $currentUserId
            )) {
                continue;
            }
            SafeFile::remove($metaFile);
            SafeFile::remove($tempDir . DIRECTORY_SEPARATOR . $token . self::EXT_BIN);
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return list<array{filename: string, content: string, mimeType: string}>
     */
    private function readStagedTokens(array $body, bool $removeAfterRead, ?int $currentUserId = null): array
    {
        $attachments = [];
        $tempDir = $this->resolveTierStagingDir();
        $now = time();
        foreach ((array) ($body['preloaded_attachment_tokens'] ?? []) as $token) {
            if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
                continue;
            }
            $metaFile = $tempDir . DIRECTORY_SEPARATOR . $token . self::EXT_META;
            $binFile = $tempDir . DIRECTORY_SEPARATOR . $token . self::EXT_BIN;
            if (!is_file($metaFile) || !is_file($binFile)) {
                continue;
            }
            $meta = JsonArrayHelper::decode((string) file_get_contents($metaFile));
            if ((int) ($meta['expires_at'] ?? 0) > 0 && (int) $meta['expires_at'] < $now) {
                SafeFile::remove($metaFile);
                SafeFile::remove($binFile);
                continue;
            }
            if (!$this->isStagedOwnerMatch($meta, $currentUserId) || empty($meta)) {
                continue;
            }
            $attachments[] = [
                'filename' => (string) ($meta['filename'] ?? 'document.pdf'),
                'content'  => (string) file_get_contents($binFile),
                'mimeType' => (string) ($meta['mimeType'] ?? self::MIME_PDF),
            ];
            if ($removeAfterRead) {
                SafeFile::remove($metaFile);
                SafeFile::remove($binFile);
            }
        }
        return $attachments;
    }

    /** @param array<string, mixed> $meta */
    private function isStagedOwnerMatch(array $meta, ?int $currentUserId): bool
    {
        $stagedOwner = isset($meta['user_id']) ? (int) $meta['user_id'] : 0;

        return $stagedOwner > 0 && $currentUserId !== null && $currentUserId > 0 && $stagedOwner === $currentUserId;
    }

    /** @return list<array{filename: string, content: string, mimeType: string}> */
    public function extractUploadedAttachments(ServerRequestInterface $request): array
    {
        $attachments = [];
        $files = $request->getUploadedFiles()['attachments'] ?? [];
        $fileList = is_array($files) ? $files : [$files];
        $validator = $this->fileValidator ?? new FileValidatorService();
        $maxUploadBytes = RuntimeSettingResolver::getInt('mail.max_attachment_size_mb', null, null, 250) * 1048576;
        $blockedExtensions = RuntimeSettingResolver::getStringList('mail.blocked_attachment_extensions');

        foreach ($fileList as $file) {
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                continue;
            }
            $cleanFilename = GlobalInputSanitizer::sanitizeFilename($file->getClientFilename() ?? 'attachment.bin');
            $ext = strtolower(pathinfo($cleanFilename, PATHINFO_EXTENSION));
            if ($ext !== '' && in_array($ext, $blockedExtensions, true)) {
                throw new InvalidArgumentException('Executable attachment extension is forbidden.');
            }
            $content = (string) $file->getStream();
            if (strlen($content) > $maxUploadBytes) {
                throw new InvalidArgumentException('Uploaded attachment exceeds maximum allowed size.');
            }
            $attachments[] = [
                'filename' => $cleanFilename,
                'content'  => $this->validateAndSanitizeBinaryContent($validator, $content, $cleanFilename),
                'mimeType' => $file->getClientMediaType() ?? 'application/octet-stream',
            ];
        }

        return $attachments;
    }

    private function validateAndSanitizeBinaryContent(
        FileValidatorService|DocumentFileValidator $validator,
        string $content,
        string $cleanFilename
    ): string {
        $tempDir = $this->resolveTierStagingDir();
        SafeDirectory::ensure($tempDir, 0700);
        $tempPath = $tempDir . DIRECTORY_SEPARATOR . 'upl_' . bin2hex(random_bytes(12));
        SafeFile::write($tempPath, $content);
        if (DIRECTORY_SEPARATOR === '/') {
            chmod($tempPath, 0600);
        }
        try {
            $validator->validateMagicBytesAndSanitize($tempPath, $cleanFilename);
            return (string) file_get_contents($tempPath);
        } finally {
            SafeFile::remove($tempPath);
        }
    }

    /** @param array<string, mixed> $body */
    public function saveOutboundEmailRecord(
        int $userId,
        int $mailboxId,
        UserMailbox $activeMbox,
        array $body,
        ?string $messageId,
        ?PermissionContext $permContext = null
    ): void {
        $toAddresses = array_values(array_filter(array_map('trim', explode(',', (string) ($body['to'] ?? '')))));
        $subject = GlobalInputSanitizer::sanitizeString((string) ($body['subject'] ?? ''));
        $rawHtmlBody = (string) ($body['body_html'] ?? '');
        $htmlBody = $rawHtmlBody !== '' ? HtmlSanitizerService::sanitizeOutgoingEmail($rawHtmlBody) : '';
        $textBody = GlobalInputSanitizer::sanitizeString((string) ($body['body_text'] ?? ''));
        $ticketId = (int) ($body['ticket_id'] ?? 0);
        if ($ticketId > 0 && !$this->isRecordReadAuthorized('tickets', $ticketId, $permContext)) {
            $ticketId = 0;
        }
        $ctxMod = strtolower(trim((string) ($body['context_module'] ?? '')));
        $ctxId = (int) ($body['context_record_id'] ?? 0);
        if ($ctxMod !== '' && $ctxId > 0 && !$this->isRecordReadAuthorized($ctxMod, $ctxId, $permContext)) {
            $ctxMod = '';
            $ctxId = 0;
        }
        $this->mailRepo?->recordOutboundEmail([
            'subject' => $subject, 'from_email' => $activeMbox->email, 'from_name' => $activeMbox->fromName,
            'to_email' => implode(', ', $toAddresses),
            'body_html' => $htmlBody !== '' ? $htmlBody : nl2br(htmlspecialchars($textBody)),
            'body_text' => $textBody !== '' ? $textBody : strip_tags($htmlBody),
            'message_id' => $messageId, 'mailbox_id' => $mailboxId,
            'ticket_id' => $ticketId > 0 ? $ticketId : null,
            'context_module' => $ctxMod, 'context_record_id' => $ctxId > 0 ? $ctxId : null,
            'owner' => $userId, 'created_by' => $userId,
        ]);
    }

    /** @return array<string, string>|null */
    public function generateAndStageRecordPdf(string $module, int $recordId, ?PermissionContext $ctx = null): ?array
    {
        return $this->generatePreloadedPdfAttachment($module, $recordId, $ctx);
    }

    /** @return array<string, string>|null */
    public function generatePreloadedPdfAttachment(
        string $module, int $recordId, ?PermissionContext $permContext = null
    ): ?array {
        $canExport = $this->pdfGenerator !== null
            && $this->pdfAccessPolicy->canExportModule($permContext, $this->permissionGuard, $module, ['export_pdf'])
            && $this->isRecordReadAuthorized($module, $recordId, $permContext);
        $template = $canExport ? $this->findFirstReadableTemplate($module, $permContext) : null;
        if ($template === null) {
            return null;
        }
        try {
            $userMeta = ($permContext !== null && $permContext->actorUserId > 0)
                ? ['id' => $permContext->actorUserId]
                : null;
            $pdf = $this->pdfGenerator->generateForRecord($template->id, $module, $recordId, $userMeta, [
                'permission_context' => $permContext,
                'permission_guard'   => $this->permissionGuard,
            ]);
            return $this->stageFile(
                bin2hex(random_bytes(16)), (string) ($pdf['filename'] ?? "{$module}_{$recordId}.pdf"),
                (string) ($pdf['mime_type'] ?? 'application/pdf'), (string) ($pdf['content'] ?? ''),
                $permContext?->actorUserId
            );
        } catch (Exception $e) {
            error_log('[WebmailAttachmentStagingService] PDF generation failed: ' . $e->getMessage());
            return null;
        }
    }

    private function findFirstReadableTemplate(string $module, ?PermissionContext $permContext): ?object
    {
        $templates = $this->pdfTemplateRepo !== null ? $this->pdfTemplateRepo->findAllActiveByModule($module) : [];

        return $this->pdfAccessPolicy->findFirstReadableTemplate(
            $permContext, $this->permissionGuard, $module, $templates
        );
    }

    /** @return array{to: string, subject: string, body: string} */
    public function resolveModuleRecordPrefill(
        string $module, int $recordId, ?PermissionContext $permContext = null
    ): array {
        $empty = ['to' => '', 'subject' => '', 'body' => ''];
        if (
            $this->variableResolver === null || $this->permissionGuard === null
            || $permContext === null || !$permContext->isAuthenticated()
            || !$this->permissionGuard->canView($permContext, $module, $module)
        ) {
            return $empty;
        }
        try {
            $context = $this->variableResolver->resolveContext(
                $module, $recordId, [], null, $permContext, $this->permissionGuard
            );
            $record = is_array($context['record'] ?? null) ? $context['record'] : [];
            if ($this->isLoadedRecordReadable($record, $module, $permContext, $this->permissionGuard, false)) {
                $lookup = new WebmailTemplateLookupService(
                    $this->mailTemplateRepo, $this->variableResolver, $this->permissionGuard
                );
                return $lookup->buildRecordSharePrefill($module, $recordId, $record, $permContext);
            }
        } catch (Exception $e) {
            error_log('[WebmailAttachmentStagingService] Record prefill resolution failed: ' . $e->getMessage());
        }
        return $empty;
    }

    /** @param list<int> $recordIds @return list<string> */
    public function resolveBulkModuleEmails(
        string $module, array $recordIds, ?PermissionContext $permContext = null
    ): array {
        if (
            $this->recipientRepo === null || $recordIds === [] || $this->permissionGuard === null
            || $permContext === null || !$permContext->isAuthenticated()
            || !$this->permissionGuard->canView($permContext, $module, $module)
        ) {
            return [];
        }
        return $this->recipientRepo->resolveBulkModuleEmails($module, $recordIds, $permContext);
    }

    private function isRecordReadAuthorized(string $module, int $recordId, ?PermissionContext $permContext): bool
    {
        if (
            $this->permissionGuard === null || $this->variableResolver === null
            || $permContext === null || !$permContext->isAuthenticated()
            || !$this->permissionGuard->canView($permContext, $module, $module)
        ) {
            return false;
        }
        $authorized = false;
        try {
            $context = $this->variableResolver->resolveContext(
                $module, $recordId, [], null, $permContext, $this->permissionGuard
            );
            $record = is_array($context['record'] ?? null) ? $context['record'] : [];
            $authorized = $this->isLoadedRecordReadable($record, $module, $permContext, $this->permissionGuard, true);
        } catch (Exception $e) {
            error_log('[WebmailAttachmentStagingService] Record authorization check failed: ' . $e->getMessage());
        }

        return $authorized;
    }

    /** @param array<string, mixed> $record */
    private function isLoadedRecordReadable(
        array $record, string $module, PermissionContext $permContext, PermissionGuard $guard, bool $requireNonEmpty
    ): bool {
        $inactive = isset($record['special_access']) && (int) $record['special_access'] !== 1;
        if (($requireNonEmpty && $record === []) || $inactive) {
            return false;
        }
        return $record !== [] && $guard->canRecord($permContext, $record + ['module_name' => $module], 'read');
    }

    private function resolveTierStagingDir(): string
    {
        $baseDir = $this->stagingBaseDir ?? (dirname(__DIR__, 8) . '/storage/runtime/webmail_staging');
        return rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . (new TierPrefixResolver())->resolveTier()->value;
    }
}
