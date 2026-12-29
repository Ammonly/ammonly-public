<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\WorkspaceIdentityResolverService;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Schema metadata and customer entity (company/contact) persistence helper for Shop <-> CRM sync.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SqlCmsCustomerSyncHelper
{
    private readonly WorkspaceIdentityResolverService $identityResolver;

    /** @return list<string> */
    private static function knownTables(): array
    {
        $c = AppTier::workspace();
        $p = AppTier::panel();
        $s = AppTier::cms();

        return [
            $c->moduleTable('companies'), $c->moduleTable('contacts'),
            $c->relationTable('companies_contacts_records'), $c->moduleTable('orders'),
            $c->moduleSubTable('orders_line_items'), $c->moduleTable('currencies'),
            $p->moduleTable('currencies'), $p->coreTable('sync_queue_records'),
            $s->moduleTable('orders'), $s->moduleTable('order_items'),
            $s->moduleTable('companies'), $s->moduleTable('contacts'),
            $s->moduleTable('products'), $s->moduleTable('services'),
        ];
    }

    public function __construct(
        private readonly PDO $pdo,
        ?WorkspaceIdentityResolverService $identityResolver = null
    ) {
                $this->identityResolver = $identityResolver ?? new WorkspaceIdentityResolverService(
            $this->pdo,
            null,
            new SqlSyncIdentityMapRepository($this->pdo)
        );
    }
    public function getPdo(): PDO
    {
        return $this->pdo;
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
        string $first, string $last, string $email, ?string $phone,
        ?int $crmCompanyId, array $cleanData, ?int $shopContactId = null,
    ): ?int {
        return $this->identityResolver->resolveOrCreateContact(
            $first, $last, $email, $phone, $crmCompanyId, $cleanData, $shopContactId
        );
    }

    public function enqueueRetryJob(
        string $sourceTier, string $targetTier, string $moduleName,
        int $sourceRecordId, string $operation, string $errorMessage,
    ): void {
        $panelPrefix = AppTier::panel()->prefix();
        if (!$this->tableExists(AppTier::panel()->coreTable('sync_queue_records'))) {
            return;
        }
        $stmt = $this->pdo->prepare(
            "INSERT INTO `{$panelPrefix}core_sync_queue_records` ("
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
        return in_array($table, self::knownTables(), true)
            && SqlTableSchemaHelper::tableExists($this->pdo, $table);
    }

    /** @param array<string, mixed> $order */
    public function backfillCustomerCrmLinksForOrder(array &$order): void
    {
        if (!$this->tableExists(AppTier::workspace()->moduleTable('contacts'))) {
            return;
        }
        $shopCmpId = (int) ($order['company_id'] ?? 0);
        $wsCmpId = isset($order['workspace_company_id']) && (int) $order['workspace_company_id'] > 0
            ? (int) $order['workspace_company_id']
            : null;
        if ($wsCmpId === null && $shopCmpId > 0 && $this->tableExists(AppTier::cms()->moduleTable('companies'))) {
            $wsCmpId = $this->syncMissingShopCompanyLink($shopCmpId);
            if ($wsCmpId !== null) {
                $order['workspace_company_id'] = $wsCmpId;
            }
        }
        $shopCntId = (int) ($order['contact_id'] ?? 0);
        $wsCntId = isset($order['workspace_contact_id']) && (int) $order['workspace_contact_id'] > 0
            ? (int) $order['workspace_contact_id']
            : null;
        if ($wsCntId === null && $shopCntId > 0 && $this->tableExists(AppTier::cms()->moduleTable('contacts'))) {
            $wsCntId = $this->syncMissingShopContactLink($shopCntId, $wsCmpId);
            if ($wsCntId !== null) {
                $order['workspace_contact_id'] = $wsCntId;
            }
        }
    }

    private function syncMissingShopCompanyLink(int $shopCmpId): ?int
    {
        $shopPrefix = AppTier::cms()->prefix();
        $cols = array_values(array_intersect(
            [
                'company_name', 'vat_id', 'street', 'building_number', 'apartment_number',
                'postal_code', 'city', 'country_code', 'phone', 'email',
            ],
            $this->getColumns(AppTier::cms()->moduleTable('companies'))
        ));
        if (!in_array('company_name', $cols, true)) {
            return null;
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $shopPdo = $this->pdo;
        $stmt = $shopPdo->prepare("SELECT {$colSql} FROM `{$shopPrefix}mod_companies_records` WHERE `id` = :id "
            . "LIMIT 1");
        $stmt->execute([':id' => $shopCmpId]);
        $cmp = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cmp) || trim((string) ($cmp['company_name'] ?? '')) === '') {
            return null;
        }
        return $this->resolveOrCreateCrmCompany(
            (string) $cmp['company_name'],
            (string) ($cmp['vat_id'] ?? ''),
            [
                'company_street'           => $cmp['street'] ?? '',
                'company_building_number'  => $cmp['building_number'] ?? '',
                'company_apartment_number' => $cmp['apartment_number'] ?? '',
                'company_postal_code'      => $cmp['postal_code'] ?? '',
                'company_city'             => $cmp['city'] ?? '',
                'company_country'          => $cmp['country_code'] ?? '',
                'phone'                    => $cmp['phone'] ?? '',
                'email'                    => $cmp['email'] ?? '',
            ],
            $shopCmpId
        );
    }

    private function syncMissingShopContactLink(int $shopCntId, ?int $crmCompanyId): ?int
    {
        $shopPrefix = AppTier::cms()->prefix();
        $cols = array_values(array_intersect(
            [
                'first_name', 'last_name', 'email', 'phone', 'street',
                'building_number', 'postal_code', 'city', 'country_code',
            ],
            $this->getColumns(AppTier::cms()->moduleTable('contacts'))
        ));
        if (!in_array('email', $cols, true)) {
            return null;
        }
        $colSql = '`' . implode('`, `', $cols) . '`';
        $shopPdo = $this->pdo;
        $stmt = $shopPdo->prepare("SELECT {$colSql} FROM `{$shopPrefix}mod_contacts_records` WHERE `id` = :id LIMIT 1");
        $stmt->execute([':id' => $shopCntId]);
        $cnt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($cnt) || trim((string) ($cnt['email'] ?? '')) === '') {
            return null;
        }
        return $this->resolveOrCreateCrmContact(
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
                'country'         => $cnt['country_code'] ?? '',
            ],
            $shopCntId
        );
    }

    /** @return list<string> */
    public function getColumns(string $table): array
    {
        if (!$this->tableExists($table)) {
            return [];
        }

        return array_keys(SqlTableSchemaHelper::getTableColumns($this->pdo, $table));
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
        $panelPrefix = AppTier::panel()->prefix();
        $panelTaxRatesTable = AppTier::panel()->moduleTable('tax_rates');
        $cols = $pdo !== null ? SqlTableSchemaHelper::getTableColumns($pdo, $panelTaxRatesTable) : [];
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
        $sql = "SELECT `{$rateCol}` FROM `{$panelPrefix}mod_tax_rates_records` WHERE " . implode(' AND ', $where)
            . ' LIMIT 1';
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $val = $stmt->fetchColumn();

        return ($val !== false && is_numeric($val)) ? max(0.0, (float) $val) : null;
    }

    public function resolveWorkspaceCurrencyId(string $currencyCode): int
    {
        return $this->resolveCrmCurrencyId($currencyCode);
    }

    public function resolveCrmCurrencyId(string $currencyCode): int
    {
        $normalized = strtoupper(trim($currencyCode));
        $tables = [AppTier::workspace()->moduleTable('currencies'), AppTier::panel()->moduleTable('currencies')];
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
        $targetPdo = $this->tableExists($table) ? $this->pdo : null;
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
        $crmPrefix = AppTier::workspace()->prefix();
        $cols = array_values(array_intersect(
            ['payment_status', 'invoicing_status', 'tracking_number', 'carrier_url'],
            $this->getColumns(AppTier::workspace()->moduleTable('orders'))
        ));
        if ($cols === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT `' . implode('`, `', $cols) . "` FROM `{$crmPrefix}mod_orders_records` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $crmOrderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : [];
    }

    /**
     * @param list<string>         $shopCols
     * @param array<string, mixed> $params
     */
    public function appendOrderLogisticsSyncSql(int $crmOrderId, array $shopCols, array &$params): string
    {
        $crmMeta = $this->fetchCrmOrderLogisticsAndPaymentMeta($crmOrderId);
        $extraSql = '';
        if (!empty($crmMeta['tracking_number']) && in_array('tracking_number', $shopCols, true)) {
            $extraSql .= ', `tracking_number` = :trk';
            $params[':trk'] = (string) $crmMeta['tracking_number'];
        }
        if (!empty($crmMeta['carrier_url']) && in_array('carrier_url', $shopCols, true)) {
            $extraSql .= ', `carrier_url` = :curl';
            $params[':curl'] = (string) $crmMeta['carrier_url'];
        }
        $crmPaid = ($crmMeta['payment_status'] ?? '') === 'paid'
            || ($crmMeta['invoicing_status'] ?? '') === 'invoiced';
        if ($crmPaid && in_array('payment_status', $shopCols, true)) {
            $extraSql .= ", `payment_status` = CASE WHEN `payment_status` = 'pending' "
                . "THEN 'paid' ELSE `payment_status` END";
        }

        return $extraSql;
    }
}
