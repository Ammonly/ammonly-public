<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Exception;
use PDO;
use App\Core\Engine\Domain\Model\{FieldMetadata, ModuleMetadata, PermissionContext};
use App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository\{
    SqlCostInvoiceDeduplicationRepository, SqlCostInvoiceImportPersistenceRepository,
    SqlCostInvoiceSupplierMatcherRepository
};
use App\Modules\Workspace\Desk\Documents\Application\Service\{DocumentUploadService, DocumentVersioningService};
use App\Core\Assistant\Domain\Exception\AiCopilotException;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Application\Service\PrefixGeneratorService;
use App\Core\Engine\Domain\Exception\PermissionDeniedException;
use App\Core\Engine\Domain\Repository\MetadataRepositoryInterface;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Sanitizer\GlobalInputSanitizer;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\CostInvoices\Domain\Service\CostInvoiceDeduplicationKeyBuilder;
use App\Modules\Workspace\Accounting\CostInvoices\Domain\ValueObject\ExtractedCostInvoiceDraft;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Desk\Documents\Infrastructure\Repository\SqlDocumentVersionRepository;

/**
 * Canonical purchase-invoice intake orchestrator shared across the `#72 cost_invoices` Import Modal and AI Copilot.
 * Enforces `Local-First -> AI API Fallback` extraction, 4-layer duplicate blocking, and `#79 Documents` archiving.
 */
