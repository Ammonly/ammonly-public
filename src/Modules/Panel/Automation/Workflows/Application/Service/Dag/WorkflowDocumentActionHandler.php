<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Application\Service\Dag;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Application\Service\TierStoragePathResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;
use App\Modules\Panel\Automation\Workflows\Infrastructure\Repository\SqlWorkflowDomainActionRepository;
use App\Modules\Panel\System\Pdf\Application\Service\PdfFilenameGenerator;
use PDO;

/**
 * Handles workflow PDF document generation, archiving to Documents, and email attachments
 * using `TierStoragePathResolver`, `#21 mail_smtp`, `#22 mail_templates`, and actor ownership.
 *
 * @package App\Modules\Panel\Automation\Workflows\Application\Service\Dag
 */
final readonly class WorkflowDocumentActionHandler
{
    private string $tablePrefix;
    private SqlWorkflowDomainActionRepository $repository;
    private TierStoragePathResolver $storagePathResolver;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlWorkflowDomainActionRepository $repository = null,
        ?TierStoragePathResolver $storagePathResolver = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->repository = $repository ?? new SqlWorkflowDomainActionRepository($this->pdo, $this->tablePrefix);
        $this->storagePathResolver = $storagePathResolver ?? new TierStoragePathResolver();
    }

    /**
     * Executes automatic PDF generation and registers document verification hash.
     *
     * @param array<string, mixed> $params
     */
    public function executeActionGeneratePdf(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        $recordId = $execContext->recordId ?? (int) ($execContext->currentData['id'] ?? 0);
        $module = $execContext->moduleName;
        $tplId = max(1, (int) ($params['template_id'] ?? 1));
        $actorId = $this->resolveActorId($execContext);

        $docHash = bin2hex(random_bytes(16));
        $checksum = hash('sha256', $module . '_' . $recordId . '_' . time() . '_' . $docHash);
        $rawPattern = trim((string) ($params['filename_pattern']
            ?? ($this->repository->findPdfTemplateFilenamePattern($tplId) ?? '')));
        $fileName = (new PdfFilenameGenerator())->generate(
            $module,
            $recordId,
            $execContext->currentData,
            $rawPattern !== '' ? $rawPattern : null,
            $this->pdo,
            $this->tablePrefix
        );
        $tier = AppTier::tryFromPrefix($this->tablePrefix) ?? $this->storagePathResolver->resolveTier();
        $docsRoot = ltrim($this->storagePathResolver->getDocumentsPath('', null, $tier), '/');
        $storagePath = $docsRoot . '/pdf/' . $fileName;

        $this->repository->persistPdfVerificationRecord(
            $docHash,
            $tplId,
            $module,
            $recordId,
            $fileName,
            $checksum,
            $actorId
        );

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'pdf_generated_path'    => $storagePath,
            'pdf_filename'          => $fileName,
            'pdf_verification_hash' => $docHash,
            'pdf_sha256'            => $checksum,
        ]));
    }

    /**
     * Generates PDF document and enqueues transactional email with the PDF attached via `#22 mail_templates`.
     *
     * @param array<string, mixed> $params
     */
    public function executeActionSendEmailWithPdf(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        if (empty($execContext->currentData['pdf_generated_path'])) {
            $execContext = $this->executeActionGeneratePdf($execContext, $params);
        }

        $recipientEmail = (string) ($execContext->currentData['email']
            ?? ($execContext->currentData['from_email'] ?? ($params['recipient_email'] ?? '')));
        if ($recipientEmail === '' || filter_var($recipientEmail, FILTER_VALIDATE_EMAIL) === false) {
            return $execContext;
        }
        if ($this->pdo === null) {
            return $execContext->withCurrentData(array_merge($execContext->currentData, [
                'pdf_mail_queued' => true,
            ]));
        }

        $recipientName = trim((string) ($execContext->currentData['contact_name'] ?? ''));
        $fileName = (string) ($execContext->currentData['pdf_filename'] ?? 'document.pdf');
        [$tplId, $smtpId, $subject, $bodyHtml] = $this->resolvePdfEmailContent(
            $execContext,
            $params,
            $recipientName,
            $fileName
        );
        $attachmentsJson = json_encode([
            [
                'path' => (string) ($execContext->currentData['pdf_generated_path'] ?? ''),
                'name' => $fileName,
            ],
        ], JSON_THROW_ON_ERROR);

        $queueId = $this->repository->enqueueMailRecord([
            'template_id'      => $tplId,
            'smtp_id'          => $smtpId,
            'recipient_email'  => $recipientEmail,
            'recipient_name'   => $recipientName,
            'subject'          => $subject,
            'body_html'        => $bodyHtml,
            'attachments_json' => $attachmentsJson,
            'actor_id'         => $this->resolveActorId($execContext),
        ]);

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'mail_queue_id'   => $queueId,
            'pdf_mail_queued' => $queueId !== null,
        ]));
    }

    /**
     * Archives generated PDF directly into the Documents module repository.
     *
     * @param array<string, mixed> $params
     */
    public function executeActionArchiveToDocuments(
        WorkflowExecutionContext $execContext,
        array $params
    ): WorkflowExecutionContext {
        if (empty($execContext->currentData['pdf_generated_path'])) {
            $execContext = $this->executeActionGeneratePdf($execContext, $params);
        }
        if ($this->pdo === null) {
            return $execContext->withCurrentData(array_merge($execContext->currentData, [
                'document_id' => null,
            ]));
        }

        $fileName = (string) ($execContext->currentData['pdf_filename'] ?? 'document.pdf');
        $docPath = (string) ($execContext->currentData['pdf_generated_path'] ?? '');
        $companyId = !empty($execContext->currentData['company_id'])
            ? (int) $execContext->currentData['company_id']
            : null;
        $contactId = !empty($execContext->currentData['contact_id'])
            ? (int) $execContext->currentData['contact_id']
            : null;
        $docId = $this->repository->insertArchivedDocument(
            (string) ($params['document_name'] ?? $fileName),
            $docPath,
            (string) ($params['description'] ?? 'Auto-archived by workflow automation engine'),
            $companyId,
            $contactId,
            $this->resolveActorId($execContext)
        );

        return $execContext->withCurrentData(array_merge($execContext->currentData, [
            'document_id' => $docId,
        ]));
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: ?int, 1: ?int, 2: string, 3: string}
     */
    private function resolvePdfEmailContent(
        WorkflowExecutionContext $execContext,
        array $params,
        string $recipientName,
        string $fileName
    ): array {
        $explicitTplId = isset($params['email_template_id']) && (int) $params['email_template_id'] > 0
            ? (int) $params['email_template_id']
            : null;
        $explicitSmtpId = isset($params['smtp_id']) && (int) $params['smtp_id'] > 0
            ? (int) $params['smtp_id']
            : null;
        $hasExplicitSubject = isset($params['subject']) && trim((string) $params['subject']) !== '';
        $hasExplicitBody = isset($params['body_html']) && trim((string) $params['body_html']) !== '';

        if ($hasExplicitSubject && $hasExplicitBody) {
            return [
                $explicitTplId,
                $explicitSmtpId,
                (string) $params['subject'],
                HtmlSanitizerService::sanitize((string) $params['body_html']),
            ];
        }

        $defaultLang = RuntimeSettingResolver::getString('default_locale', $this->pdo, $this->tablePrefix, 'en');
        $lang = (string) ($params['language_code'] ?? $execContext->currentData['language_code'] ?? $defaultLang);
        $tplCode = (string) ($params['template_code'] ?? 'WORKFLOW_PDF_DELIVERY');
        $tpl = $this->repository->getMailTemplateRepository()->resolveTemplateWithDefaults($tplCode, $lang);
        if ($tpl === null) {
            error_log(sprintf('[WorkflowDocumentActionHandler] Missing mail template code: %s', $tplCode));
            $tpl = ['id' => 0, 'smtp_id' => null, 'subject' => '', 'body_html' => '', 'body_text' => null];
        }
        $safeName = htmlspecialchars($recipientName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeFile = htmlspecialchars($fileName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $subject = $hasExplicitSubject
            ? (string) $params['subject']
            : strtr($tpl['subject'], [
                '{{ pdf_filename }}' => $fileName,
                '{{pdf_filename}}'   => $fileName,
                '{{ contact_name }}' => $recipientName,
            ]);
        $body = $hasExplicitBody
            ? HtmlSanitizerService::sanitize((string) $params['body_html'])
            : strtr($tpl['body_html'], [
                '{{ pdf_filename }}' => $safeFile,
                '{{pdf_filename}}'   => $safeFile,
                '{{ contact_name }}' => $safeName,
            ]);
        $tplId = $explicitTplId ?? ($tpl['id'] > 0 ? $tpl['id'] : null);

        return [$tplId, $explicitSmtpId ?? $tpl['smtp_id'], $subject, $body];
    }

    private function resolveActorId(WorkflowExecutionContext $execContext): int
    {
        return max(1, (int) ($execContext->actorUserId ?? $execContext->currentData['owner'] ?? 1));
    }
}
