<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Domain\Repository\WorkflowNewsletterSyncRepositoryInterface;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Workflows\Application\Service\Dag\WorkflowNewsletterLifecycleActionHandler;
use App\Modules\Panel\Automation\Workflows\Domain\Model\WorkflowExecutionContext;

/**
 * MariaDB and SQLite implementation of WorkflowNewsletterSyncRepositoryInterface for `event_uuid` ledgers.
 */
final class SqlWorkflowNewsletterSyncRepository implements WorkflowNewsletterSyncRepositoryInterface
{
    public const int STATUS_PICKLIST_ID = 220;
    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromPanelEnvironment(PDO $panelPdo): self
    {
        return new self($panelPdo);
    }

    public function canAccessTier(string $tier): bool
    {
        return match ($tier) {
            'workspace', 'crm' => $this->tableExists(self::crmNewsletterTable()),
            'cms', 'shop'      => $this->tableExists(self::shopNewsletterTable()),
            default            => false,
        };
    }

    public function replicateCategoryPicklistToShop(): int
    {
        $shop = AppTier::cms();
        if (
            !$this->tableExists($shop->coreTable('picklist_records'))
            || !$this->tableExists($shop->coreTable('picklist_value_records'))
        ) {
            return 0;
        }
        $srcTier = $this->resolvePicklistSourceTier();
        if ($srcTier === null) {
            return 0;
        }
        $srcPdo = $this->pdo;
        $snap = (new SqlNewsletterSharedConfigRepository($srcPdo))->readPanelPicklistSnapshot($srcTier);

        return $snap['values'] === []
            ? 0
            : (new SqlNewsletterSharedConfigRepository($this->pdo))
                ->applyShopPicklistSync($snap['header'], $snap['values']);
    }

    public function findShopEventById(int $shopEventId): ?array
    {
        $cols = SqlNewsletterSystemSyncRepository::SHOP_COLUMNS;
        return $shopEventId > 0 ? $this->fetchSingleRow(self::shopNewsletterTable(), $cols, 'id', $shopEventId) : null;
    }

    public function findShopEventByUuid(string $eventUuid): ?array
    {
        $clean = trim($eventUuid);
        $cols = SqlNewsletterSystemSyncRepository::SHOP_COLUMNS;
        return $clean !== '' ? $this->fetchSingleRow(self::shopNewsletterTable(), $cols, 'event_uuid', $clean) : null;
    }

    public function findCrmEventById(int $crmEventId): ?array
    {
        $cols = SqlNewsletterSystemSyncRepository::CRM_COLUMNS;
        $row = $crmEventId > 0 ? $this->fetchSingleRow(self::crmNewsletterTable(), $cols, 'id', $crmEventId) : null;
        return $row !== null ? $this->enrichCrmRow($row) : null;
    }

    public function findCrmEventByUuid(string $eventUuid): ?array
    {
        $clean = trim($eventUuid);
        $cols = SqlNewsletterSystemSyncRepository::CRM_COLUMNS;
        $row = $clean !== '' ? $this->fetchSingleRow(self::crmNewsletterTable(), $cols, 'event_uuid', $clean) : null;
        return $row !== null ? $this->enrichCrmRow($row) : null;
    }

    public function upsertCrmEvent(array $payload, ?int $existingCrmId = null): int
    {
        $table = self::crmNewsletterTable();
        if (!$this->tableExists($table)) {
            return 0;
        }
        $uuid = trim((string) ($payload['event_uuid'] ?? ''));
        if (($existingCrmId === null || $existingCrmId <= 0) && $uuid !== '') {
            $existing = $this->findCrmEventByUuid($uuid);
            if ($existing !== null) {
                $existingCrmId = (int) $existing['id'];
            }
        }

        $id = $this->upsertRecord($table, SqlNewsletterSystemSyncRepository::CRM_COLUMNS, $payload, $existingCrmId);
        if ($id > 0 && ($existingCrmId === null || $existingCrmId <= 0) && empty($payload['contact_id'])) {
            $ctx = new WorkflowExecutionContext('sync-' . $id, 4, 'after_create', 'forms', $id, $payload);
            (new WorkflowNewsletterLifecycleActionHandler($this->pdo, AppTier::workspace()->prefix()))
                ->executeFullPipeline($ctx);
        }

        return $id;
    }

    public function upsertShopEvent(array $payload, ?int $existingShopId = null): int
    {
        $table = self::shopNewsletterTable();
        if (!$this->tableExists($table)) {
            return 0;
        }
        if (strtolower(trim((string) ($payload['newsletter_status'] ?? ''))) === 'error') {
            return 0;
        }
        $uuid = trim((string) ($payload['event_uuid'] ?? ''));
        if (($existingShopId === null || $existingShopId <= 0) && $uuid !== '') {
            $existing = $this->findShopEventByUuid($uuid);
            if ($existing !== null) {
                $existingShopId = (int) $existing['id'];
            }
        }
        $isInsert = $existingShopId === null || $existingShopId <= 0;
        if ($isInsert && empty($payload['owner']) && !empty($payload['email'])) {
            $ownerId = $this->resolveShopOwnerByEmail((string) $payload['email']);
            $payload['owner'] = $ownerId;
            $payload['created_by'] = $ownerId;
        }

        return $this->upsertRecord($table, SqlNewsletterSystemSyncRepository::SHOP_COLUMNS, $payload, $existingShopId);
    }

