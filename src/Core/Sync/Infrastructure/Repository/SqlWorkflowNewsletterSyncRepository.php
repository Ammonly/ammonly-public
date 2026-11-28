<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Domain\Repository\WorkflowNewsletterSyncRepositoryInterface;
use App\Modules\User\Newsletter\Infrastructure\Repository\SqlCrmNewsletterPartnerLookupRepository;
use PDO;

/**
 * MariaDB and SQLite implementation of WorkflowNewsletterSyncRepositoryInterface.
 *
 * Executes exclusively on the Panel Control Plane (`ammonly_dev`) with tier-scoped PDO routing
 * (`p_`, `c_`, `s_`), bound prepared statements, and explicit column lists.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SqlWorkflowNewsletterSyncRepository implements WorkflowNewsletterSyncRepositoryInterface
{
    public const int CATEGORY_PICKLIST_ID = 221;
    private const array SHOP_PICKLIST_MODULE_NAMES = ['shop_newsletter', 'newsletter', 'users', 'shop_customers'];

    private const array KNOWN_TABLES = [
        'c_mod_newsletter_records', 's_mod_newsletter_subscriptions',
        'p_core_picklist_records', 'p_core_picklist_value_records',
        'c_core_picklist_records', 'c_core_picklist_value_records',
        's_core_picklist_records', 's_core_picklist_value_records',
        's_core_module_records', 'p_core_sync_queue_records',
    ];

    private const array CRM_COLUMNS = [
        'id', 'first_name', 'last_name', 'email', 'categories', 'newsletter_status',
        'related_party_ref', 'company_id', 'partner_id', 'contact_id', 'source',
        'language_code', 'consent_version', 'category_states_json', 'subscribed_at',
        'confirmed_at', 'unsubscribed_at', 'special_access', 'updated_at', 'created_by', 'owner',
    ];

    private const array SHOP_COLUMNS = [
        'id', 'email', 'first_name', 'last_name', 'categories', 'pending_categories',
        'category_states_json', 'status', 'source', 'language_code', 'consent_version',
        'subscribed_at', 'confirmed_at', 'unsubscribed_at', 'special_access', 'updated_at', 'created_by', 'owner',
    ];

    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    private readonly PanelNewsletterTierConnectionPool $pool;
    private readonly SqlCrmNewsletterPartnerLookupRepository $partnerLookup;

    public function __construct(
        PDO $pdo,
        ?SqlCrmNewsletterPartnerLookupRepository $partnerLookup = null,
        ?PanelNewsletterTierConnectionPool $pool = null
    ) {
        $this->pool = $pool ?? new PanelNewsletterTierConnectionPool($pdo, $pdo, $pdo);
        $this->partnerLookup = $partnerLookup ?? new SqlCrmNewsletterPartnerLookupRepository($this->pool->crm());
    }

    public static function fromPanelEnvironment(PDO $panelPdo): self
    {
        $pool = PanelNewsletterTierConnectionPool::fromEnvironment($panelPdo);

        return new self($panelPdo, new SqlCrmNewsletterPartnerLookupRepository($pool->crm()), $pool);
    }

    public function canAccessTier(string $tier): bool
    {
        return match ($tier) {
            'crm'   => $this->tableExists('c_mod_newsletter_records'),
            'shop'  => $this->tableExists('s_mod_newsletter_subscriptions'),
            default => false,
        };
    }

    public function replicateCategoryPicklistToShop(): int
    {
        if (!$this->tableExists('s_core_picklist_records') || !$this->tableExists('s_core_picklist_value_records')) {
            return 0;
        }
        $srcPrefix = $this->resolvePicklistSourcePrefix();
        if ($srcPrefix === null) {
            return 0;
        }
        $this->upsertShopPicklistHeader($srcPrefix);

        return $this->upsertShopPicklistValues($srcPrefix);
    }

    public function findShopSubscriptionById(int $shopSubId): ?array
    {
        return $shopSubId > 0
            ? $this->fetchSingleRow('s_mod_newsletter_subscriptions', self::SHOP_COLUMNS, 'id', $shopSubId)
            : null;
    }

    public function findShopSubscriptionByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));

        return $clean !== ''
            ? $this->fetchSingleRow('s_mod_newsletter_subscriptions', self::SHOP_COLUMNS, 'email', $clean)
            : null;
    }

    public function findCrmNewsletterById(int $crmRecordId): ?array
    {
        return $crmRecordId > 0
            ? $this->fetchSingleRow('c_mod_newsletter_records', self::CRM_COLUMNS, 'id', $crmRecordId)
            : null;
    }

    public function findCrmNewsletterByEmail(string $email): ?array
    {
        $clean = strtolower(trim($email));

        return $clean !== ''
            ? $this->fetchSingleRow('c_mod_newsletter_records', self::CRM_COLUMNS, 'email', $clean)
            : null;
    }

    /**
     * @param list<string> $columns
     * @return array<string, mixed>|null
     */
    private function fetchSingleRow(string $table, array $columns, string $whereCol, int|string $val): ?array
    {
        if (!$this->tableExists($table)) {
            return null;
        }
        $cols = '`' . implode('`, `', $columns) . '`';
        $pdo = $this->pool->pdoForTable($table);
        $stmt = $pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `{$whereCol}` = :v LIMIT 1");
        $stmt->execute([':v' => $val]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function resolveCrmPartnerAndContactByEmail(string $email): ?array
    {
        return $this->partnerLookup->findContactAndOrganizationByEmail($email);
    }

    public function upsertCrmNewsletterRecord(array $payload, ?int $existingCrmId = null): int
    {
        return $this->upsertRecord('c_mod_newsletter_records', self::CRM_COLUMNS, $payload, $existingCrmId);
    }

    public function upsertShopSubscriptionRecord(array $payload, ?int $existingShopId = null): int
    {
        return $this->upsertRecord('s_mod_newsletter_subscriptions', self::SHOP_COLUMNS, $payload, $existingShopId);
    }

    /**
     * @param list<string>         $columns
     * @param array<string, mixed> $payload
     */
    private function upsertRecord(string $table, array $columns, array $payload, ?int $existingId): int
    {
        $writable = array_diff($columns, ['id']);
        $filtered = $this->tableExists($table) ? array_intersect_key($payload, array_flip($writable)) : [];
        if ($filtered === []) {
            return 0;
        }

        if ($existingId !== null && $existingId > 0) {
            unset($filtered['created_by'], $filtered['owner']);
            $this->executeUpdate($table, $existingId, $filtered);
            return $existingId;
        }

        $filtered['created_by'] = (int) ($filtered['created_by'] ?? 1);
        $filtered['owner'] = (int) ($filtered['owner'] ?? 1);

        return $this->executeInsert($table, $filtered);
    }

    public function findShopSubscriptionIdsForReconciliation(int $limit = 100): array
    {
        return ($this->canAccessTier('shop') && $this->canAccessTier('crm'))
            ? $this->pool->findShopReconciliationIds($limit)
            : [];
    }

    public function findCrmNewsletterIdsForReconciliation(int $limit = 100): array
    {
        return ($this->canAccessTier('shop') && $this->canAccessTier('crm'))
            ? $this->pool->findCrmReconciliationIds($limit)
            : [];
    }

    public function enqueueRetryJob(
        string $sourceTier, string $targetTier, string $moduleName,
        int $sourceRecordId, string $operation, string $errorMessage
    ): void {
        if (!$this->tableExists('p_core_sync_queue_records')) {
            return;
        }
        $stmt = $this->pool->panel()->prepare(
            'INSERT INTO `p_core_sync_queue_records` (`profile_id`, `trace_id`, `source_tier`, `target_tier`, '
            . '`module_name`, `source_record_id`, `operation`, `status`, `error_message`) '
            . 'VALUES (2, :tid, :st, :tt, :mod, :srid, :op, \'pending\', :err)'
        );
        $stmt->execute([
            ':tid' => bin2hex(random_bytes(16)), ':st' => $sourceTier, ':tt' => $targetTier,
            ':mod' => $moduleName, ':srid' => $sourceRecordId, ':op' => $operation,
            ':err' => substr($errorMessage, 0, 1000),
        ]);
    }

    private function resolvePicklistSourcePrefix(): ?string
    {
        foreach (['p_', 'c_'] as $prefix) {
            if ($this->tableExists($prefix . 'core_picklist_records')
                && $this->tableExists($prefix . 'core_picklist_value_records')) {
                return $prefix;
            }
        }

        return null;
    }

    private function upsertShopPicklistHeader(string $srcPrefix): void
    {
        $srcTable = $srcPrefix . 'core_picklist_records';
        $srcPdo = $this->pool->pdoForTable($srcTable);
        $stmt = $srcPdo->prepare(
            "SELECT `name`, `label`, `description`, `is_active` FROM `{$srcTable}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => self::CATEGORY_PICKLIST_ID]);
        $header = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($header)) {
            return;
        }
        $shopPdo = $this->pool->shop();
        $existsStmt = $shopPdo->prepare('SELECT 1 FROM `s_core_picklist_records` WHERE `id` = :id LIMIT 1');
        $existsStmt->execute([':id' => self::CATEGORY_PICKLIST_ID]);
        if ($existsStmt->fetchColumn() !== false) {
            $sql = 'UPDATE `s_core_picklist_records` '
                . 'SET `label` = :lbl, `description` = :dsc, `is_active` = :act WHERE `id` = :id';
            $shopPdo->prepare($sql)->execute([
                ':lbl' => (string) $header['label'], ':dsc' => $header['description'],
                ':act' => (int) $header['is_active'], ':id' => self::CATEGORY_PICKLIST_ID,
            ]);
            return;
        }
        $sql = 'INSERT INTO `s_core_picklist_records` '
            . '(`id`, `module_id`, `name`, `label`, `description`, `is_active`, `is_system`, `status`, '
            . '`special_access`, `created_by`, `owner`) '
            . 'VALUES (:id, :mid, :nm, :lbl, :dsc, :act, 1, \'active\', 1, 1, 1)';
        $shopPdo->prepare($sql)->execute([
            ':id' => self::CATEGORY_PICKLIST_ID, ':mid' => $this->resolveShopPicklistModuleId(),
            ':nm' => (string) $header['name'], ':lbl' => (string) $header['label'],
            ':dsc' => $header['description'], ':act' => (int) $header['is_active'],
        ]);
    }

    private function resolveShopPicklistModuleId(): int
    {
        if (!$this->tableExists('s_core_module_records')) {
            return 0;
        }
        $shopPdo = $this->pool->shop();
        foreach (self::SHOP_PICKLIST_MODULE_NAMES as $moduleName) {
            $stmt = $shopPdo->prepare('SELECT `id` FROM `s_core_module_records` WHERE `name` = :name LIMIT 1');
            $stmt->execute([':name' => $moduleName]);
            $id = $stmt->fetchColumn();
            if ($id !== false && (int) $id > 0) {
                return (int) $id;
            }
        }

        return 0;
    }

    private function upsertShopPicklistValues(string $srcPrefix): int
    {
        $srcTable = $srcPrefix . 'core_picklist_value_records';
        $srcPdo = $this->pool->pdoForTable($srcTable);
        $stmt = $srcPdo->prepare(
            'SELECT `id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`, '
            . '`is_default`, `is_editable`, `is_active` '
            . "FROM `{$srcTable}` WHERE `picklist_id` = :pid ORDER BY `sort_order`, `id`"
        );
        $stmt->execute([':pid' => self::CATEGORY_PICKLIST_ID]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $this->upsertSingleShopPicklistValue($row);
        }

        return count($rows);
    }

    /** @param array<string, mixed> $row */
    private function upsertSingleShopPicklistValue(array $row): void
    {
        $shopPdo = $this->pool->shop();
        $valId = (int) $row['id'];
        $check = $shopPdo->prepare('SELECT 1 FROM `s_core_picklist_value_records` WHERE `id` = :id LIMIT 1');
        $check->execute([':id' => $valId]);
        $params = [
            ':id' => $valId, ':lbl' => (string) $row['label'], ':srt' => (int) $row['sort_order'],
            ':clr' => $row['color'], ':ico' => $row['icon_class'],
            ':def' => (int) $row['is_default'], ':act' => (int) $row['is_active'],
        ];
        if ($check->fetchColumn() !== false) {
            $sql = 'UPDATE `s_core_picklist_value_records` SET `label` = :lbl, `sort_order` = :srt, '
                . '`color` = :clr, `icon_class` = :ico, `is_default` = :def, `is_active` = :act WHERE `id` = :id';
            $shopPdo->prepare($sql)->execute($params);
            return;
        }
        $sql = 'INSERT INTO `s_core_picklist_value_records` '
            . '(`id`, `picklist_id`, `value`, `short_code`, `label`, `sort_order`, `color`, `icon_class`, '
            . '`is_default`, `is_editable`, `is_active`, `created_by`, `owner`) '
            . 'VALUES (:id, :pid, :val, :sc, :lbl, :srt, :clr, :ico, :def, :edt, :act, 1, 1)';
        $shopPdo->prepare($sql)->execute($params + [
            ':pid' => self::CATEGORY_PICKLIST_ID, ':val' => (string) $row['value'],
            ':sc' => $row['short_code'], ':edt' => (int) ($row['is_editable'] ?? 1),
        ]);
    }

    /** @param array<string, mixed> $fields */
    private function executeInsert(string $table, array $fields): int
    {
        $pdo = $this->pool->pdoForTable($table);
        $cols = array_keys($fields);
        $colSql = '`' . implode('`, `', $cols) . '`';
        $valSql = ':' . implode(', :', $cols);
        $params = [];
        foreach ($fields as $col => $val) {
            $params[":{$col}"] = $val;
        }
        $pdo->prepare("INSERT INTO `{$table}` ({$colSql}) VALUES ({$valSql})")->execute($params);

        return (int) $pdo->lastInsertId();
    }

    /** @param array<string, mixed> $fields */
    private function executeUpdate(string $table, int $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $pdo = $this->pool->pdoForTable($table);
        $sets = [];
        $params = [':id' => $id];
        foreach ($fields as $col => $val) {
            $sets[] = "`{$col}` = :u_{$col}";
            $params[":u_{$col}"] = $val;
        }
        $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . ' WHERE `id` = :id';
        $pdo->prepare($sql)->execute($params);
    }

    private function tableExists(string $table): bool
    {
        if (!in_array($table, self::KNOWN_TABLES, true)) {
            return false;
        }
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }
        $pdo = $this->pool->pdoForTable($table);
        $isSqlite = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $this->tableExistsCache[$table] = ($stmt->fetchColumn() !== false);
    }
}
