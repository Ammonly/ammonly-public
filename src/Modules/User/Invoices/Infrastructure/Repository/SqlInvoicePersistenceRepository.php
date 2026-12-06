<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\User\Invoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\User\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;
use PDO;

/**
 * Parameterized PDO implementation of InvoicePersistenceRepositoryInterface.
 */
final readonly class SqlInvoicePersistenceRepository implements InvoicePersistenceRepositoryInterface
{
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::crm()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    public function runInTransaction(callable $callback): mixed
    {
        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        $committed = false;

        try {
            $result = $callback();
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $committed = true;

            return $result;
        } finally {
            if ($ownsTx && !$committed && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    public function findInvoiceById(int $invoiceId, bool $forUpdate = false): ?array
    {
        $lock = $this->resolveForUpdateClause($forUpdate);
        $sql = sprintf(
            'SELECT `id`, `invoice_number`, `subject`, `invoice_kind`, `invoice_status`, `buyer_entity_type`, '
            . '`calculation_basis`, `structure_id`, `company_id`, `contact_id`, `order_id`, `contract_id`, '
            . '`corrected_invoice_id`, `issue_date`, `issue_place`, `sale_date`, `period_from`, `period_to`, '
            . '`payment_due_date`, `paid_date`, `payment_method_code`, `payment_status`, `bank_account_iban`, '
            . '`currency`, `currency_id`, `exchange_rate`, `currency_rate_date`, `currency_table_no`, '
            . '`subtotal`, `discount_total`, `tax_total`, `tax_total_pln`, `grand_total`, `paid_amount`, '
            . '`remaining_amount`, `advance_deducted_gross`, `is_cash_method_p16`, `is_self_billing_p17`, '
            . '`is_reverse_charge_p18`, `is_split_payment_p18a`, `is_tax_exempt_p19`, `tax_exemption_legal_basis`, '
            . '`margin_procedure`, `correction_reason`, `correction_type`, `seller_snapshot_json`, '
            . '`buyer_snapshot_json`, `third_parties_json`, `corrected_invoices_json`, `tax_buckets_json`, '
            . '`settlement_json`, `additional_descriptions_json`, `structured_attachment_json`, `footer_notes`, '
            . '`ksef_issue_mode`, `ksef_sync_status`, `ksef_number`, `ksef_session_ref`, `ksef_invoice_ref`, '
            . '`ksef_upo_ref`, `ksef_xml_sha256`, `ksef_qr_verification_url`, `ksef_qr_certificate_url`, '
            . '`ksef_accepted_at`, `accepted_at`, `accepted_by`, `is_immutable`, `is_shared`, `special_access`, '
            . '`created_by`, `owner` FROM `%smod_invoices_records` '
            . 'WHERE `id` = :id AND `special_access` != 3 LIMIT 1%s',
            $this->prefix,
            $lock
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findInvoiceLines(int $invoiceId): array
    {
        $sql = sprintf(
            'SELECT `id`, `record_id`, `item_id`, `item_type`, `item_name`, `pkwiu`, `cn_code`, `gtin_ean`, '
            . '`gtu_code`, `calculation_basis`, `is_before_correction`, `currency`, `unit`, `quantity`, '
            . '`unit_price`, `unit_price_gross`, `discount_percent`, `discount_amount`, `purchase_cost`, '
            . '`net_amount`, `tax_percent`, `tax_code`, `tax_amount`, `gross_amount`, `sort_order` '
            . 'FROM `%smod_invoices_inventory` WHERE `record_id` = :rid ORDER BY `sort_order` ASC, `id` ASC',
            $this->prefix
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':rid' => $invoiceId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findOrderById(int $orderId, bool $forUpdate = false): ?array
    {
        $lock = $this->resolveForUpdateClause($forUpdate);
        $sql = sprintf(
            'SELECT `id`, `subject`, `order_number`, `order_status`, `company_id`, `account_id`, `currency`, '
            . '`currency_id`, `exchange_rate`, `subtotal`, `discount_total`, `tax_total`, `grand_total`, '
            . '`sales_document_ref`, `invoicing_status`, `invoiced_gross_total`, `invoiced_advance_gross`, '
            . '`special_access`, `owner`, `created_by` FROM `%smod_orders_records` '
            . 'WHERE `id` = :id AND `special_access` != 3 LIMIT 1%s',
            $this->prefix,
            $lock
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findOrderLines(int $orderId): array
    {
        $sql = sprintf(
            'SELECT `id`, `item_id`, `item_type`, `item_name`, `currency`, `unit`, `quantity`, `unit_price`, '
            . '`discount_percent`, `discount_amount`, `purchase_cost`, `net_amount`, `tax_percent`, `tax_code`, '
            . '`tax_amount`, `gross_amount`, `sort_order` '
            . 'FROM `%smod_orders_inventory` WHERE `record_id` = :rid ORDER BY `sort_order` ASC, `id` ASC',
            $this->prefix
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':rid' => $orderId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findCompanyById(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        $sql = sprintf(
            'SELECT `id`, `name`, `tax_identifier`, `address_street`, `address_building_number`, '
            . '`address_apartment_number`, `address_postal_code`, `address_city`, `address_country`, `email` '
            . 'FROM `%smod_companies_records` WHERE `id` = :id AND `special_access` = 1 LIMIT 1',
            $this->prefix
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $companyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findContactById(int $contactId): ?array
    {
        if ($contactId <= 0) {
            return null;
        }
        $sql = sprintf(
            'SELECT `id`, `first_name`, `last_name`, `email`, `phone`, `address_street`, `address_postal_code`, '
            . '`address_city`, `address_country` FROM `%smod_contacts_records` '
            . 'WHERE `id` = :id AND `special_access` = 1 LIMIT 1',
            $this->prefix
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $contactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findDefaultStructure(?int $structureId = null): ?array
    {
        $where = $structureId !== null && $structureId > 0
            ? 'WHERE `id` = :id AND `special_access` = 1'
            : 'WHERE `special_access` = 1 ORDER BY `sort_order` ASC, `id` ASC';
        $sql = sprintf(
            'SELECT `id`, `name`, `tax_identifier`, `address_street`, `address_building_number`, '
            . '`address_postal_code`, `address_city`, `address_country`, `default_issue_place`, '
            . '`invoice_bank_accounts_json`, `jst_flag`, `vat_group_gv_flag` '
            . 'FROM `%smod_structure_records` %s LIMIT 1',
            $this->prefix,
            $where
        );
        $stmt = $this->pdo->prepare($sql);
        $params = $structureId !== null && $structureId > 0 ? [':id' => $structureId] : [];
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findAcceptedAdvancesForOrder(int $orderId): array
    {
        $sql = sprintf(
            'SELECT `id`, `invoice_number`, `ksef_number`, `subtotal`, `tax_total`, `grand_total` '
            . 'FROM `%smod_invoices_records` '
            . 'WHERE `order_id` = :oid AND `invoice_kind` = :kind AND `invoice_status` = :st '
            . 'AND `special_access` = 1 ORDER BY `id` ASC',
            $this->prefix
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':oid' => $orderId, ':kind' => 'ZAL', ':st' => 'accepted']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function insertInvoiceWithLines(array $invoiceData, array $lines): int
    {
        return $this->runInTransaction(function () use ($invoiceData, $lines): int {
            $invoiceId = $this->insertRow($this->prefix . 'mod_invoices_records', $invoiceData);
            foreach ($lines as $idx => $line) {
                $line['record_id'] = $invoiceId;
                $line['sort_order'] ??= ($idx + 1) * 10;
                $this->insertRow($this->prefix . 'mod_invoices_inventory', $line);
            }

            return $invoiceId;
        });
    }

    public function updateInvoiceFields(int $invoiceId, array $changes): void
    {
        $this->updateRowById($this->prefix . 'mod_invoices_records', $invoiceId, $changes);
    }

    public function updateOrderInvoicingState(int $orderId, array $changes): void
    {
        $this->updateRowById($this->prefix . 'mod_orders_records', $orderId, $changes);
    }

    public function saveAdvanceAllocations(int $settlementInvoiceId, array $allocations): void
    {
        $table = $this->prefix . 'rel_invoice_advances';
        foreach ($allocations as $alloc) {
            $this->insertRow($table, [
                'settlement_invoice_id' => $settlementInvoiceId,
                'advance_invoice_id' => (int) ($alloc['advance_invoice_id'] ?? 0),
                'advance_invoice_number' => (string) ($alloc['advance_invoice_number'] ?? ''),
                'advance_ksef_number' => $alloc['advance_ksef_number'] ?? null,
                'allocated_net' => (string) ($alloc['allocated_net'] ?? '0.00'),
                'allocated_tax' => (string) ($alloc['allocated_tax'] ?? '0.00'),
                'allocated_gross' => (string) ($alloc['allocated_gross'] ?? '0.00'),
            ]);
        }
    }

    public function saveFrozenKsefDocument(
        int $invoiceId,
        string $fa3Xml,
        string $sha256Hex,
        string $sha256Base64Url,
        ?string $offlineCertSerial = null,
        ?string $offlineSignatureBase64Url = null,
    ): void {
        $delStmt = $this->pdo->prepare(
            "DELETE FROM `{$this->prefix}mod_invoice_ksef_documents` WHERE `invoice_id` = :id"
        );
        $delStmt->execute([':id' => $invoiceId]);

        $this->insertRow($this->prefix . 'mod_invoice_ksef_documents', [
            'invoice_id' => $invoiceId,
            'schema_version' => 'FA (3) 1-0E',
            'fa3_xml' => $fa3Xml,
            'xml_sha256_hex' => $sha256Hex,
            'xml_sha256_base64url' => $sha256Base64Url,
            'offline_cert_serial' => $offlineCertSerial,
            'offline_signature_base64url' => $offlineSignatureBase64Url,
        ]);
    }

    public function findKsefDocument(int $invoiceId): ?array
    {
        $sql = sprintf(
            'SELECT `id`, `invoice_id`, `schema_version`, `fa3_xml`, `xml_sha256_hex`, `xml_sha256_base64url`, '
            . '`upo_xml`, `upo_sha256_hex`, `offline_cert_serial`, `offline_signature_base64url` '
            . 'FROM `%smod_invoice_ksef_documents` WHERE `invoice_id` = :id LIMIT 1',
            $this->prefix
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function saveUpoDocument(int $invoiceId, string $upoXml, string $upoSha256Hex): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `{$this->prefix}mod_invoice_ksef_documents` "
            . 'SET `upo_xml` = :upo, `upo_sha256_hex` = :hash WHERE `invoice_id` = :id'
        );
        $stmt->execute([':upo' => $upoXml, ':hash' => $upoSha256Hex, ':id' => $invoiceId]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function insertRow(string $table, array $data): int
    {
        SqlIdentifierValidator::assertIdentifier($table);
        $cols = [];
        $placeholders = [];
        $params = [];
        foreach ($data as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $cols[] = "`{$col}`";
            $placeholders[] = ":{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $placeholders));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function updateRowById(string $table, int $id, array $changes): void
    {
        if ($changes === []) {
            return;
        }
        SqlIdentifierValidator::assertIdentifier($table);
        $sets = [];
        $params = [':_id' => $id];
        foreach ($changes as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $sets[] = "`{$col}` = :{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('UPDATE `%s` SET %s WHERE `id` = :_id', $table, implode(', ', $sets));
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function resolveForUpdateClause(bool $forUpdate): string
    {
        if (!$forUpdate || !$this->pdo->inTransaction()) {
            return '';
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return in_array($driver, ['mysql', 'pgsql'], true) ? ' FOR UPDATE' : '';
    }
}
