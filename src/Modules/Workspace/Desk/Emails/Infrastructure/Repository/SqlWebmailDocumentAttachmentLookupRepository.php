<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Desk\Emails\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\RecordSecurityRowReader;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Desk\Documents\Application\Service\DocumentDiskStorageManager;
use App\Modules\Workspace\Desk\Emails\Domain\Repository\WebmailDocumentAttachmentLookupRepositoryInterface;
use PDO;
use PDOException;

/**
 * Resolves BOLA-authorized document metadata and safe physical storage paths
 * for staging `documents` timeline items as preloaded Webmail attachments.
 */
final readonly class SqlWebmailDocumentAttachmentLookupRepository implements
    WebmailDocumentAttachmentLookupRepositoryInterface
{
    private AppTier $activeTier;

    public function __construct(
        private PDO $pdo,
        ?AppTier $activeTier = null,
        private ?PermissionGuard $permissionGuard = null,
        private ?string $customStoragePath = null,
    ) {
        $this->activeTier = $activeTier ?? (new TierPrefixResolver(AppTier::from('workspace')))->resolveTier();
    }

    /**
     * @return array{filename: string, mime_type: string, content: string, document_name: string}|null
     */
    public function findAuthorizedDocumentBinary(int $documentId, ?PermissionContext $context): ?array
    {
        $prefix = $context !== null ? $this->resolveEffectivePrefix($context) : $this->activeTier->prefix();
        $docRow = $this->fetchAuthorizedDocumentRow($documentId, $context, $prefix);
        if ($docRow === null) {
            return null;
        }

        $fileRow = $this->fetchLatestFileRow($prefix . 'mod_document_files_records', $documentId);
        $relPath = is_array($fileRow) ? trim((string) ($fileRow['file_path'] ?? '')) : '';
        $tierSlug = AppTier::tryFromPrefix($prefix)->value;
        $absPath = $relPath !== ''
            ? (new DocumentDiskStorageManager($this->customStoragePath, $tierSlug))->resolveExistingFilePath($relPath)
            : null;
        if ($absPath === null || !is_file($absPath) || !is_readable($absPath)) {
            return null;
        }

        $content = (string) file_get_contents($absPath);
        $docName = trim((string) ($docRow['document_name'] ?? ''));
        $fallbackName = $docName !== '' ? $docName : "doc_{$documentId}";
        $fileName = trim((string) ($fileRow['file_name'] ?? '')) ?: $fallbackName;
        $mimeType = trim((string) ($fileRow['mime_type'] ?? '')) ?: 'application/octet-stream';

        return [
            'filename'      => $fileName,
            'mime_type'     => $mimeType,
            'content'       => $content,
            'document_name' => $docName !== '' ? $docName : $fileName,
        ];
    }

    /** @return array<string, mixed>|null */
    private function fetchAuthorizedDocumentRow(int $documentId, ?PermissionContext $context, string $prefix): ?array
    {
        $guard = $this->permissionGuard;
        $docTable = $prefix . 'mod_documents_records';
        $filesTable = $prefix . 'mod_document_files_records';
        $canQuery = $documentId > 0
            && $context !== null
            && $context->isAuthenticated()
            && $guard !== null
            && $guard->canView($context, 'module', 'documents')
            && SqlTableSchemaHelper::tableExists($this->pdo, $docTable)
            && SqlTableSchemaHelper::tableExists($this->pdo, $filesTable);
        if (!$canQuery) {
            return null;
        }

        $docRow = (new RecordSecurityRowReader())->fetch(
            $this->pdo,
            $docTable,
            $documentId,
            ['document_name', 'extension']
        );
        $authorized = $docRow !== null
            && (int) ($docRow['special_access'] ?? 0) === 1
            && $this->passesHelpdeskCompanyIsolation($prefix, $docRow, $context, $guard)
            && $guard->canRecord($context, $docRow + ['module_name' => 'documents'], 'read');

        return $authorized ? $docRow : null;
    }

    /** @return array<string, mixed>|null */
    private function fetchLatestFileRow(string $filesTable, int $documentId): ?array
    {
        try {
            $quoted = SqlIdentifierValidator::quote($filesTable);
            $stmt = $this->pdo->prepare(
                "SELECT `file_name`, `file_path`, `mime_type` FROM {$quoted} "
                . 'WHERE `document_id` = :doc_id ORDER BY `id` DESC LIMIT 1'
            );
            $stmt->execute([':doc_id' => $documentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } catch (PDOException $e) {
            error_log('[SqlWebmailDocumentAttachmentLookupRepository] ' . $e->getMessage());

            return null;
        }
    }

    /** @param array<string, mixed> $docRow */
    private function passesHelpdeskCompanyIsolation(
        string $prefix,
        array $docRow,
        PermissionContext $context,
        PermissionGuard $guard,
    ): bool {
        $hasCompanyIsolation = TierAccessPolicy::hasCompanyIsolationForContext($context)
            || ($prefix !== '' && TierAccessPolicy::hasCompanyIsolationForPrefix($prefix));
        if (!$hasCompanyIsolation || $guard->canView($context, 'all_companies', 'documents')) {
            return true;
        }
        $actorCompany = (int) ($context->actorCompanyId ?? 0);
        if ($actorCompany <= 0) {
            return false;
        }

        return !array_key_exists('company_id', $docRow) || (int) ($docRow['company_id'] ?? 0) === $actorCompany;
    }

    private function resolveEffectivePrefix(PermissionContext $context): string
    {
        $actorTier = AppTier::tryFromTierId($context->actorTierId);
        if ($actorTier !== null && !$actorTier->isControlPlane()) {
            return $actorTier->prefix();
        }

        return $this->activeTier->prefix();
    }
}
