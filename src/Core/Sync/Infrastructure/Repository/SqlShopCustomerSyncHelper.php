<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\CrmIdentityResolverService;
use PDO;

/**
 * Schema metadata and customer entity (company/contact) persistence helper for Shop <-> CRM sync.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SqlShopCustomerSyncHelper
{
    private const array KNOWN_TABLES = [
        'c_mod_companies_records',
        'c_mod_contacts_records',
        'c_rel_companies_contacts_records',
        'c_mod_orders_records',
        'c_mod_orders_inventory',
        'c_mod_currencies_records',
        'p_mod_currencies_records',
        'p_core_sync_queue_records',
        's_mod_orders_records',
        's_mod_order_items_records',
        's_mod_companies_records',
        's_mod_contacts_records',
        's_mod_products_records',
        's_mod_services_records',
    ];

    /** @var array<string, bool> */
    private array $tableExistsCache = [];

    /** @var array<string, list<string>> */
    private array $columnsCache = [];

    private readonly PanelShopTierConnectionPool $pool;
    private readonly CrmIdentityResolverService $identityResolver;

    public function __construct(
        private readonly PDO $pdo,
        ?CrmIdentityResolverService $identityResolver = null,
        ?PanelShopTierConnectionPool $pool = null
    ) {
        $this->pool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
        $this->identityResolver = $identityResolver ?? new CrmIdentityResolverService(
            $this->pool->crm(),
            null,
            new SqlSyncIdentityMapRepository($this->pool->panel())
        );
    }

    public function getPool(): PanelShopTierConnectionPool
    {
        return $this->pool;
    }

    public function pdoForTable(string $table): PDO
    {
        return $this->pool->pdoForTable($table);
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateCrmCompany(
        string $name,
        string $vatId,
        array $cleanData,
        ?int $shopCompanyId = null
    ): ?int {
        return $this->identityResolver->resolveOrCreateCompany($name, $vatId, $cleanData, $shopCompanyId);
    }

    /** @param array<string, mixed> $cleanData */
    public function resolveOrCreateCrmContact(
        string $first,
        string $last,
        string $email,
        ?string $phone,
        ?int $crmCompanyId,
        array $cleanData,
        ?int $shopContactId = null
    ): ?int {
        return $this->identityResolver->resolveOrCreateContact(
            $first,
            $last,
            $email,
            $phone,
            $crmCompanyId,
            $cleanData,
            $shopContactId
        );
    }

    public function enqueueRetryJob(
        string $sourceTier,
        string $targetTier,
        string $moduleName,
        int $sourceRecordId,
        string $operation,
        string $errorMessage
    ): void {
        if (!$this->tableExists('p_core_sync_queue_records')) {
            return;
        }
        $stmt = $this->pool->panel()->prepare(
            'INSERT INTO `p_core_sync_queue_records` ('
            . '`profile_id`, `trace_id`, `source_tier`, `target_tier`, `module_name`, '
            . '`source_record_id`, `operation`, `status`, `error_message`'
            . ') VALUES (2, :tid, :st, :tt, :mod, :srid, :op, \'pending\', :err)'
        );
        $stmt->execute([
            ':tid'  => bin2hex(random_bytes(16)),
            ':st'   => $sourceTier,
            ':tt'   => $targetTier,
            ':mod'  => $moduleName,
            ':srid' => $sourceRecordId,
            ':op'   => $operation,
            ':err'  => substr($errorMessage, 0, 1000),
        ]);
    }

    public function tableExists(string $table): bool
    {
        if (!in_array($table, self::KNOWN_TABLES, true)) {
            return false;
        }
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }
        $targetPdo = $this->pool->pdoForTable($table);
        $isSqlite = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $targetPdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $this->tableExistsCache[$table] = ($stmt->fetchColumn() !== false);
    }

    /** @param array<string, mixed> $order */
    public function backfillCustomerCrmLinksForOrder(array &$order): void
    {
        if (!$this->tableExists('c_mod_contacts_records')) {
            return;
        }
        $shopCmpId = (int) ($order['company_id'] ?? 0);
        $crmCmpId = isset($order['crm_company_id']) && (int) $order['crm_company_id'] > 0
            ? (int) $order['crm_company_id']
            : null;
        if ($crmCmpId === null && $shopCmpId > 0 && $this->tableExists('s_mod_companies_records')) {
            $crmCmpId = $this->syncMissingShopCompanyLink($shopCmpId);
            if ($crmCmpId !== null) {
                $order['crm_company_id'] = $crmCmpId;
            }
        }
        $shopCntId = (int) ($order['contact_id'] ?? 0);
        $crmCntId = isset($order['crm_contact_id']) && (int) $order['crm_contact_id'] > 0
            ? (int) $order['crm_contact_id']
            : null;
        if ($crmCntId === null && $shopCntId > 0 && $this->tableExists('s_mod_contacts_records')) {
            $crmCntId = $this->syncMissingShopContactLink($shopCntId, $crmCmpId);
            if ($crmCntId !== null) {
                $order['crm_contact_id'] = $crmCntId;
            }
        }
    }

    private function syncMissingShopCompanyLink(int $shopCmpId): ?int
    {
        $cols = array_values(array_intersect(
            [
                'company_name', 'vat_id', 'street', 'building_number', 'apartment_number',
                'postal_code', 'city', 'country_code', 'phone', 'email',
            ],
            $this->getColumns('s_mod_companies_records')
        ));
        if (!in_array('company_name', $cols, true)) {
            return null;
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $shopPdo = $this->pool->shop();
        $stmt = $shopPdo->prepare("SELECT {$colSql} FROM `s_mod_companies_records` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $shopCmpId]);
        $cmp = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cmp) || trim((string) ($cmp['company_name'] ?? '')) === '') {
            return null;
        }
        $crmId = $this->resolveOrCreateCrmCompany(
            (string) $cmp['company_name'],
            (string) ($cmp['vat_id'] ?? ''),
            [
                'company_street'           => $cmp['street'] ?? '',
                'company_building_number'  => $cmp['building_number'] ?? '',
                'company_apartment_number' => $cmp['apartment_number'] ?? '',
                'company_postal_code'      => $cmp['postal_code'] ?? '',
                'company_city'             => $cmp['city'] ?? '',
                'company_country'          => $cmp['country_code'] ?? 'PL',
                'phone'                    => $cmp['phone'] ?? '',
                'email'                    => $cmp['email'] ?? '',
            ],
            $shopCmpId
        );
        if ($crmId !== null) {
            $shopPdo->prepare('UPDATE `s_mod_companies_records` SET `crm_company_id` = :c WHERE `id` = :id')
                ->execute([':c' => $crmId, ':id' => $shopCmpId]);
        }

        return $crmId;
    }

    private function syncMissingShopContactLink(int $shopCntId, ?int $crmCompanyId): ?int
    {
        $cols = array_values(array_intersect(
            [
                'first_name', 'last_name', 'email', 'phone', 'street',
                'building_number', 'postal_code', 'city', 'country_code',
            ],
            $this->getColumns('s_mod_contacts_records')
        ));
        if (!in_array('email', $cols, true)) {
            return null;
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $shopPdo = $this->pool->shop();
        $stmt = $shopPdo->prepare("SELECT {$colSql} FROM `s_mod_contacts_records` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $shopCntId]);
        $cnt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cnt) || trim((string) ($cnt['email'] ?? '')) === '') {
            return null;
        }
        $crmId = $this->resolveOrCreateCrmContact(
            (string) ($cnt['first_name'] ?? ''),
            (string) ($cnt['last_name'] ?? ''),
            (string) $cnt['email'],
            isset($cnt['phone']) ? (string) $cnt['phone'] : null,
            $crmCompanyId,
            [
                'street'          => $cnt['street'] ?? '',
                'building_number' => $cnt['building_number'] ?? '',
                'postal_code'     => $cnt['postal_code'] ?? '',
                'city'            => $cnt['city'] ?? '',
                'country'         => $cnt['country_code'] ?? 'PL',
            ],
            $shopCntId
        );
        if ($crmId !== null) {
            $shopPdo->prepare('UPDATE `s_mod_contacts_records` SET `crm_contact_id` = :c WHERE `id` = :id')
                ->execute([':c' => $crmId, ':id' => $shopCntId]);
        }

        return $crmId;
    }

    /** @return list<string> */
    public function getColumns(string $table): array
    {
        if (isset($this->columnsCache[$table])) {
            return $this->columnsCache[$table];
        }
        if (!$this->tableExists($table)) {
            return $this->columnsCache[$table] = [];
        }
        $targetPdo = $this->pool->pdoForTable($table);
        $isSqlite = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $stmt = $targetPdo->query($isSqlite ? "PRAGMA table_info(`{$table}`)" : "SHOW COLUMNS FROM `{$table}`");
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        $colKey = $isSqlite ? 'name' : 'Field';

        return $this->columnsCache[$table] = array_values(
            array_map(static fn(array $r): string => (string) $r[$colKey], $rows)
        );
    }

    public function isSqlite(): bool
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    }

    /**
     * Resolves the active default tax rate (`is_default = 1`) from `p_mod_tax_rates_records` when available.
     */
    public static function resolveDefaultPanelTaxRate(?PDO $pdo): ?float
    {
        $cols = $pdo !== null ? SqlTableSchemaHelper::getTableColumns($pdo, 'p_mod_tax_rates_records') : [];
        $rateCol = null;
        if (isset($cols['rate_percent'])) {
            $rateCol = 'rate_percent';
        } elseif (isset($cols['tax_rate'])) {
            $rateCol = 'tax_rate';
        }
        if ($pdo === null || $rateCol === null || !isset($cols['is_default'])) {
            return null;
        }

        $where = ['`is_default` = 1'];
        if (isset($cols['is_active'])) {
            $where[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }
        $sql = "SELECT `{$rateCol}` FROM `p_mod_tax_rates_records` WHERE " . implode(' AND ', $where) . ' LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $val = $stmt->fetchColumn();

        return ($val !== false && is_numeric($val)) ? max(0.0, (float) $val) : null;
    }

    public function resolveCrmCurrencyId(string $currencyCode): int
    {
        $normalized = strtoupper(trim($currencyCode));
        $tables = ['c_mod_currencies_records', 'p_mod_currencies_records'];
        foreach ($tables as $table) {
            $id = $normalized !== '' ? $this->queryCurrencyId($table, $normalized, false) : null;
            if ($id !== null) {
                return $id;
            }
        }
        foreach ($tables as $table) {
            $baseId = $this->queryCurrencyId($table, '', true);
            if ($baseId !== null) {
                return $baseId;
            }
        }

        return 1;
    }

    private function queryCurrencyId(string $table, string $code, bool $baseFallback): ?int
    {
        $targetPdo = $this->tableExists($table) ? $this->pdoForTable($table) : null;
        $cols = $targetPdo !== null ? SqlTableSchemaHelper::getTableColumns($targetPdo, $table) : [];
        $codeCol = null;
        if (isset($cols['code'])) {
            $codeCol = 'code';
        } elseif (isset($cols['currency_code'])) {
            $codeCol = 'currency_code';
        }
        $canQuery = isset($cols['id']) && ($baseFallback ? isset($cols['is_base']) : $codeCol !== null);
        if ($targetPdo === null || !$canQuery) {
            return null;
        }
        $accessSql = isset($cols['special_access']) ? ' AND `special_access` = 1' : '';
        $whereSql = $baseFallback ? '`is_base` = 1' : "`{$codeCol}` = :code";
        $stmt = $targetPdo->prepare("SELECT `id` FROM `{$table}` WHERE {$whereSql}{$accessSql} LIMIT 1");
        $stmt->execute($baseFallback ? [] : [':code' => $code]);
        $id = $stmt->fetchColumn();

        return ($id !== false && (int) $id > 0) ? (int) $id : null;
    }

    /** @return array<string, mixed> */
    public function fetchCrmOrderLogisticsAndPaymentMeta(int $crmOrderId): array
    {
        $cols = array_values(array_intersect(
            ['payment_status', 'invoicing_status', 'tracking_number', 'carrier_url'],
            $this->getColumns('c_mod_orders_records')
        ));
        if ($cols === []) {
            return [];
        }
        $stmt = $this->pdoForTable('c_mod_orders_records')->prepare(
            'SELECT `' . implode('`, `', $cols) . '` FROM `c_mod_orders_records` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $crmOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }
}
