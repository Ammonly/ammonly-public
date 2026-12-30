<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Assistant\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Assistant\Application\Security\AiChatAttachmentSanitizer;
use App\Core\Assistant\Application\Security\AiOutputAndPromptSanitizer;
use App\Core\Assistant\Application\Security\AiSchemaPolicyGuard;
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Assistant\Domain\Model\AiHardPolicy;
use App\Core\Assistant\Domain\Model\AiIntegrationConfig;
use App\Core\Assistant\Domain\Model\LlmChatAttachment;
use App\Core\Assistant\Infrastructure\Repository\SqlAiChatAuditLogger;
use App\Core\Assistant\Infrastructure\Repository\SqlAiThreadAndProposalRepository;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\CostInvoiceIntakeOrchestrator;
use App\Modules\Workspace\Accounting\CostInvoices\Application\Service\PdfEmbeddedInvoiceExtractor;
use App\Modules\Workspace\Accounting\CostInvoices\Domain\ValueObject\ExtractedCostInvoiceDraft;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;

/**
 * Hybrid `Local-First -> AI API Fallback` purchase-invoice interceptor for AI Copilot chat on `workspace`.
 *
 * Parses structured invoice XML (`FA(1..3)`, `FA_RR(1)`, `Peppol UBL 2.1`, `UN/CEFACT CII`) and hybrid
 * `ZUGFeRD / Factur-X` PDFs deterministically in PHP (`0` LLM tokens), runs 4-layer deduplication, and
 * falls back to multimodal AI extraction ONLY for unstructured PDFs, scans, and photos.
 */