final readonly class CostInvoiceIntakeOrchestrator
{
    public const int MAX_BATCH_FILES = 20;
    public const int MAX_XML_BYTES = 2_097_152;
    public const int MAX_BINARY_BYTES = 10_485_760;

    private const string MODULE_NAME = 'cost_invoices';
    private const string STATUS_DUPLICATE = 'duplicate_skipped';

    private SqlCostInvoiceDeduplicationRepository $dedupRepo;
    private SqlCostInvoiceSupplierMatcherRepository $supplierMatcher;
    private SqlCostInvoiceImportPersistenceRepository $persistenceRepo;

    public function __construct(
        private PDO $pdo,
        private ?PermissionGuard $permissionGuard = null,
        private ?AiCostInvoiceDocumentExtractor $aiExtractor = null,
        private StructuredInvoiceXmlParserService $xmlParser = new StructuredInvoiceXmlParserService(),
        private PdfEmbeddedInvoiceExtractor $pdfExtractor = new PdfEmbeddedInvoiceExtractor(),
        ?SqlCostInvoiceDeduplicationRepository $dedupRepo = null,
        ?SqlCostInvoiceSupplierMatcherRepository $supplierMatcher = null,
        ?SqlCostInvoiceImportPersistenceRepository $persistenceRepo = null,
        private ?DocumentUploadService $documentUploadService = null,
        private ?MetadataRepositoryInterface $metadataRepository = null,
        ?string $workspacePrefix = null,
        ?PrefixGeneratorService $prefixGenerator = null,
    ) {
        $pfx = $workspacePrefix ?? AppTier::workspace()->prefix();
        $this->dedupRepo = $dedupRepo
            ?? new SqlCostInvoiceDeduplicationRepository($this->pdo, $this->permissionGuard, $pfx);
        $this->supplierMatcher = $supplierMatcher
            ?? new SqlCostInvoiceSupplierMatcherRepository($this->pdo, $this->permissionGuard, $pfx);
        $this->persistenceRepo = $persistenceRepo
            ?? new SqlCostInvoiceImportPersistenceRepository($this->pdo, $prefixGenerator, $pfx);
    }

    /** @return array<string, mixed> */
    public function analyzeBytes(
        AppTier $tier, PermissionContext $ctx, string $fileName, string $rawBytes,
        string $locale = 'en', ?int $aiUserId = null, string $requestId = '',
    ): array {
        $safeName = GlobalInputSanitizer::sanitizeFilename($fileName, 'invoice.pdf');
        $mimeType = $this->validateAndDetectFormat($safeName, $rawBytes);
        $fileSha256 = hash('sha256', $rawBytes);
        $fileDup = $this->dedupRepo->findDuplicateByFileSha256($fileSha256, $ctx);
        if ($fileDup !== null) {
            return $this->buildDuplicateResult($safeName, $fileSha256, $fileDup, null, true, 0);
        }

        [$draft, $tokensUsed] = $this->extractDraftLocalFirst($tier, $ctx, [
            'bytes' => $rawBytes, 'mime_type' => $mimeType, 'file_name' => $safeName,
            'locale' => $locale, 'ai_user_id' => $aiUserId, 'request_id' => $requestId,
        ]);
        $enrichedPayload = $this->enrichPayloadWithSupplierAndDedupKeys($draft, null, $fileSha256);
        $bizDup = $this->dedupRepo->findDuplicateForCandidate($enrichedPayload, $ctx);
        if ($bizDup !== null) {
            return $this->buildDuplicateResult(
                $safeName, $fileSha256, $bizDup, $draft, $draft->isLocalExtraction(), $tokensUsed
            );
        }

        return [
            'status' => 'ready', 'file_name' => $safeName, 'mime_type' => $mimeType,
            'file_sha256' => $fileSha256, 'draft_object' => $draft, 'draft' => $draft->toSummaryArray(),
            'record_payload' => $enrichedPayload, 'used_local_parser' => $draft->isLocalExtraction(),
            'tokens_used' => $tokensUsed,
        ];
    }

    /** @return array<string, mixed> */
    public function importUploadedFile(
        AppTier $tier, PermissionContext $ctx, string $tempFilePath, string $clientFileName,
        string $locale = 'en', string $requestId = '',
    ): array {
        $this->assertImportAuthorized($ctx);
        if ($tempFilePath === '' || !is_file($tempFilePath)) {
            throw InvoiceDomainException::validationFailed(['uploaded_file_missing']);
        }
        $rawBytes = (string) file_get_contents($tempFilePath);
        $analysis = $this->analyzeBytes($tier, $ctx, $clientFileName, $rawBytes, $locale, null, $requestId);
        if ($analysis['status'] === self::STATUS_DUPLICATE) {
            return $analysis;
        }
        /** @var ExtractedCostInvoiceDraft $draft */
        $draft = $analysis['draft_object'];
        $safeName = (string) $analysis['file_name'];
        $fileSha256 = (string) $analysis['file_sha256'];
        $docId = $this->storeOriginalInDocuments(
            $tempFilePath, $safeName, strlen($rawBytes), (string) $analysis['mime_type'], $ctx
        );
        $payload = $this->enrichPayloadWithSupplierAndDedupKeys($draft, $docId, $fileSha256);

        return $this->persistDraftInTransaction(
            $ctx, $safeName, $fileSha256, $docId, $draft, $payload, (int) $analysis['tokens_used']
        );
    }

    /** @return array<string, mixed> */
    public function importRawBytes(
        AppTier $tier, PermissionContext $ctx, string $fileName, string $rawBytes,
        string $locale = 'en', string $reqId = '',
    ): array {
        $this->assertImportAuthorized($ctx);
        $tmpFile = tempnam(sys_get_temp_dir(), 'amm_cinv_imp_');
        if ($tmpFile === false) {
            throw InvoiceDomainException::validationFailed(['temporary_upload_storage_unavailable']);
        }
        try {
            file_put_contents($tmpFile, $rawBytes);
            return $this->importUploadedFile($tier, $ctx, $tmpFile, $fileName, $locale, $reqId);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /** @return array{supplier_id: int, supplier_name: string, bank_account_id: ?int, created_new: bool} */
    public function createAndLinkSupplier(int $costInvoiceId, PermissionContext $context): array
    {
        return $this->supplierMatcher->createAndLinkSupplierFromCostInvoice($costInvoiceId, $context);
    }

    public function storeBytesInDocuments(
        string $rawBytes, string $safeFileName, string $mimeType, PermissionContext $context,
    ): ?int {
        $tmpFile = tempnam(sys_get_temp_dir(), 'amm_cinv_');
        if ($tmpFile === false) {
            return null;
        }
        try {
            file_put_contents($tmpFile, $rawBytes);

            return $this->storeOriginalInDocuments($tmpFile, $safeFileName, strlen($rawBytes), $mimeType, $context);
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function persistDraftInTransaction(
        PermissionContext $context, string $safeName, string $fileSha256, ?int $documentId,
        ExtractedCostInvoiceDraft $draft, array $payload, int $tokensUsed,
    ): array {
        [$module, $fields] = $this->resolveModuleMetadata();
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $txDup = $this->dedupRepo->findDuplicateByFileSha256($fileSha256, $context, true)
                ?? $this->dedupRepo->findDuplicateForCandidate($payload, $context, null, true);
            if ($txDup !== null) {
                $this->rollbackOwnTransaction($ownTx);

                return $this->buildDuplicateResult(
                    $safeName, $fileSha256, $txDup, $draft, $draft->isLocalExtraction(), $tokensUsed
                );
            }

            $persisted = $this->persistenceRepo->insertImportedDraft(
                $payload, $context->actorUserId, $module, $fields
            );
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
        } catch (Exception $e) {
            $this->rollbackOwnTransaction($ownTx);
            throw $e;
        }

        return [
            'status' => 'created', 'file_name' => $safeName, 'record_id' => $persisted['id'],
            'internal_number' => $persisted['internal_number'], 'record_url' => '/cost-invoices/' . $persisted['id'],
            'edit_url' => '/cost-invoices/' . $persisted['id'] . '/edit', 'document_id' => $documentId,
            'supplier_id' => $payload['supplier_id'] ?? null,
            'potential_duplicate_of_id' => $payload['potential_duplicate_of_id'] ?? null,
            'draft' => $draft->toSummaryArray(), 'used_local_parser' => $draft->isLocalExtraction(),
            'tokens_used' => $tokensUsed,
        ];
    }

    private function rollbackOwnTransaction(bool $ownTx): void
    {
        if ($ownTx && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    /**
     * @param array<string, mixed> $duplicate
     * @return array<string, mixed>
     */
    private function buildDuplicateResult(
        string $safeName, string $fileSha256, array $duplicate,
        ?ExtractedCostInvoiceDraft $draft, bool $usedLocalParser, int $tokensUsed,
    ): array {
        $result = [
            'status' => self::STATUS_DUPLICATE, 'file_name' => $safeName, 'file_sha256' => $fileSha256,
            'duplicate' => $duplicate, 'used_local_parser' => $usedLocalParser, 'tokens_used' => $tokensUsed,
        ];
        if ($draft !== null) {
            $result['draft'] = $draft->toSummaryArray();
        }

        return $result;
    }

    private function assertImportAuthorized(PermissionContext $context): void
    {
        if (!$context->isAuthenticated() || $this->permissionGuard === null) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_NAME);
        }
        if (!$this->permissionGuard->canAction($context, 'create', self::MODULE_NAME)) {
            throw PermissionDeniedException::superuserRequired(self::MODULE_NAME);
        }
    }

    private function validateAndDetectFormat(string $safeName, string $bytes): string
    {
        $len = strlen($bytes);
        if ($len < 24) {
            throw InvoiceDomainException::validationFailed(['file_too_small_or_empty']);
        }

        [$mime, $maxBytes] = match (true) {
            str_starts_with($bytes, '%PDF-') => ['application/pdf', self::MAX_BINARY_BYTES],
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => ['image/png', self::MAX_BINARY_BYTES],
            str_starts_with($bytes, "\xFF\xD8\xFF") => ['image/jpeg', self::MAX_BINARY_BYTES],
            substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => [
                'image/webp', self::MAX_BINARY_BYTES,
            ],
            $this->xmlParser->looksLikeInvoiceXml($bytes) => ['application/xml', self::MAX_XML_BYTES],
            default => throw InvoiceDomainException::validationFailed([
                sprintf('unsupported_invoice_file_format:%s', $safeName),
            ]),
        };

        if ($len > $maxBytes) {
            throw InvoiceDomainException::validationFailed([sprintf('invoice_file_exceeds_size_limit:%s', $safeName)]);
        }

        return $mime;
    }

    /**
     * @param array{
     *     bytes: string, mime_type: string, file_name: string,
     *     locale: string, ai_user_id: ?int, request_id: string
     * } $docInput
     * @return array{0: ExtractedCostInvoiceDraft, 1: int}
     */
    private function extractDraftLocalFirst(AppTier $tier, PermissionContext $ctx, array $docInput): array
    {
        $rawBytes = $docInput['bytes'];
        $mimeType = $docInput['mime_type'];
        if ($mimeType === 'application/xml') {
            return [$this->xmlParser->parse($rawBytes), 0];
        }
        $pdfText = '';
        if ($mimeType === 'application/pdf') {
            $embeddedDraft = $this->pdfExtractor->tryExtractEmbeddedXmlInvoice($rawBytes);
            if ($embeddedDraft !== null) {
                return [$embeddedDraft, 0];
            }
            $pdfText = $this->pdfExtractor->extractReadableText($rawBytes);
        }

        if ($this->aiExtractor === null) {
            throw new AiCopilotException(
                'AI integration is required to read unstructured PDF scans or photos. '
                . 'Configure and activate an AI provider in Panel -> Integrations (#80), or upload structured XML.',
                'ai_extractor_not_configured',
                422
            );
        }

        $docInput['pdf_text'] = $pdfText;
        $aiRes = $this->aiExtractor->extractFromBinary($tier, $ctx, $docInput);

        return [$aiRes['draft'], $aiRes['tokens_used']];
    }

    /** @return array<string, mixed> */
    private function enrichPayloadWithSupplierAndDedupKeys(
        ExtractedCostInvoiceDraft $draft, ?int $documentId, string $fileSha256,
    ): array {
        $payload = $draft->toRecordPayload($documentId, $fileSha256);
        $payload['dedup_business_key'] = CostInvoiceDeduplicationKeyBuilder::buildBusinessKey(
            $draft->sellerTaxId, $draft->invoiceNumber, $draft->invoiceKind,
            $draft->sellerName, $draft->issueDate, $draft->grandTotal
        );

        $supMatch = $this->supplierMatcher->matchExistingSupplierAndBank($draft->sellerTaxId, $draft->sellerIban);
        $payload['supplier_id'] = $supMatch['supplier_id'];
        $payload['supplier_bank_account_id'] = $supMatch['supplier_bank_account_id'];
        $payload['potential_duplicate_of_id'] = $this->dedupRepo->findPotentialSoftDuplicateId($payload);

        $rawMeta = json_decode((string) ($payload['extraction_metadata_json'] ?? '{}'), true);
        $meta = is_array($rawMeta) ? $rawMeta : [];
        $meta['whitelist_status'] = $supMatch['whitelist_status'];
        $meta['whitelist_warning'] = $supMatch['whitelist_warning'];
        $meta['supplier_matched'] = $supMatch['supplier_id'] !== null;
        $payload['extraction_metadata_json'] = json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return $payload;
    }

    private function storeOriginalInDocuments(
        string $tempPath, string $safeName, int $sizeBytes, string $mimeType, PermissionContext $context,
    ): ?int {
        $uploader = $this->documentUploadService ?? $this->createDefaultDocumentUploader();
        if ($uploader === null) {
            return null;
        }
        try {
            $created = $uploader->bulkCreateDocumentsFromFiles([[
                'tmp_name' => $tempPath, 'name' => $safeName, 'size' => $sizeBytes, 'type' => $mimeType,
            ]], max(1, $context->actorUserId));

            return isset($created[0]['document_id']) ? (int) $created[0]['document_id'] : null;
        } catch (Exception $e) {
            error_log('[CostInvoiceIntakeOrchestrator] Document attachment skipped: ' . $e->getMessage());

            return null;
        }
    }

    private function createDefaultDocumentUploader(): ?DocumentUploadService
    {
        $docTable = AppTier::workspace()->prefix() . 'mod_documents_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $docTable) === []) {
            return null;
        }
        $verRepo = new SqlDocumentVersionRepository($this->pdo, AppTier::workspace()->prefix());

        return new DocumentUploadService($this->pdo, new DocumentVersioningService($verRepo));
    }

    /** @return array{0: ?ModuleMetadata, 1: array<int, FieldMetadata>} */
    private function resolveModuleMetadata(): array
    {
        if ($this->metadataRepository === null) {
            return [null, []];
        }
        try {
            $mod = $this->metadataRepository->findModule(self::MODULE_NAME);

            return [$mod, $this->metadataRepository->findFields($mod->id)];
        } catch (Exception) {
            return [null, []];
        }
    }
}
