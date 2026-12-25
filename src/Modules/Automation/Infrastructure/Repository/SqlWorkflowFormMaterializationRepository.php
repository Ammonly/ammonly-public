<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Automation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Infrastructure\Repository\SqlCoreSyncOutboxRepository;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * SQL persistence repository for `#145 forms` ledger upserts, `#65 Workflows` target ticket materialization,
 * `campaigns_forms` M:M linking, and `materialized_count` telemetry updates.
 *
 * @package App\Modules\Automation\Infrastructure\Repository
 */
final readonly class SqlWorkflowFormMaterializationRepository
{
    private const string SUBMISSIONS_SUFFIX = 'mod_form_submissions_records';
    private const string STATS_SUFFIX = 'mod_form_stats_daily';
    private const string TS_SECOND = 'Y-m-d H:i:s';
    private const string TS_MICRO = 'Y-m-d H:i:s.u';

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($raw);
    }

    /** @return array<string, mixed> */
    public function fetchSubmissionRow(int $recordId): array
    {
        $subTable = $this->tablePrefix . self::SUBMISSIONS_SUFFIX;
        if ($this->pdo === null || $recordId <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $subTable)) {
            return [];
        }
        $cols = array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $subTable));
        if ($cols === []) {
            return [];
        }
        $qTable = SqlIdentifierValidator::quote($subTable);
        $selectCols = implode(', ', array_map(SqlIdentifierValidator::quote(...), $cols));
        $stmt = $this->pdo->prepare("SELECT {$selectCols} FROM {$qTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $recordId]);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return is_array($row) ? $row : [];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: int, 1: bool}
     */
    public function insertLedgerRowIfMissing(array $row, string $uuid, ?int $existingRecordId): array
    {
        $subTable = $this->tablePrefix . self::SUBMISSIONS_SUFFIX;
        $colsMeta = $this->pdo !== null ? SqlTableSchemaHelper::getTableColumns($this->pdo, $subTable) : [];
        if ($this->pdo === null || $colsMeta === []) {
            return [0, false];
        }
        $qTable = SqlIdentifierValidator::quote($subTable);
        $foundId = $this->findExistingId($qTable, $uuid, $existingRecordId);
        if ($foundId !== null) {
            return [$foundId, false];
        }

        [$cols, $phs, $bind] = [[], [], []];
        foreach ($row as $col => $val) {
            if (isset($colsMeta[$col])) {
                $cols[] = SqlIdentifierValidator::quote($col);
                $phs[] = ':' . $col;
                $bind[':' . $col] = $val;
            }
        }
        $this->pdo->prepare(
            "INSERT INTO {$qTable} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $phs) . ')'
        )->execute($bind);

        return [(int) $this->pdo->lastInsertId(), true];
    }

    public function hasWorkflowsTable(): bool
    {
        return $this->pdo !== null
            && SqlTableSchemaHelper::tableExists($this->pdo, $this->tablePrefix . 'mod_workflows_records');
    }

    public function fetchInquiryPartnerId(int $inquiryId): ?int
    {
        $inqTable = $this->tablePrefix . 'mod_inquiries_records';
        if ($this->pdo === null || $inquiryId <= 0) {
            return null;
        }
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $inqTable);
        if (!isset($cols['partner_id'])) {
            return null;
        }
        $qTable = SqlIdentifierValidator::quote($inqTable);
        $stmt = $this->pdo->prepare("SELECT `partner_id` FROM {$qTable} WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $inquiryId]);
        $val = $stmt->fetchColumn();
        $stmt->closeCursor();

        return ($val !== false && is_numeric($val) && (int) $val > 0) ? (int) $val : null;
    }

    /** @param array<string, mixed> $ticketSpec */
    public function insertSupportTicketAndEnqueueHelpdeskSync(array $ticketSpec): int
    {
        if ($this->pdo === null) {
            return 0;
        }
        $ticketsTable = $this->tablePrefix . 'mod_tickets_records';
        $colsMeta = SqlTableSchemaHelper::getTableColumns($this->pdo, $ticketsTable);
        if ($colsMeta === []) {
            return 0;
        }

        $companyId = isset($ticketSpec['company_id']) && (int) $ticketSpec['company_id'] > 0
            ? (int) $ticketSpec['company_id']
            : null;
        $syncHelpdesk = $companyId !== null && $this->isCompanyHelpdeskEnabled($companyId);
        $now = gmdate(self::TS_SECOND);
        $ticketNo = 'TCK/' . gmdate('Y') . '/FRM-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));

        $row = [
            'ticket_no'       => $ticketNo,
            'ticket_number'   => $ticketNo,
            'subject'         => mb_substr((string) $ticketSpec['subject'], 0, 255, 'UTF-8'),
            'description'     => (string) $ticketSpec['description'],
            'ticket_status'   => 'new',
            'priority'        => (string) $ticketSpec['priority'],
            'category'        => (string) $ticketSpec['category'],
            'channel'         => 'web_form',
            'contact_id'      => $ticketSpec['contact_id'],
            'company_id'      => $companyId,
            'is_sync_enabled' => $syncHelpdesk ? 1 : 0,
            'special_access'  => 1,
            'owner'           => $ticketSpec['owner_id'],
            'created_by'      => $ticketSpec['owner_id'],
            'created_at'      => $now,
            'updated_at'      => $now,
        ];

        [$cols, $phs, $bind] = [[], [], []];
        foreach ($row as $col => $val) {
            if (isset($colsMeta[$col])) {
                $cols[] = SqlIdentifierValidator::quote($col);
                $phs[] = ':' . $col;
                $bind[':' . $col] = $val;
            }
        }
        $qTable = SqlIdentifierValidator::quote($ticketsTable);
        $this->pdo->prepare(
            "INSERT INTO {$qTable} (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $phs) . ')'
        )->execute($bind);
        $ticketId = (int) $this->pdo->lastInsertId();

        $outboxTable = $this->tablePrefix . 'core_sync_outbox';
        if ($ticketId > 0 && $syncHelpdesk && SqlTableSchemaHelper::tableExists($this->pdo, $outboxTable)) {
            (new SqlCoreSyncOutboxRepository($this->pdo, AppTier::fromPrefix($this->tablePrefix)))
                ->enqueue('tickets', $ticketId, 'create', $row + ['id' => $ticketId]);
        }

        return $ticketId;
    }

    public function linkCampaignFormMm(int $campaignId, int $submissionId): void
    {
        $relTable = $this->tablePrefix . 'rel_campaigns_forms_records';
        if ($this->pdo === null || !SqlTableSchemaHelper::tableExists($this->pdo, $relTable)) {
            return;
        }
        $qRel = SqlIdentifierValidator::quote($relTable);
        $chk = $this->pdo->prepare(
            "SELECT 1 FROM {$qRel} WHERE `campaign_id` = :cid AND `form_submission_id` = :fid LIMIT 1"
        );
        $chk->execute([':cid' => $campaignId, ':fid' => $submissionId]);
        if ($chk->fetchColumn() === false) {
            $this->pdo->prepare(
                "INSERT INTO {$qRel} (`campaign_id`, `form_submission_id`) VALUES (:cid, :fid)"
            )->execute([':cid' => $campaignId, ':fid' => $submissionId]);
        }
    }

    /** @param array<string, mixed> $outcome */
    public function stampMaterializedOutcome(int $submissionId, string $formKey, array $outcome): void
    {
        if ($this->pdo === null) {
            return;
        }
        $subTable = $this->tablePrefix . self::SUBMISSIONS_SUFFIX;
        $colsMeta = SqlTableSchemaHelper::getTableColumns($this->pdo, $subTable);
        if ($submissionId > 0 && $colsMeta !== []) {
            $updates = [
                'submission_status' => 'processed',
                'contact_id'        => $outcome['contact_id'],
                'company_id'        => $outcome['company_id'],
                'campaign_id'       => $outcome['campaign_id'],
                'inquiry_id'        => $outcome['inquiry_id'],
                'ticket_id'         => $outcome['ticket_id'],
                'target_module'     => $outcome['target_module'],
                'target_record_id'  => $outcome['target_record_id'],
                'updated_at'        => gmdate(self::TS_MICRO),
            ];
            [$sets, $params] = [[], [':id' => $submissionId]];
            foreach ($updates as $col => $val) {
                if (isset($colsMeta[$col])) {
                    $sets[] = SqlIdentifierValidator::quote($col) . ' = :' . $col;
                    $params[':' . $col] = $val;
                }
            }
            $qSub = SqlIdentifierValidator::quote($subTable);
            $this->pdo->prepare("UPDATE {$qSub} SET " . implode(', ', $sets) . ' WHERE `id` = :id')->execute($params);
        }

        $this->incrementMaterializedCounter($formKey);
    }

    private function incrementMaterializedCounter(string $formKey): void
    {
        $statsTable = $this->tablePrefix . self::STATS_SUFFIX;
        if ($this->pdo === null || $formKey === '' || !SqlTableSchemaHelper::tableExists($this->pdo, $statsTable)) {
            return;
        }
        $qStats = SqlIdentifierValidator::quote($statsTable);
        $isSqlite = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite';
        $sql = $isSqlite
            ? "INSERT INTO {$qStats} (`stat_date`, `form_key`, `materialized_count`, `updated_at`) "
                . 'VALUES (:dt, :fk, 1, :now) ON CONFLICT(`stat_date`, `form_key`) DO UPDATE SET '
                . '`materialized_count` = `materialized_count` + 1, `updated_at` = excluded.`updated_at`'
            : "INSERT INTO {$qStats} (`stat_date`, `form_key`, `materialized_count`, `updated_at`) "
                . 'VALUES (:dt, :fk, 1, :now) ON DUPLICATE KEY UPDATE '
                . '`materialized_count` = `materialized_count` + 1, `updated_at` = VALUES(`updated_at`)';
        $this->pdo->prepare($sql)->execute([
            ':dt' => gmdate('Y-m-d'), ':fk' => substr($formKey, 0, 96), ':now' => gmdate(self::TS_MICRO),
        ]);
    }

    private function isCompanyHelpdeskEnabled(int $companyId): bool
    {
        assert($this->pdo !== null);
        $compTable = $this->tablePrefix . 'mod_companies_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $compTable);
        if (!isset($cols['is_helpdesk_enabled'])) {
            return false;
        }
        $qTable = SqlIdentifierValidator::quote($compTable);
        $stmt = $this->pdo->prepare(
            "SELECT `is_helpdesk_enabled` FROM {$qTable} WHERE `id` = :id AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':id' => $companyId]);
        $enabled = (int) ($stmt->fetchColumn() ?: 0) === 1;
        $stmt->closeCursor();

        return $enabled;
    }

    private function findExistingId(string $qTable, string $uuid, ?int $existingRecordId): ?int
    {
        assert($this->pdo !== null);
        $stmt = $this->pdo->prepare("SELECT `id` FROM {$qTable} WHERE `event_uuid` = :u LIMIT 1");
        $stmt->execute([':u' => $uuid]);
        $byUuid = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($byUuid !== false && (int) $byUuid > 0) {
            return (int) $byUuid;
        }
        if ($existingRecordId === null || $existingRecordId <= 0) {
            return null;
        }
        $idStmt = $this->pdo->prepare("SELECT `id` FROM {$qTable} WHERE `id` = :id LIMIT 1");
        $idStmt->execute([':id' => $existingRecordId]);
        $byId = $idStmt->fetchColumn();
        $idStmt->closeCursor();

        return ($byId !== false && (int) $byId > 0) ? (int) $byId : null;
    }
}
