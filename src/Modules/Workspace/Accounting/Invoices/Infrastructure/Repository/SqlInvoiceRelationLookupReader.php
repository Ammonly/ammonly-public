<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;
use PDOException;

/**
 * Schema-aware read-only lookup helper for CRM invoice counterparties, orders, structures,
 * relational bank accounts (`#110`), and `#80` KSeF integration configurations.
 */
final readonly class SqlInvoiceRelationLookupReader
{
    public function __construct(
        private PDO $pdo,
        private string $prefix,
    ) {
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    /** @return array<string, mixed>|null */
    public function findOrderById(int $orderId, bool $forUpdate = false): ?array
    {
        $table = $this->prefix . 'mod_orders_records';
        $cols = $this->buildSelectColumnList($table, [
            'id', 'subject', 'order_number', 'order_status', 'buyer_entity_type', 'company_id', 'contact_id',
            'account_id', 'recipient_company_id', 'payer_company_id', 'quote_id', 'contract_id',
            'project_id', 'delivery_date', 'sale_date', 'issue_date', 'currency', 'currency_id',
            'exchange_rate', 'currency_rate_date', 'currency_table_no', 'subtotal', 'discount_total', 'tax_total',
            'grand_total', 'sales_document_ref', 'invoicing_status', 'invoiced_gross_total',
            'invoiced_advance_gross', 'seller_snapshot_json', 'buyer_snapshot_json', 'recipient_snapshot_json',
            'payer_snapshot_json', 'special_access', 'owner', 'created_by',
        ]);
        $lock = $this->resolveForUpdateClause($forUpdate);
        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE `id` = :id AND `special_access` != 3 LIMIT 1%s',
            $cols,
            $table,
            $lock
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function findOrderLines(int $orderId): array
    {
        $table = $this->prefix . 'mod_orders_line_items';
        $cols = $this->buildSelectColumnList($table, [
            'id', 'item_id', 'item_type', 'item_name', 'sku', 'line_uuid', 'pkwiu', 'cn_code', 'gtin_ean', 'gtu_code',
            'is_mpp_annex15', 'currency', 'unit', 'quantity', 'unit_price', 'unit_price_gross', 'discount_percent',
            'discount_amount', 'purchase_cost', 'net_amount', 'tax_percent', 'tax_code', 'tax_amount',
            'gross_amount', 'paid_amount', 'payment_details_json', 'sort_order',
        ]);
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM `{$table}` WHERE `record_id` = :rid ORDER BY `sort_order` ASC, `id` ASC"
        );
        $stmt->execute([':rid' => $orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function findCompanyById(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        $table = $this->prefix . 'mod_companies_records';
        $cols = $this->buildSelectColumnList($table, [
            'id', 'name', 'tax_identifier', 'tax_identifier_kind', 'eori_number', 'gln_number', 'customer_code',
            'jst_flag', 'vat_group_gv_flag', 'is_related_party_tp', 'address_street', 'address_building_number',
            'address_apartment_number', 'address_postal_code', 'address_city', 'address_country', 'email', 'phone',
        ]);
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `id` = :id AND `special_access` = 1 LIMIT 1");
        $stmt->execute([':id' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findContactById(int $contactId): ?array
    {
        if ($contactId <= 0) {
            return null;
        }
        $table = $this->prefix . 'mod_contacts_records';
        $cols = $this->buildSelectColumnList($table, [
            'id', 'first_name', 'last_name', 'email', 'phone', 'address_street', 'address_postal_code',
            'address_city', 'address_country',
        ]);
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `id` = :id AND `special_access` = 1 LIMIT 1");
        $stmt->execute([':id' => $contactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findDefaultStructure(?int $structureId = null): ?array
    {
        $table = $this->prefix . 'mod_structure_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return null;
        }
        $cols = $this->buildSelectColumnList($table, [
            'id', 'name', 'full_legal_name', 'tax_identifier', 'eu_vat_prefix', 'eori_number', 'krs_number',
            'regon_number', 'bdo_number', 'ksef_internal_id', 'taxpayer_status_code', 'address_street',
            'address_building_number', 'address_postal_code', 'address_city', 'address_country',
            'default_issue_place', 'default_bank_account_id', 'invoice_bank_accounts_json', 'jst_flag',
            'vat_group_gv_flag',
        ]);
        $where = $structureId !== null && $structureId > 0
            ? 'WHERE `id` = :id AND `special_access` = 1'
            : 'WHERE `special_access` = 1 ORDER BY `sort_order` ASC, `id` ASC';
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` {$where} LIMIT 1");
        $stmt->execute($structureId !== null && $structureId > 0 ? [':id' => $structureId] : []);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findBankAccountById(int $bankAccountId): ?array
    {
        $table = $this->prefix . 'mod_bank_accounts_records';
        if ($bankAccountId <= 0 || SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return null;
        }
        $cols = $this->buildSelectColumnList($table, [
            'id', 'account_label', 'owner_type', 'structure_id', 'company_id', 'supplier_id', 'account_number_iban',
            'swift_bic', 'bank_name', 'currency', 'own_bank_account_type', 'invoice_account_description',
            'is_default', 'special_access',
        ]);
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM `{$table}` WHERE `id` = :id AND `special_access` = 1 LIMIT 1");
        $stmt->execute([':id' => $bankAccountId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findDefaultBankAccount(?int $structureId, string $currency): ?array
    {
        $table = $this->prefix . 'mod_bank_accounts_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $table) === []) {
            return null;
        }
        $cols = $this->buildSelectColumnList($table, [
            'id', 'account_label', 'owner_type', 'structure_id', 'account_number_iban', 'swift_bic',
            'bank_name', 'currency', 'own_bank_account_type', 'invoice_account_description', 'is_default',
        ]);
        $sql = "SELECT {$cols} FROM `{$table}` WHERE `owner_type` = 'own_organization' AND `special_access` = 1 "
            . 'ORDER BY (`structure_id` = :sid) DESC, (`currency` = :cur) DESC, `is_default` DESC, `id` ASC LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':sid' => (int) ($structureId ?? 0), ':cur' => strtoupper(trim($currency))]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findActiveKsefIntegration(?int $structureId = null): ?array
    {
        $table = $this->prefix . 'mod_integrations_records';
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($tableCols === []) {
            return null;
        }
        $cols = $this->buildSelectColumnList($table, [
            'id', 'name', 'driver', 'status', 'setup_status', 'target_tiers', 'api_key', 'api_url',
            'config_parameters', 'ksef_environment', 'ksef_structure_id', 'ksef_context_type', 'ksef_context_value',
            'ksef_auth_method', 'ksef_qr_base_url', 'ksef_auth_cert_pem', 'ksef_auth_private_key',
            'ksef_auth_cert_valid_to', 'ksef_offline_cert_pem', 'ksef_offline_private_key',
            'ksef_offline_cert_serial', 'ksef_offline_cert_valid_to', 'ksef_allow_production',
            'ksef_b2c_auto_send_policy', 'ksef_attachment_allowed',
        ]);
        $hasStructCol = isset($tableCols['ksef_structure_id']) && $structureId !== null && $structureId > 0;
        $orderBy = $hasStructCol
            ? 'ORDER BY (`ksef_structure_id` = :sid) DESC, (`status` = \'active\') DESC, `id` ASC'
            : 'ORDER BY (`status` = \'active\') DESC, `id` ASC';
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM `{$table}` WHERE `driver` = 'ksef_v2' AND `special_access` = 1 {$orderBy} LIMIT 1"
        );
        $stmt->execute($hasStructCol ? [':sid' => $structureId] : []);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @param list<string> $desiredColumns */
    public function buildSelectColumnList(string $table, array $desiredColumns): string
    {
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $selected = $liveCols === []
            ? $desiredColumns
            : array_values(array_filter($desiredColumns, static fn(string $c): bool => isset($liveCols[$c])));
        if ($selected === []) {
            $selected = ['id'];
        }

        return implode(', ', array_map(static fn(string $c): string => "`{$c}`", $selected));
    }

    /**
     * Searches the entire correction tree rooted at `$sourceInvoiceId` using batched level-by-level queries
     * (zero N+1 round-trips, cycle-safe) and returns the highest accepted active correction ID.
     */
    public function findLatestAcceptedCorrectionId(int $sourceInvoiceId, ?int $beforeCorrectionId = null): ?int
    {
        if ($sourceInvoiceId <= 0) {
            return null;
        }
        $table = $this->prefix . 'mod_invoices_records';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $upperBoundSql = $beforeCorrectionId !== null && $beforeCorrectionId > 0
            ? ' AND `id` < ' . $beforeCorrectionId
            : '';

        $latestId = null;
        $visited = [$sourceInvoiceId => true];
        $frontier = [$sourceInvoiceId];

        if (isset($liveCols['root_invoice_id'])) {
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$table}` WHERE `root_invoice_id` = :rid "
                . "AND `invoice_status` = 'accepted' AND `special_access` = 1{$upperBoundSql} ORDER BY `id` ASC"
            );
            $stmt->execute([':rid' => $sourceInvoiceId]);
            $this->absorbDiscoveredIds($stmt->fetchAll(PDO::FETCH_COLUMN), $visited, $frontier, $latestId);
        }

        for ($depth = 0; $depth < 50 && $frontier !== []; $depth++) {
            $placeholders = implode(', ', array_fill(0, count($frontier), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT `id` FROM `{$table}` WHERE `corrected_invoice_id` IN ({$placeholders}) "
                . "AND `invoice_status` = 'accepted' AND `special_access` = 1{$upperBoundSql} ORDER BY `id` ASC"
            );
            $stmt->execute(array_values($frontier));
            $nextFrontier = [];
            $this->absorbDiscoveredIds($stmt->fetchAll(PDO::FETCH_COLUMN), $visited, $nextFrontier, $latestId);
            $frontier = $nextFrontier;
        }

        return $latestId;
    }

    /**
     * @param list<mixed>      $rawIds
     * @param array<int, bool> $visited
     * @param list<int>        $targetFrontier
     */
    private function absorbDiscoveredIds(
        array $rawIds,
        array &$visited,
        array &$targetFrontier,
        ?int &$latestId,
    ): void {
        foreach ($rawIds as $rawId) {
            $cid = (int) $rawId;
            if ($cid > 0 && !isset($visited[$cid])) {
                $visited[$cid] = true;
                $targetFrontier[] = $cid;
                $latestId = max($latestId ?? 0, $cid);
            }
        }
    }

    public function resolveForUpdateClause(bool $forUpdate): string
    {
        if (!$forUpdate) {
            return '';
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return $this->pdo->inTransaction() && in_array($driver, ['mysql', 'pgsql'], true) ? ' FOR UPDATE' : '';
    }

    /** @return list<array<string, mixed>> */
    public function findAllAcceptedOrderAdvances(int $orderId): array
    {
        $table = $this->prefix . 'mod_invoices_records';
        $cols = $this->buildSelectColumnList($table, ['id', 'invoice_kind', 'grand_total']);
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM `{$table}` WHERE `order_id` = :oid "
            . "AND `invoice_kind` IN ('ZAL', 'KOR_ZAL') "
            . "AND `invoice_status` = 'accepted' AND `special_access` = 1 ORDER BY `id` ASC"
        );
        $stmt->execute([':oid' => $orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return ?array{0: string, 1: ?string, 2: ?string} */
    public function findCatalogCurrencyRate(string $docCurrency): ?array
    {
        $table = $this->prefix . 'mod_currencies_records';
        $cols = $docCurrency !== ''
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if (!isset($cols['code'], $cols['exchange_rate'])) {
            return null;
        }

        [$select, $where] = self::buildCatalogCurrencyQueryParts($cols);
        $resolved = null;

        try {
            $quoted = SqlIdentifierValidator::quote($table);
            $sql = 'SELECT ' . implode(', ', $select)
                . " FROM {$quoted} WHERE " . implode(' AND ', $where) . ' LIMIT 1';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':code' => $docCurrency]);
            $resolved = self::mapCatalogCurrencyRow($stmt->fetch(PDO::FETCH_ASSOC));
        } catch (PDOException $e) {
            error_log('[SqlInvoiceRelationLookupReader] findCatalogCurrencyRate failed: ' . $e->getMessage());
        }

        return $resolved;
    }

    /** @return ?array{0: string, 1: ?string, 2: ?string} */
    private static function mapCatalogCurrencyRow(mixed $row): ?array
    {
        if (!is_array($row) || !isset($row['exchange_rate']) || (float) $row['exchange_rate'] <= 0.0) {
            return null;
        }
        $rate = BigDecimal::of((string) $row['exchange_rate'])
            ->toScale(6, RoundingMode::HalfUp)
            ->__toString();
        $date = !empty($row['effective_date']) ? (string) $row['effective_date'] : null;
        $tableNo = !empty($row['rate_table_no']) ? (string) $row['rate_table_no'] : null;
        $isNonBasePlaceholder = isset($row['is_base'])
            && (int) $row['is_base'] === 0
            && BigDecimal::of($rate)->isEqualTo(BigDecimal::one())
            && ($date === null || strtoupper(trim((string) $tableNo)) === 'BASE');

        return $isNonBasePlaceholder ? null : [$rate, $date, $tableNo];
    }

    /**
     * @param array<string, mixed> $cols
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function buildCatalogCurrencyQueryParts(array $cols): array
    {
        $select = ['`exchange_rate`'];
        if (isset($cols['is_base'])) {
            $select[] = '`is_base`';
        }
        if (isset($cols['effective_date'])) {
            $select[] = '`effective_date`';
        }
        if (isset($cols['rate_table_no'])) {
            $select[] = '`rate_table_no`';
        }
        $where = ['`code` = :code'];
        if (isset($cols['is_active'])) {
            $where[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $where[] = '`special_access` = 1';
        }

        return [$select, $where];
    }
}