    public function findShopSubscriptionIdsForReconciliation(int $limit = 100): array
    {
        return ($this->canAccessTier('cms') && $this->canAccessTier('workspace'))
            ? $this->queryMissingIds(true, $limit) : [];
    }

    public function findCrmNewsletterIdsForReconciliation(int $limit = 100): array
    {
        return ($this->canAccessTier('cms') && $this->canAccessTier('workspace'))
            ? $this->queryMissingIds(false, $limit) : [];
    }

    public function enqueueRetryJob(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        int $sourceRecordId,
        string $operation,
        string $errorMessage,
    ): void {
        $queueTable = AppTier::panel()->coreTable('sync_queue_records');
        if (!$this->tableExists($queueTable)) {
            return;
        }
        $this->pdo->prepare(
            "INSERT INTO `{$queueTable}` (`profile_id`, `trace_id`, `source_tier`, `target_tier`, "
            . '`module_name`, `source_record_id`, `operation`, `status`, `error_message`) '
            . "VALUES (2, :tid, :st, :tt, :mod, :srid, :op, 'pending', :err)"
        )->execute([
            ':tid' => bin2hex(random_bytes(16)), ':st' => $sourceTier, ':tt' => $targetTier,
            ':mod' => $moduleName, ':srid' => $sourceRecordId, ':op' => $operation,
            ':err' => substr($errorMessage, 0, 1000),
        ]);
    }
    /** @param list<string> $columns @return list<string> */
    private function resolveSafeColumns(PDO $pdo, string $table, array $columns): array
    {
        $actual = array_keys(SqlTableSchemaHelper::getTableColumns($pdo, $table));
        return $actual !== [] ? array_values(array_intersect($columns, $actual)) : $columns;
    }
    /** @param list<string> $columns @return array<string, mixed>|null */
    private function fetchSingleRow(string $table, array $columns, string $whereCol, int|string $val): ?array
    {
        if (!$this->tableExists($table)) {
            return null;
        }
        $pdo = $this->pdo;
        $safeCols = $this->resolveSafeColumns($pdo, $table, $columns);
        $cols = '`' . implode('`, `', $safeCols) . '`';
        $typeFilter = in_array('form_type', $safeCols, true) ? " AND `form_type` = 'newsletter'" : '';
        $stmt = $pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `{$whereCol}` = :v{$typeFilter} LIMIT 1");
        $stmt->execute([':v' => $val]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if (!isset($row['newsletter_status']) && isset($row['submission_status'])) {
            $row['newsletter_status'] = $row['submission_status'];
        }
        return $row;
    }
    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function enrichCrmRow(array $row): array
    {
        $crmPdo = $this->pdo;
        $contactId = (int) ($row['contact_id'] ?? 0);
        $contactsTable = AppTier::workspace()->moduleTable('contacts');
        if ($contactId > 0 && $this->tableExists($contactsTable)) {
            $stmt = $crmPdo->prepare(
                "SELECT `email`, `first_name`, `last_name` FROM `{$contactsTable}` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $contactId]);
            $ct = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($ct)) {
                $row['email'] = (string) ($ct['email'] ?? '');
                $row['first_name'] = (string) ($ct['first_name'] ?? '');
                $row['last_name'] = $ct['last_name'] ?? null;
            }
        }

        $campaignId = (int) ($row['campaign_id'] ?? 0);
        $campaignsTable = AppTier::workspace()->moduleTable('campaigns');
        if ($campaignId > 0 && $this->tableExists($campaignsTable)) {
            $stmt = $crmPdo->prepare(
                "SELECT COALESCE(NULLIF(`public_name`, ''), `name`) FROM `{$campaignsTable}` WHERE `id` = :id LIMIT 1"
            );
            $stmt->execute([':id' => $campaignId]);
            $pub = trim((string) ($stmt->fetchColumn() ?: ''));
            if ($pub !== '') {
                $row['campaign_public_name'] = $pub;
            }
        }

        return $row;
    }
    private function resolveShopOwnerByEmail(string $email): int
    {
        $usersTable = AppTier::cms()->moduleTable('users');
        $clean = strtolower(trim($email));
        if ($clean === '' || !$this->tableExists($usersTable)) {
            return 1;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$usersTable}` WHERE LOWER(`email`) = :em AND `special_access` = 1 LIMIT 1"
        );
        $stmt->execute([':em' => $clean]);
        $id = (int) $stmt->fetchColumn();

        return $id > 0 ? $id : 1;
    }
    /** @param list<string> $columns @param array<string, mixed> $payload */
    private function upsertRecord(string $table, array $columns, array $payload, ?int $existingId): int
    {
        $writable = array_diff($this->resolveSafeColumns($this->pdo, $table, $columns), ['id']);
        $isInsert = $existingId === null || $existingId <= 0;
        if (isset($payload['newsletter_status']) && in_array('submission_status', $writable, true)) {
            $payload['submission_status'] = $payload['newsletter_status'];
        }
        if ($isInsert) {
            $payload['form_key'] = trim((string) ($payload['form_key'] ?? '')) ?: 'newsletter';
            $payload['form_type'] = 'newsletter';
        }
        $filtered = [];
        foreach (array_intersect_key($payload, array_flip($writable)) as $col => $val) {
            if (is_array($val)) {
                $encoded = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $val = $encoded !== false ? $encoded : '{}';
            }
            $filtered[$col] = $val;
        }
        if ($filtered === []) {
            return 0;
        }

        if (!$isInsert) {
            unset($filtered['created_by'], $filtered['owner'], $filtered['event_uuid']);
            $this->executeUpdate($table, $existingId, $filtered);

            return $existingId;
        }

        if (trim((string) ($filtered['event_uuid'] ?? '')) === '') {
            $bytes = random_bytes(16);
            $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
            $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
            $filtered['event_uuid'] = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
        }
        $filtered['created_by'] = (int) ($filtered['created_by'] ?? 1);
        $filtered['owner'] = (int) ($filtered['owner'] ?? 1);

        return $this->executeInsert($table, $filtered);
    }
    private function resolvePicklistSourceTier(): ?AppTier
    {
        foreach ([AppTier::panel(), AppTier::workspace()] as $tier) {
            if (
                $this->tableExists($tier->coreTable('picklist_records'))
                && $this->tableExists($tier->coreTable('picklist_value_records'))
            ) {
                return $tier;
            }
        }

        return null;
    }
    /** @param array<string, mixed> $fields */
    private function executeInsert(string $table, array $fields): int
    {
        $pdo = $this->pdo;
        $cols = array_keys($fields);
        $params = [];
        foreach ($fields as $col => $val) {
            $params[":{$col}"] = $val;
        }
        $sql = "INSERT INTO `{$table}` (`" . implode('`, `', $cols) . '`) VALUES (:' . implode(', :', $cols) . ')';
        $pdo->prepare($sql)->execute($params);

        return (int) $pdo->lastInsertId();
    }
    /** @param array<string, mixed> $fields */
    private function executeUpdate(string $table, int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $sets = [];
        $params = [':id' => $id];
        foreach ($fields as $col => $val) {
            $sets[] = "`{$col}` = :u_{$col}";
            $params[":u_{$col}"] = $val;
        }
        $this->pdo
            ->prepare("UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :id')
            ->execute($params);
    }
    /** @return list<int> */
    private function queryMissingIds(bool $fromCms, int $limit): array
    {
        [$src, $dst] = $fromCms
            ? [self::shopNewsletterTable(), self::crmNewsletterTable()]
            : [self::crmNewsletterTable(), self::shopNewsletterTable()];
        $cond = $fromCms
            ? 'a.`special_access` = 1 AND b.`id` IS NULL'
            : '((a.`special_access` = 1 AND b.`id` IS NULL) '
                . 'OR (a.`special_access` != 1 AND b.`special_access` = 1))';
        $stmt = $this->pdo->prepare("SELECT a.`id` FROM `{$src}` a LEFT JOIN `{$dst}` b "
            . "ON b.`event_uuid` = a.`event_uuid` AND b.`form_type` = 'newsletter' "
            . "WHERE a.`form_type` = 'newsletter' AND a.`submission_status` != 'error' "
            . "AND a.`event_uuid` != '' AND {$cond} ORDER BY a.`id` DESC LIMIT :lim");
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    private static function crmNewsletterTable(): string
    {
        return AppTier::workspace()->moduleTable('form_submissions');
    }
    private static function shopNewsletterTable(): string
    {
        return AppTier::cms()->moduleTable('form_submissions');
    }
    /** @return list<string> */
    private static function knownTables(): array
    {
        [$p, $c, $s] = [AppTier::panel(), AppTier::workspace(), AppTier::cms()];

        return [
            self::crmNewsletterTable(), self::shopNewsletterTable(),
            $c->moduleTable('contacts'), $c->moduleTable('campaigns'), $s->moduleTable('users'),
            $p->coreTable('picklist_records'), $p->coreTable('picklist_value_records'),
            $c->coreTable('picklist_records'), $c->coreTable('picklist_value_records'),
            $s->coreTable('picklist_records'), $s->coreTable('picklist_value_records'),
            $s->coreTable('module_records'), $p->coreTable('sync_queue_records'),
        ];
    }
    private function tableExists(string $table): bool
    {
        if (!in_array($table, self::knownTables(), true)) {
            return false;
        }
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }

        return $this->tableExistsCache[$table] = SqlTableSchemaHelper::tableExists($this->pdo, $table);
    }
}