final readonly class AiCostInvoiceChatInterceptorService
{
    public const string VERIFIED_META_KEY = '_verified_import_meta';
    private const string MODULE_COST_INVOICES = 'cost_invoices';

    private const array PROPOSAL_FORM_KEYS = [
        'invoice_number', 'invoice_kind', 'ksef_number', 'seller_nip', 'seller_name', 'seller_address',
        'seller_country_code', 'seller_iban', 'buyer_nip', 'buyer_name', 'issue_date', 'sale_date',
        'payment_due_date', 'currency', 'exchange_rate', 'subtotal', 'tax_total', 'grand_total',
        'remaining_amount', 'invoice_status', 'payment_status', 'is_split_payment_p18a',
        'supplier_id', 'supplier_bank_account_id', 'source_scan_document_id', 'acquisition_source', 'items',
    ];

    private const array VERIFIED_META_KEYS = [
        'acquisition_source', 'ksef_subject_role', 'source_scan_document_id', 'source_file_sha256',
        'dedup_business_key', 'potential_duplicate_of_id', 'extraction_method', 'extraction_metadata_json',
        'xml_sha256_hex', 'fa3_xml', 'parsed_parties_json', 'parsed_lines_json',
        'supplier_id', 'supplier_bank_account_id', 'seller_iban',
    ];

    public function __construct(
        private CostInvoiceIntakeOrchestrator $intakeOrchestrator,
        private AiMutationProposalCreatorService $proposalCreator,
        private AiSchemaPolicyGuard $policyGuard,
        private AiOutputAndPromptSanitizer $sanitizer,
        private SqlAiThreadAndProposalRepository $threadRepo,
        private SqlAiChatAuditLogger $auditLogger,
        private PdfEmbeddedInvoiceExtractor $pdfExtractor = new PdfEmbeddedInvoiceExtractor(),
    ) {
    }

    /**
     * @param array<string, mixed> $turnInput
     * @return ?array<string, mixed>
     */
    public function tryInterceptCostInvoiceTurn(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        AiHardPolicy $policy,
        array $turnInput,
    ): ?array {
        /** @var list<LlmChatAttachment> $attachments */
        $attachments = is_array($turnInput['attachments'] ?? null) ? $turnInput['attachments'] : [];
        $rawPrompt = (string) ($turnInput['raw_prompt'] ?? '');
        /** @var array<string, mixed> $pageContext */
        $pageContext = is_array($turnInput['page_context'] ?? null) ? $turnInput['page_context'] : [];

        $candidate = $currentTier === AppTier::workspace()
            ? $this->selectCandidateAttachment($attachments, $rawPrompt, $pageContext)
            : null;
        $analysis = $candidate !== null
            ? $this->safeAnalyzeAttachment($currentTier, $humanContext, $candidate, $turnInput)
            : null;
        if ($candidate === null || $analysis === null) {
            return null;
        }
        if ($analysis['status'] === 'duplicate_skipped') {
            return $this->buildDuplicateResponseTurn($currentTier, $humanContext, $config, $turnInput, $analysis);
        }

        /** @var ExtractedCostInvoiceDraft $draft */
        $draft = $analysis['draft_object'];

        return (!$draft->isLocalExtraction() && $this->looksLikeNonInvoiceImage($draft))
            ? null
            : $this->buildInvoiceProposalTurn(
                $currentTier, $humanContext, $config, $policy, $turnInput, $candidate, $analysis
            );
    }

    /**
     * @param array<string, mixed> $turnInput
     * @return ?array<string, mixed>
     */
    private function safeAnalyzeAttachment(
        AppTier $tier, PermissionContext $ctx, LlmChatAttachment $candidate, array $turnInput,
    ): ?array {
        try {
            return $this->intakeOrchestrator->analyzeBytes(
                $tier,
                $ctx,
                $candidate->name,
                $candidate->rawBytes(),
                (string) ($turnInput['locale'] ?? 'en'),
                (int) ($turnInput['ai_user_id'] ?? 0) ?: null,
                (string) ($turnInput['corr_id'] ?? '')
            );
        } catch (InvoiceDomainException) {
            return null;
        }
    }

    /**
     * @param list<LlmChatAttachment> $attachments
     * @param array<string, mixed>    $pageContext
     */
    private function selectCandidateAttachment(
        array $attachments,
        string $rawPrompt,
        array $pageContext,
    ): ?LlmChatAttachment {
        $localStructured = $this->findStructuredInvoiceAttachment($attachments);
        if ($localStructured !== null || !$this->matchesPurchaseInvoiceIntent($rawPrompt, $pageContext)) {
            return $localStructured;
        }
        foreach ($attachments as $att) {
            if ($att->isBinary()) {
                return $att;
            }
        }

        return null;
    }

    /** @param list<LlmChatAttachment> $attachments */
    private function findStructuredInvoiceAttachment(array $attachments): ?LlmChatAttachment
    {
        foreach ($attachments as $att) {
            $bytes = $att->rawBytes();
            $isXml = AiChatAttachmentSanitizer::looksLikeStructuredInvoiceXml($bytes);
            $isZugferd = !$isXml && $att->isPdf() && $this->pdfExtractor->tryExtractEmbeddedXmlInvoice($bytes) !== null;
            if ($isXml || $isZugferd) {
                return $att;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $pageContext */
    private function matchesPurchaseInvoiceIntent(string $rawPrompt, array $pageContext): bool
    {
        $trimmed = trim($rawPrompt);
        $onCostInvoices = strtolower(trim((string) ($pageContext['module'] ?? ''))) === self::MODULE_COST_INVOICES;
        if ($trimmed === '' && $onCostInvoices) {
            return true;
        }

        return preg_match(
            '/\b(?:faktur\p{L}*|koszt\p{L}*|zakup\p{L}*|paragon\p{L}*|rachun\p{L}*|zaksi\p{L}*'
            . '|zaimportuj\p{L}*|wczytaj\p{L}*|odczytaj\p{L}*|invoice\w*|receipt\w*|bill\w*)\b/iu',
            $trimmed
        ) === 1;
    }

    private function looksLikeNonInvoiceImage(ExtractedCostInvoiceDraft $draft): bool
    {
        return $draft->invoiceNumber === ''
            && $draft->sellerTaxId === ''
            && $draft->grandTotal === '0.00'
            && $draft->lines === [];
    }

    /**
     * @param array<string, mixed> $turnInput
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    private function buildDuplicateResponseTurn(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        array $turnInput,
        array $analysis,
    ): array {
        /** @var array<string, mixed> $dup */
        $dup = is_array($analysis['duplicate'] ?? null) ? $analysis['duplicate'] : [];
        /** @var array<string, mixed> $thread */
        $thread = $turnInput['thread'];
        $tokens = (int) ($analysis['tokens_used'] ?? 0);
        $isLocal = !empty($analysis['used_local_parser']);
        $invNo = trim((string) ($dup['invoice_number'] ?? ($analysis['draft']['invoice_number'] ?? '')));
        $seller = trim((string) ($dup['seller_name'] ?? ($analysis['draft']['seller_name'] ?? '')));
        $existingId = isset($dup['existing_id']) && is_int($dup['existing_id']) ? $dup['existing_id'] : null;

        $msg = sprintf(
            'Duplicate purchase invoice blocked (%s): **%s**%s already exists in Cost Invoices (#72)%s.',
            (string) ($dup['reason'] ?? 'dedup'),
            $invNo !== '' ? $invNo : (string) $analysis['file_name'],
            $seller !== '' ? " ({$seller})" : '',
            $existingId !== null ? " as record #{$existingId}" : ''
        );
        $safeMsg = $this->sanitizer->sanitizeAssistantMarkdown($msg);
        $uiCards = $existingId !== null ? [[
            'type' => 'record',
            'module' => self::MODULE_COST_INVOICES,
            'id' => $existingId,
            'title' => (string) ($dup['internal_number'] ?? ('#' . $existingId)),
            'subtitle' => trim($invNo . ' ' . $seller),
            'url' => '/cost-invoices/' . $existingId,
        ]] : [];

        $this->threadRepo->appendExchangeToThread(
            $currentTier,
            (int) $thread['id'],
            $humanContext->actorUserId,
            $turnInput['prior_turns'],
            (string) $turnInput['prompt'],
            $safeMsg,
            [
                'tokens' => $tokens,
                'user_meta' => $turnInput['user_meta'] ?? [],
                'meta' => ['ui_cards' => $uiCards, 'attachment_tainted' => true],
            ]
        );
        $this->auditLogger->recordInteraction($currentTier, [
            'request_id' => (string) $turnInput['corr_id'],
            'thread_id' => (int) $thread['id'],
            'human_user_id' => $humanContext->actorUserId,
            'ai_user_id' => (int) $thread['ai_user_id'],
            'integration_id' => $config->id,
            'model_identifier' => $isLocal ? 'local_deterministic_parser' : $config->effectiveModel(),
            'schema_hash' => $config->schemaHash(),
            'target_module' => self::MODULE_COST_INVOICES,
            'http_method' => 'GET',
            'policy_outcome' => 'executed_get',
            'prompt' => (string) $turnInput['audit_prompt'],
            'response' => $safeMsg,
            'total_tokens' => $tokens,
            'ip_address' => $humanContext->actorIp,
            'ui_cards' => $uiCards,
        ]);

        return [
            'mode' => 'direct_answer',
            'thread_uuid' => (string) $thread['thread_uuid'],
            'assistant' => $turnInput['assistant_dto'],
            'message' => $safeMsg,
            'ui_cards' => $uiCards,
            'proposal' => null,
            'hints' => [],
            'tokens_used' => $tokens,
            'used_fallback' => false,
            'used_local_parser' => $isLocal,
        ];
    }

    /**
     * @param array<string, mixed> $turnInput
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    private function buildInvoiceProposalTurn(
        AppTier $currentTier,
        PermissionContext $humanContext,
        AiIntegrationConfig $config,
        AiHardPolicy $policy,
        array $turnInput,
        LlmChatAttachment $candidate,
        array $analysis,
    ): array {
        /** @var ExtractedCostInvoiceDraft $draft */
        $draft = $analysis['draft_object'];
        /** @var array<string, mixed> $recordPayload */
        $recordPayload = $analysis['record_payload'];
        $tokens = (int) ($analysis['tokens_used'] ?? 0);
        $isLocal = !empty($analysis['used_local_parser']);

        try {
            $this->policyGuard->assertOperationPermitted($currentTier, $policy, 'POST', self::MODULE_COST_INVOICES);
        } catch (AiCopilotException $denied) {
            return $this->proposalCreator->recordDeniedTurn($currentTier, $humanContext, $config, [
                'thread' => $turnInput['thread'],
                'prior_turns' => $turnInput['prior_turns'],
                'prompt' => (string) $turnInput['prompt'],
                'corr_id' => (string) $turnInput['corr_id'],
            ], [
                'module' => self::MODULE_COST_INVOICES,
                'method' => 'POST',
                'outcome' => 'denied_schema',
                'reason' => $denied->getMessage(),
            ]);
        }

        $docId = $this->intakeOrchestrator->storeBytesInDocuments(
            $candidate->rawBytes(),
            (string) $analysis['file_name'],
            (string) $analysis['mime_type'],
            $humanContext
        );
        if ($docId !== null) {
            $recordPayload['source_scan_document_id'] = $docId;
        }

        $proposalPayload = array_intersect_key($recordPayload, array_flip(self::PROPOSAL_FORM_KEYS));
        $proposalPayload[self::VERIFIED_META_KEY] = array_intersect_key(
            $recordPayload,
            array_flip(self::VERIFIED_META_KEYS)
        );
        $modeLabel = $isLocal ? 'Local XML/ZUGFeRD parser (0 AI tokens)' : 'AI document extraction';
        $sellerFallback = $draft->sellerTaxId !== '' ? $draft->sellerTaxId : 'supplier';
        $sellerLabel = $draft->sellerName !== '' ? $draft->sellerName : $sellerFallback;
        $modelUsed = $isLocal ? 'local_deterministic_parser' : ($draft->modelIdentifier ?? $config->effectiveModel());
        $summary = sprintf(
            'Import cost invoice %s from %s (%s %s, %d lines) via %s.',
            $draft->invoiceNumber !== '' ? $draft->invoiceNumber : (string) $analysis['file_name'],
            $sellerLabel,
            $draft->grandTotal,
            $draft->currency,
            count($draft->lines),
            $modeLabel
        );

        $result = $this->proposalCreator->createProposalTurn($currentTier, $humanContext, $config, $policy, [
            'thread' => $turnInput['thread'],
            'prior_turns' => $turnInput['prior_turns'],
            'prompt' => (string) $turnInput['prompt'],
            'user_meta' => $turnInput['user_meta'] ?? [],
            'corr_id' => (string) $turnInput['corr_id'],
            'assistant_text' => $summary,
        ], [
            'module' => self::MODULE_COST_INVOICES,
            'http_method' => 'POST',
            'summary' => $summary,
            'payload' => $proposalPayload,
        ], [
            'prompt_tokens' => 0,
            'completion_tokens' => $tokens,
            'total_tokens' => $tokens,
            'duration_ms' => 0,
            'model' => $modelUsed,
        ]);
        $result['used_local_parser'] = $isLocal;

        return $result;
    }
}
