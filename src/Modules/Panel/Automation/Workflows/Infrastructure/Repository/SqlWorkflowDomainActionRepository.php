<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Automation\Workflows\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use DateTimeImmutable;
use Exception;
use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Mail\Infrastructure\Repository\SqlSystemMailTemplateRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * SQL persistence repository for `#65 Workflows` domain lifecycle actions, PDF archiving, and email queueing.
 */
final readonly class SqlWorkflowDomainActionRepository
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** @var list<string> Security columns blocked from dynamic stage completion updates. */
    private const array PROTECTED_COLUMNS = [
        'id', 'password_hash', 'is_superuser', 'profile_id', 'access_id', 'owner',
        'co_owners', 'created_by', 'special_access', 'is_locked', 'mfa_secret',
        'mfa_enabled', 'is_mfa_enabled', 'mfa_recovery_codes', 'api_key_hash',
        'token_hash', 'scopes', 'company_id', 'role', 'auth_mode', 'is_system',
        'is_ai_agent', 'ai_integration_id',
    ];

    private string $tablePrefix;
    private SqlSystemMailTemplateRepository $mailTemplateRepo;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?SqlSystemMailTemplateRepository $mailTemplateRepo = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->mailTemplateRepo = $mailTemplateRepo
            ?? new SqlSystemMailTemplateRepository($this->pdo, $this->tablePrefix);
    }

    public function getPdo(): ?PDO { return $this->pdo; }
    public function getTablePrefix(): string { return $this->tablePrefix; }
    public function getMailTemplateRepository(): SqlSystemMailTemplateRepository { return $this->mailTemplateRepo; }

    public function findPdfTemplateFilenamePattern(int $templateId): ?string
    {
        $panelPdfTemplateTable = AppTier::panel()->moduleTable('pdf_template');
        if ($templateId <= 0 || $this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return null;
        }
        foreach ([$this->tablePrefix . 'mod_pdf_template_records', $panelPdfTemplateTable] as $tbl) {
            if (!SqlIdentifierValidator::isValid($tbl)) {
                continue;
            }
            $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tbl);
            if (!isset($cols['id'], $cols['filename_pattern'])) {
                continue;
            }
            try {
                $safeTbl = SqlIdentifierValidator::quote($tbl);
                $stmt = $this->pdo->prepare("SELECT `filename_pattern` FROM {$safeTbl} WHERE `id` = :id LIMIT 1");
                $stmt->execute([':id' => $templateId]);
                $val = $stmt->fetchColumn();
                if (is_string($val) && trim($val) !== '') {
                    return trim($val);
                }
            } catch (Exception $e) {
                error_log('[SqlWorkflowDomainActionRepository::findPdfTemplateFilenamePattern] ' . $e->getMessage());
            }
        }

        return null;
    }

    public function hasActiveWorkflowsTable(?string $prefix = null): bool
    {
        if ($this->pdo === null || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return false;
        }
        $tbl = ($prefix ?? $this->tablePrefix) . 'mod_workflows_records';
        $safeTable = SqlIdentifierValidator::assertIdentifier($tbl);

        return SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable) !== [];
    }

    public function hasConfiguredWorkflowForModule(string $moduleName, ?string $prefix = null): bool
    {
        $tbl = ($prefix ?? $this->tablePrefix) . 'mod_workflows_records';
        $safeTable = SqlIdentifierValidator::assertIdentifier($tbl);
        $cols = ($this->hasActiveWorkflowsTable($prefix) && $this->pdo !== null && trim($moduleName) !== '')
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable)
            : [];
        if ($this->pdo === null || !isset($cols['target_module'])) {
            return false;
        }

        $saClause = isset($cols['special_access']) ? ' AND `special_access` != 3' : '';
        $found = false;
        try {
            $stmt = $this->pdo->prepare("SELECT 1 FROM `{$safeTable}` WHERE `target_module` = :mod{$saClause} LIMIT 1");
            $stmt->execute([':mod' => $moduleName]);
            $found = $stmt->fetchColumn() !== false;
        } catch (Exception $e) {
            error_log('[SqlWorkflowDomainActionRepository::hasConfiguredWorkflowForModule] ' . $e->getMessage());
        }

        return $found;
    }

    /** @return list<array<string, mixed>> */
    public function fetchInventoryItemsForRecord(string $moduleName, int $recordId, ?string $prefix = null): array
    {
        if ($this->pdo === null || $recordId <= 0 || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return [];
        }
        $pfx = $prefix ?? $this->tablePrefix;
        $wanted = ['item_type', 'item_id', 'product_id', 'item_name', 'quantity'];
        $modTbl = "{$pfx}mod_{$moduleName}_line_items";
        $dedicated = $this->queryModuleInventoryTable($this->pdo, $modTbl, $recordId, $wanted);
        if ($dedicated !== []) {
            return $dedicated;
        }
        $sharedTbl = "{$pfx}mod_line_items_records";

        return $this->querySharedInventoryTable($this->pdo, $sharedTbl, $moduleName, $recordId, $wanted);
    }

    /**
     * @param list<string> $wanted
     * @return list<array<string, mixed>>
     */
    private function queryModuleInventoryTable(PDO $pdo, string $candidate, int $recordId, array $wanted): array
    {
        if (!SqlIdentifierValidator::isValid($candidate)) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $candidate);
        $present = array_values(array_intersect($wanted, array_keys($cols)));
        if (!isset($cols['record_id']) || $present === []) {
            return [];
        }

        $rows = [];
        try {
            $sel = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $present));
            $stmt = $pdo->prepare("SELECT {$sel} FROM `{$candidate}` WHERE `record_id` = :rid");
            $stmt->execute([':rid' => $recordId]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlWorkflowDomainActionRepository::queryModuleInventoryTable] ' . $e->getMessage());
        }

        return $rows;
    }

    /**
     * @param list<string> $wanted
     * @return list<array<string, mixed>>
     */
    private function querySharedInventoryTable(
        PDO $pdo,
        string $tableName,
        string $moduleName,
        int $recordId,
        array $wanted
    ): array {
        $safeTable = SqlIdentifierValidator::assertIdentifier($tableName);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        $present = array_values(array_intersect($wanted, array_keys($cols)));
        if (!isset($cols['record_id'], $cols['module_name']) || $present === []) {
            return [];
        }

        $rows = [];
        try {
            $sel = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $present));
            $stmt = $pdo->prepare(
                "SELECT {$sel} FROM `{$safeTable}` WHERE `module_name` = :mod AND `record_id` = :rid"
            );
            $stmt->execute([':mod' => $moduleName, ':rid' => $recordId]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            error_log('[SqlWorkflowDomainActionRepository::querySharedInventoryTable] ' . $e->getMessage());
        }

        return $rows;
    }

    public function applyStageCompletionColumns(
        string $tableName, int $recordId, ?int $progress, bool $stampCompletionDate,
        string $progressCol = 'progress', string $completedAtCol = 'actual_end_date'
    ): void {
        $protected = in_array(strtolower($progressCol), self::PROTECTED_COLUMNS, true)
            || in_array(strtolower($completedAtCol), self::PROTECTED_COLUMNS, true);
        if (
            $this->pdo === null || $recordId <= 0 || $protected
            || !str_starts_with($tableName, $this->tablePrefix)
            || !SqlModuleCatalogReader::isRealDriver($this->pdo)
            || !SqlIdentifierValidator::isValid($tableName)
            || !SqlIdentifierValidator::isValid($progressCol)
            || !SqlIdentifierValidator::isValid($completedAtCol)
        ) {
            return;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $tableName);
        $sets = [];
        $params = [':id' => $recordId];
        if ($progress !== null && isset($cols[$progressCol])) {
            $sets[] = SqlIdentifierValidator::quote($progressCol) . ' = :prog';
            $params[':prog'] = max(0, min(100, $progress));
        }
        if ($stampCompletionDate && isset($cols[$completedAtCol])) {
            $quotedDateCol = SqlIdentifierValidator::quote($completedAtCol);
            $sets[] = "{$quotedDateCol} = COALESCE({$quotedDateCol}, :now)";
            $params[':now'] = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
        }
        if ($sets === []) {
            return;
        }
        try {
            $safeTable = SqlIdentifierValidator::quote($tableName);
            $stmt = $this->pdo->prepare("UPDATE {$safeTable} SET " . implode(', ', $sets) . ' WHERE `id` = :id');
            $stmt->execute($params);
        } catch (Exception $e) {
            error_log('[SqlWorkflowDomainActionRepository::applyStageCompletionColumns] ' . $e->getMessage());
        }
    }

    public function persistPdfVerificationRecord(
        string $docHash,
        int $templateId,
        string $moduleName,
        int $recordId,
        string $fileName,
        string $checksum,
        int $actorId
    ): void {
        if ($this->pdo === null || $recordId <= 0) {
            return;
        }
        $safeTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_pdf_verification_records');
        $colsSql = '(`document_hash`, `template_id`, `module_name`, `record_id`, `filename`, '
            . '`checksum_sha256`, `created_by`) VALUES (:hash, :tpl, :mod, :rec, :file, :chk, :uid)';
        $sql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "INSERT OR IGNORE INTO {$safeTable} {$colsSql}"
            : "INSERT INTO {$safeTable} {$colsSql} ON DUPLICATE KEY UPDATE `verified_count` = `verified_count`";

        $this->pdo->prepare($sql)->execute([
            ':hash' => $docHash, ':tpl' => $templateId, ':mod' => $moduleName,
            ':rec' => $recordId, ':file' => $fileName, ':chk' => $checksum, ':uid' => max(1, $actorId),
        ]);
    }

    /** @param array<string, mixed> $payload */
    public function enqueueMailRecord(array $payload): ?int
    {
        if ($this->pdo === null) {
            return null;
        }
        $explicitSmtpId = (isset($payload['smtp_id']) && (int) $payload['smtp_id'] > 0)
            ? (int) $payload['smtp_id']
            : null;
        $resolvedSmtpId = $explicitSmtpId ?? $this->mailTemplateRepo->findDefaultSmtpId();
        if ($resolvedSmtpId === null && $this->mailTemplateRepo->hasSmtpTable()) {
            return null;
        }
        $smtpId = $resolvedSmtpId ?? 1;
        $actorId = max(1, (int) ($payload['actor_id'] ?? 1));
        $hasAtt = isset($payload['attachments_json']) && $payload['attachments_json'] !== '';
        $extraCol = $hasAtt ? '`attachments_json`' : '`body_text`';
        $extraParam = $hasAtt ? ':att' : ':text';
        $safeTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_mail_queue_records');

        $stmt = $this->pdo->prepare(
            "INSERT INTO {$safeTable} (`template_id`, `smtp_id`, `recipient_email`, `recipient_name`, `subject`, "
            . "`body_html`, {$extraCol}, `status`, `priority`, `dispatch_mode`, `created_by`, `owner`) "
            . "VALUES (:tpl_id, :smtp_id, :email, :name, :subject, :html, {$extraParam}, "
            . "'pending', 'normal', 'automatic', :uid, :owner)"
        );
        $params = [
            ':tpl_id'  => $payload['template_id'] ?? null,
            ':smtp_id' => $smtpId,
            ':email'   => (string) $payload['recipient_email'],
            ':name'    => (string) ($payload['recipient_name'] ?? ''),
            ':subject' => (string) $payload['subject'],
            ':html'    => (string) $payload['body_html'],
            ':uid'     => $actorId,
            ':owner'   => $actorId,
        ];
        $params[$extraParam] = $hasAtt ? (string) $payload['attachments_json'] : (string) ($payload['body_text'] ?? '');
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    public function insertArchivedDocument(
        string $documentName, string $docPath, string $description,
        ?int $companyId, ?int $contactId, int $actorId
    ): ?int {
        if ($this->pdo === null) { return null; }
        $safeTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_documents_records');
        $uid = max(1, $actorId);
        $stmt = $this->pdo->prepare(
            "INSERT INTO {$safeTable} (`document_name`, `document_type`, `document_status`, `extension`, `link_url`, "
            . '`description`, `current_version`, `company_id`, `contact_id`, `special_access`, `created_by`, `owner`) '
            . "VALUES (:name, 'internal', 'accepted', 'pdf', :url, :desc, '1.0', :comp, :cont, 1, :uid, :owner)"
        );
        $stmt->execute([
            ':name' => $documentName, ':url' => $docPath, ':desc' => $description,
            ':comp' => $companyId, ':cont' => $contactId, ':uid' => $uid, ':owner' => $uid,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function lookupUserEmail(int $userId): string
    {
        if ($this->pdo === null || $userId <= 0) { return ''; }
        $email = '';
        try {
            $safeTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_users_records');
            $stmt = $this->pdo->prepare("SELECT `email` FROM {$safeTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $userId]);
            $val = $stmt->fetchColumn();
            $cand = is_string($val) ? trim($val) : '';
            $email = str_ends_with(strtolower($cand), '@ai.internal.invalid') ? '' : $cand;
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $email;
    }

    public function lookupContactEmail(int $contactId, string $moduleName, ?int $recordId): string
    {
        if ($this->pdo === null) { return ''; }
        $resolvedId = ($contactId <= 0 && $recordId !== null && $recordId > 0)
            ? $this->resolveLinkedContactId($moduleName, $recordId) : $contactId;
        if ($resolvedId <= 0) { return ''; }

        $email = '';
        try {
            $contactsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'mod_contacts_records');
            $stmt = $this->pdo->prepare("SELECT `email` FROM {$contactsTable} WHERE `id` = :id LIMIT 1");
            $stmt->execute([':id' => $resolvedId]);
            $val = $stmt->fetchColumn();
            $email = is_string($val) ? $val : '';
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $email;
    }

    private function resolveLinkedContactId(string $moduleName, int $recordId): int
    {
        $relCandidate = $this->tablePrefix . 'rel_' . $moduleName . '_contacts_records';
        $fkCol = rtrim($moduleName, 's') . '_id';
        $valid = SqlIdentifierValidator::isValid($relCandidate) && SqlIdentifierValidator::isValid($fkCol);
        if ($this->pdo === null || !$valid) {
            return 0;
        }

        $linked = 0;
        try {
            $quotedRel = SqlIdentifierValidator::quote($relCandidate);
            $quotedFk = SqlIdentifierValidator::quote($fkCol);
            $stmt = $this->pdo->prepare("SELECT `contact_id` FROM {$quotedRel} WHERE {$quotedFk} = :rid LIMIT 1");
            $stmt->execute([':rid' => $recordId]);
            $linked = (int) $stmt->fetchColumn();
        } catch (Exception $e) {
            error_log($e->getMessage());
        }

        return $linked;
    }
}
