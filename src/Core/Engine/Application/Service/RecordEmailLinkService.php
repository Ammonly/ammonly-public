<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlParameterSanitizer;
use App\Core\Engine\Application\Security\PermissionGuard;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\PermissionContext;
use App\Core\Engine\Infrastructure\Repository\SqlRecordEmailLinkRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Sanitizer\HtmlSanitizerService;
use App\Core\Tier\Application\Policy\TierAccessPolicy;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/** Handles email association, scanning, and contextual linking for CRM records. */
final readonly class RecordEmailLinkService
{
    private const string EMPTY_CONTACT_EMAIL_SQL = "'' AS contact_email";

    private string $tablePrefix;
    private RecordEmailAccessPolicy $accessPolicy;
    private RecordEmailRescanService $rescanService;
    private ?SqlRecordEmailLinkRepository $sqlRepo;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
        ?RecordEmailRescanService $rescanService = null,
        ?PermissionGuard $guard = null,
        ?RecordEmailAccessPolicy $accessPolicy = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->accessPolicy = $accessPolicy
            ?? new RecordEmailAccessPolicy($this->pdo, $this->tablePrefix, $guard);
        $this->rescanService = $rescanService
            ?? new RecordEmailRescanService($this->pdo, $this->tablePrefix, $this->accessPolicy);
        $this->sqlRepo = $this->pdo !== null ? new SqlRecordEmailLinkRepository($this->pdo) : null;
    }

    public static function supportsModule(string $moduleName): bool
    {
        return ModuleMetadata::matchesBootstrapCapability($moduleName, 'email_thread')
            && ModuleMetadata::resolveEmailLinkColumn($moduleName) !== null;
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchLinkedEmailsForRecord(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context = null
    ): array {
        $table = $this->tablePrefix . 'mod_emails_records';
        $filterCol = $this->resolveFilterColumn($moduleName);
        if (
            $this->pdo === null
            || $filterCol === null
            || $context === null
            || !$context->isAuthenticated()
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $filterCol)
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'read')
        ) {
            return [];
        }

        $params = [':record_id' => $recordId];
        $scopeSql = $this->accessPolicy->appendEmailScope($table, $context, $params);
        $sql = 'SELECT id, subject, from_email, from_name, to_email, reply_to, body_html, body_text, '
            . 'received_at, direction, email_status, mailbox_id, has_attachments '
            . "FROM `{$table}` WHERE `{$filterCol}` = :record_id AND `special_access` = 1{$scopeSql} "
            . 'ORDER BY `received_at` DESC, `id` DESC';
        $rows = $this->sqlRepo !== null
            ? $this->sqlRepo->fetchRows($sql, $params, 'Failed to fetch linked emails')
            : [];
        foreach ($rows as &$row) {
            if (isset($row['body_html']) && is_string($row['body_html']) && $row['body_html'] !== '') {
                $sanitized = HtmlSanitizerService::sanitizeEmail($row['body_html'], false);
                $row['body_html'] = $sanitized['html'];
                $row['has_blocked_images'] = $sanitized['hasBlockedImages'];
            }
        }
        unset($row);

        return $rows;
    }

    /** @return array{matched_count: int, linked_emails: array<int, array<string, mixed>>} */
    public function rescanAndLinkEmailsForRecord(
        string $moduleName,
        int $recordId,
        ?PermissionContext $context = null
    ): array {
        return [
            'matched_count' => $this->rescanService->rescanEmailsForRecord($moduleName, $recordId, $context),
            'linked_emails' => $this->fetchLinkedEmailsForRecord($moduleName, $recordId, $context),
        ];
    }

    public function unlinkEmailFromRecord(
        string $moduleName,
        int $recordId,
        int $emailId,
        ?PermissionContext $context = null,
        ?PermissionGuard $guardOverride = null
    ): bool {
        $table = $this->tablePrefix . 'mod_emails_records';
        $filterCol = $this->resolveFilterColumn($moduleName);
        if (
            $this->pdo === null
            || $filterCol === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $filterCol)
            || !$this->accessPolicy->canEditEmail($emailId, $context, $guardOverride)
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'edit', $guardOverride)
        ) {
            return false;
        }

        $sql = "UPDATE `{$table}` SET `{$filterCol}` = NULL "
            . "WHERE `id` = :email_id AND `{$filterCol}` = :record_id";

        return $this->sqlRepo !== null && $this->sqlRepo->executeMutation(
            $sql,
            [':email_id' => $emailId, ':record_id' => $recordId],
            'Failed to unlink email'
        );
    }

    public function linkEmailToRecord(
        string $moduleName,
        int $recordId,
        int $emailId,
        ?PermissionContext $context = null,
        ?PermissionGuard $guardOverride = null
    ): bool {
        $table = $this->tablePrefix . 'mod_emails_records';
        $targetCol = $this->resolveFilterColumn($moduleName);
        if (
            $this->pdo === null
            || $targetCol === null
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $targetCol)
            || !$this->accessPolicy->canEditEmail($emailId, $context, $guardOverride)
            || !$this->accessPolicy->canAccessTargetRecord($moduleName, $recordId, $context, 'edit', $guardOverride)
        ) {
            return false;
        }

        $sql = "UPDATE `{$table}` SET `{$targetCol}` = :record_id WHERE `id` = :email_id";

        return $this->sqlRepo !== null && $this->sqlRepo->executeMutation(
            $sql,
            [':record_id' => $recordId, ':email_id' => $emailId],
            'Failed to link email'
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchAvailableEmailsToLink(
        string|int $moduleOrId,
        ?string $query = null,
        int $limit = 20,
        ?PermissionContext $context = null
    ): array {
        $moduleName = is_string($moduleOrId) && !is_numeric($moduleOrId) ? $moduleOrId : 'tickets';
        $filterCol = $this->resolveFilterColumn($moduleName);
        $table = $this->tablePrefix . 'mod_emails_records';
        if (
            $this->pdo === null
            || $filterCol === null
            || $context === null
            || !$context->isAuthenticated()
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, $filterCol)
        ) {
            return [];
        }

        $params = [];
        $scopeSql = $this->accessPolicy->appendEmailScope($table, $context, $params);
        $safeLimit = max(1, min(200, $limit));
        $sql = 'SELECT id, subject, from_email, from_name, to_email, received_at, direction '
            . "FROM `{$table}` WHERE (`{$filterCol}` IS NULL OR `{$filterCol}` = 0) "
            . "AND `special_access` = 1{$scopeSql} ";

        if ($query !== null && trim($query) !== '') {
            $term = SqlParameterSanitizer::likeContains(trim($query));
            $sql .= 'AND (`subject` LIKE :q_sub OR `from_email` LIKE :q_mail OR `from_name` LIKE :q_name) ';
            $params += [':q_sub' => $term, ':q_mail' => $term, ':q_name' => $term];
        }
        $sql .= 'ORDER BY `received_at` DESC, `id` DESC LIMIT ' . $safeLimit;

        return $this->sqlRepo !== null
            ? $this->sqlRepo->fetchRows($sql, $params, 'Failed to fetch available emails to link')
            : [];
    }

    /** @return array<string, mixed>|null */
    public function fetchTicketEmailContext(
        string|int $moduleOrId,
        ?int $recordId = null,
        ?PermissionContext $context = null,
    ): ?array {
        $module = is_string($moduleOrId) && !is_numeric($moduleOrId) ? $moduleOrId : 'tickets';
        $id = $recordId ?? (int) $moduleOrId;
        if (
            $this->pdo === null
            || $id <= 0
            || !self::supportsModule($module)
            || $context === null
            || !$context->isAuthenticated()
            || !$this->accessPolicy->canAccessTargetRecord($module, $id, $context, 'read')
        ) {
            return null;
        }

        $filterCol = $this->resolveFilterColumn($module);

        return match ($filterCol) {
            'contact_id' => $this->fetchContactEmailContext($id),
            'company_id' => $this->fetchCompanyEmailContext($id),
            'ticket_id'  => $this->fetchTicketSpecificEmailContext($id),
            default      => null,
        };
    }

    /** @return array<int, array<string, mixed>> */
    public function fetchActiveMailboxes(?PermissionContext $context = null): array
    {
        $table = $this->tablePrefix . 'mod_user_mailboxes_records';
        if ($this->pdo === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $table, 'id')) {
            return [];
        }

        $params = [];
        $scopeSql = $this->accessPolicy->appendMailboxScope($table, $context, $params);
        $sql = 'SELECT `id`, `name`, `email`, `from_name`, `is_default` '
            . "FROM `{$table}` WHERE `status` = 'active' AND `special_access` = 1{$scopeSql} "
            . 'ORDER BY `is_default` DESC, `sort_order` ASC, `id` ASC';

        if ($this->sqlRepo === null) {
            return [];
        }

        return $context === null
            ? $this->sqlRepo->queryRows($sql, 'Failed to fetch active mailboxes')
            : $this->sqlRepo->fetchRows($sql, $params, 'Failed to fetch active mailboxes');
    }

    private function resolveFilterColumn(string $moduleName): ?string
    {
        return ModuleMetadata::resolveEmailLinkColumn($moduleName);
    }

    private function fetchContactEmailContext(int $id): ?array
    {
        $contactsTable = $this->tablePrefix . 'mod_contacts_records';
        if ($this->pdo === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $contactsTable, 'id')) {
            return null;
        }
        $emailExpr = SqlTableSchemaHelper::hasColumn($this->pdo, $contactsTable, 'email')
            ? '`email` AS contact_email'
            : self::EMPTY_CONTACT_EMAIL_SQL;
        $nameExpr = $this->buildContactNameExpr($this->pdo, $contactsTable, '');

        $cSql = "SELECT `id`, {$emailExpr}, {$nameExpr} AS contact_name "
            . "FROM `{$contactsTable}` WHERE `id` = :id LIMIT 1";
        $row = $this->sqlRepo?->fetchRow($cSql, [':id' => $id], 'Failed to fetch contact email context');

        return $row !== null ? array_merge($row, ['ticket_no' => '', 'subject' => '']) : null;
    }

    private function fetchCompanyEmailContext(int $id): ?array
    {
        $companiesTable = $this->tablePrefix . 'mod_companies_records';
        if ($this->pdo === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $companiesTable, 'id')) {
            return null;
        }
        $emailExpr = SqlTableSchemaHelper::hasColumn($this->pdo, $companiesTable, 'email')
            ? '`email` AS contact_email'
            : self::EMPTY_CONTACT_EMAIL_SQL;
        $nameExpr = SqlTableSchemaHelper::hasColumn($this->pdo, $companiesTable, 'name')
            ? '`name` AS contact_name'
            : "'' AS contact_name";

        $coSql = "SELECT `id`, {$emailExpr}, {$nameExpr} FROM `{$companiesTable}` WHERE `id` = :id LIMIT 1";
        $row = $this->sqlRepo?->fetchRow($coSql, [':id' => $id], 'Failed to fetch company email context');

        return $row !== null ? array_merge($row, ['ticket_no' => '', 'subject' => '']) : null;
    }

    private function fetchTicketSpecificEmailContext(int $id): ?array
    {
        $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
        if ($this->pdo === null || !SqlTableSchemaHelper::hasColumn($this->pdo, $ticketsTable, 'id')) {
            return null;
        }
        $tNo = SqlTableSchemaHelper::hasColumn($this->pdo, $ticketsTable, 'ticket_no')
            ? 't.`ticket_no`'
            : "'' AS ticket_no";
        $fallbackSubj = SqlTableSchemaHelper::hasColumn($this->pdo, $ticketsTable, 'ticket_title')
            ? 't.`ticket_title` AS subject'
            : "'' AS subject";
        $subj = SqlTableSchemaHelper::hasColumn($this->pdo, $ticketsTable, 'subject') ? 't.`subject`' : $fallbackSubj;
        $owner = SqlTableSchemaHelper::hasColumn($this->pdo, $ticketsTable, 'owner') ? 't.`owner`' : '0 AS owner';

        $relTable = $this->tablePrefix . 'rel_tickets_contacts_records';
        $contactsTable = $this->tablePrefix . 'mod_contacts_records';
        $canJoin = !TierAccessPolicy::hasCompanyIsolationForPrefix($this->tablePrefix)
            && SqlTableSchemaHelper::hasColumn($this->pdo, $relTable, 'ticket_id')
            && SqlTableSchemaHelper::hasColumn($this->pdo, $contactsTable, 'id');

        if (!$canJoin) {
            $sql = "SELECT t.`id`, {$tNo}, {$subj}, {$owner}, '' AS contact_email, '' AS contact_name "
                . "FROM `{$ticketsTable}` t WHERE t.`id` = :ticket_id LIMIT 1";
        } else {
            $cEmail = SqlTableSchemaHelper::hasColumn($this->pdo, $contactsTable, 'email')
                ? 'c.`email` AS contact_email'
                : self::EMPTY_CONTACT_EMAIL_SQL;
            $cName = $this->buildContactNameExpr($this->pdo, $contactsTable, 'c.');
            $sql = "SELECT t.`id`, {$tNo}, {$subj}, {$owner}, {$cEmail}, {$cName} AS contact_name "
                . "FROM `{$ticketsTable}` t "
                . "LEFT JOIN `{$relTable}` r ON r.`ticket_id` = t.`id` "
                . "LEFT JOIN `{$contactsTable}` c ON c.`id` = r.`contact_id` "
                . 'WHERE t.`id` = :ticket_id ORDER BY r.`contact_id` ASC LIMIT 1';
        }

        return $this->sqlRepo?->fetchRow(
            $sql,
            [':ticket_id' => $id],
            'Failed to fetch ticket specific email context'
        );
    }

    private function buildContactNameExpr(PDO $pdo, string $contactsTable, string $alias): string
    {
        $cols = [];
        foreach (['first_name' => 'firstname', 'last_name' => 'lastname'] as $primary => $alt) {
            if (SqlTableSchemaHelper::hasColumn($pdo, $contactsTable, $primary)) {
                $cols[] = "{$alias}`{$primary}`";
            } elseif (SqlTableSchemaHelper::hasColumn($pdo, $contactsTable, $alt)) {
                $cols[] = "{$alias}`{$alt}`";
            }
        }

        return $cols !== [] ? "CONCAT_WS(' ', " . implode(', ', $cols) . ')' : "''";
    }
}
