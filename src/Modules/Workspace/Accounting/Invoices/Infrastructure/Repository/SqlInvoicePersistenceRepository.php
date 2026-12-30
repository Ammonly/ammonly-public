<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\Invoices\Domain\Repository\InvoicePersistenceRepositoryInterface;

/**
 * Parameterized PDO implementation of InvoicePersistenceRepositoryInterface.
 */
final readonly class SqlInvoicePersistenceRepository implements InvoicePersistenceRepositoryInterface
{
    private string $prefix;
    private SqlInvoiceRelationLookupReader $lookupReader;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::workspace()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
        $this->lookupReader = new SqlInvoiceRelationLookupReader($this->pdo, $this->prefix);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function prefix(): string
    {
        return $this->prefix;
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
        $table = $this->prefix . 'mod_invoices_records';
        $cols = $this->lookupReader->buildSelectColumnList($table, [
            'id', 'invoice_number', 'draft_code', 'subject', 'invoice_kind', 'tax_regime_preset', 'invoice_status',
            'buyer_entity_type', 'calculation_basis', 'structure_id', 'company_id', 'contact_id',
            'recipient_company_id', 'payer_company_id', 'recipient_role_code', 'order_id', 'quote_id',
            'proforma_id', 'contract_id',
            'project_id', 'ticket_id', 'corrected_invoice_id', 'root_invoice_id', 'seller_bank_account_id',
            'factor_bank_account_id', 'issue_date', 'issue_place', 'sale_date_mode', 'sale_date', 'period_from',
            'period_to', 'payment_due_date', 'payment_term_quantity', 'payment_term_unit', 'payment_term_event',
            'paid_date', 'payment_method_code', 'payment_method_custom', 'payment_status', 'bank_account_iban',
            'currency', 'currency_id', 'exchange_rate', 'currency_rate_date', 'currency_table_no', 'subtotal',
            'discount_total', 'tax_total', 'tax_total_pln', 'grand_total', 'paid_amount', 'remaining_amount',
            'advance_deducted_gross', 'order_gross_total', 'amount_before_correction_p15zk',
            'rate_before_correction_zk', 'is_cash_method_p16', 'is_self_billing_p17', 'is_reverse_charge_p18',
            'is_split_payment_p18a', 'is_tax_exempt_p19', 'tax_exemption_basis_kind', 'tax_exemption_legal_basis',
            'is_triangular_p23', 'is_receipt_invoice_fp', 'is_related_party_tp', 'is_excise_refund',
            'is_oss_procedure', 'margin_procedure', 'correction_reason', 'correction_type', 'corrected_period_text',
            'corrected_number_override', 'seller_snapshot_json', 'buyer_snapshot_json', 'recipient_snapshot_json',
            'payer_snapshot_json', 'third_parties_json',
            'authorized_party_json', 'corrected_seller_snapshot_json', 'corrected_buyer_snapshot_json',
            'corrected_invoices_json', 'advance_order_snapshot_json', 'tax_buckets_json', 'settlement_json',
            'additional_descriptions_json', 'structured_attachment_json', 'footer_notes', 'ksef_issue_mode',
            'ksef_sync_status', 'ksef_number', 'ksef_session_ref', 'ksef_invoice_ref', 'ksef_upo_ref',
            'ksef_xml_sha256', 'ksef_qr_verification_url', 'ksef_qr_certificate_url', 'ksef_accepted_at',
            'ksef_offline_deadline_at', 'accepted_at', 'accepted_by', 'is_immutable', 'is_shared',
            'special_access', 'created_by', 'owner',
        ]);
        $lock = $this->lookupReader->resolveForUpdateClause($forUpdate);
        $sql = sprintf(
            'SELECT %s FROM `%s` WHERE `id` = :id AND `special_access` != 3 LIMIT 1%s',
            $cols,
            $table,
            $lock
        );
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $invoiceId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function findInvoiceLines(int $invoiceId): array
    {
        $table = $this->prefix . 'mod_invoices_line_items';
        $cols = $this->lookupReader->buildSelectColumnList($table, [
            'id', 'record_id', 'item_id', 'item_type', 'item_name', 'sku', 'line_uuid', 'pkwiu', 'cn_code', 'pkob',
            'gtin_ean', 'gtu_code', 'procedure_code', 'calculation_basis', 'is_before_correction', 'is_mpp_annex15',
            'is_margin_line', 'currency', 'unit', 'quantity', 'unit_price', 'unit_price_gross', 'discount_percent',
            'discount_amount', 'purchase_cost', 'net_amount', 'tax_percent', 'tax_code', 'oss_vat_rate',
            'tax_amount', 'gross_amount', 'paid_amount', 'payment_details_json', 'supply_date_p6a', 'excise_amount',
            'sort_order',
        ]);
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM `{$table}` WHERE `record_id` = :rid ORDER BY `sort_order` ASC, `id` ASC"
        );
        $stmt->execute([':rid' => $invoiceId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findOrderById(int $orderId, bool $forUpdate = false): ?array
    {
        return $this->lookupReader->findOrderById($orderId, $forUpdate);
    }

    public function findOrderLines(int $orderId): array
    {
        return $this->lookupReader->findOrderLines($orderId);
    }

    public function findCompanyById(int $companyId): ?array
    {
        return $this->lookupReader->findCompanyById($companyId);
    }

    public function findContactById(int $contactId): ?array
    {
        return $this->lookupReader->findContactById($contactId);
    }

    public function findDefaultStructure(?int $structureId = null): ?array
    {
        return $this->lookupReader->findDefaultStructure($structureId);
    }

    public function findBankAccountById(int $bankAccountId): ?array
    {
        return $this->lookupReader->findBankAccountById($bankAccountId);
    }

    public function findDefaultBankAccount(?int $structureId, string $currency): ?array
    {
        return $this->lookupReader->findDefaultBankAccount($structureId, $currency);
    }

    public function findActiveKsefIntegration(?int $structureId = null): ?array
    {
        return $this->lookupReader->findActiveKsefIntegration($structureId);
    }

    public function findAcceptedAdvancesForOrder(int $orderId): array
    {
        $table = $this->prefix . 'mod_invoices_records';
        $cols = $this->lookupReader->buildSelectColumnList($table, [
            'id', 'invoice_number', 'ksef_number', 'subtotal', 'tax_total', 'grand_total', 'tax_buckets_json',
        ]);
        $relTable = $this->prefix . 'rel_invoice_advances';
        $excludeSettled = SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable) !== []
            ? " AND `id` NOT IN (SELECT `advance_invoice_id` FROM `{$relTable}`)"
            : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$cols} FROM `{$table}` WHERE `order_id` = :oid AND `invoice_kind` = 'ZAL' "
            . "AND `invoice_status` = 'accepted' AND `special_access` = 1{$excludeSettled} ORDER BY `id` ASC"
        );
        $stmt->execute([':oid' => $orderId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findAllAcceptedOrderAdvances(int $orderId): array
    {
        return $this->lookupReader->findAllAcceptedOrderAdvances($orderId);
    }

    public function findAdvanceAllocationsForSettlement(int $settlementInvoiceId): array
    {
        $relTable = $this->prefix . 'rel_invoice_advances';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $relTable) === []) {
            return [];
        }
        $invTable = $this->prefix . 'mod_invoices_records';
        $sql = "SELECT `r`.`advance_invoice_id`, `r`.`advance_invoice_number`, `r`.`advance_ksef_number`, "
            . '`r`.`allocated_net`, `r`.`allocated_tax`, `r`.`allocated_gross`, `a`.`ksef_number` AS `live_ksef_no`, '
            . "`a`.`tax_buckets_json` FROM `{$relTable}` `r` "
            . "LEFT JOIN `{$invTable}` `a` ON `a`.`id` = `r`.`advance_invoice_id` "
            . 'WHERE `r`.`settlement_invoice_id` = :sid ORDER BY `r`.`id` ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':sid' => $settlementInvoiceId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function findLatestAcceptedCorrectionId(int $sourceInvoiceId): ?int
    {
        return $this->lookupReader->findLatestAcceptedCorrectionId($sourceInvoiceId);
    }

    public function findPrecedingAcceptedStateInvoiceId(int $correctionId, array $correctionRow): ?int
    {
        $rootId = !empty($correctionRow['root_invoice_id']) ? (int) $correctionRow['root_invoice_id'] : 0;
        $corrSourceId = !empty($correctionRow['corrected_invoice_id'])
            ? (int) $correctionRow['corrected_invoice_id']
            : 0;
        $anchorId = $rootId > 0 ? $rootId : $corrSourceId;
        if ($anchorId <= 0) {
            return null;
        }
        $latestBefore = $this->lookupReader->findLatestAcceptedCorrectionId($anchorId, $correctionId);

        return $latestBefore ?? ($corrSourceId > 0 ? $corrSourceId : $anchorId);
    }

    public function findOpenCorrectionDraftId(int $rootOrSourceInvoiceId): ?int
    {
        $table = $this->prefix . 'mod_invoices_records';
        $tableCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        $rootClause = isset($tableCols['root_invoice_id'])
            ? '(`corrected_invoice_id` = :id OR `root_invoice_id` = :rid)'
            : '`corrected_invoice_id` = :id';
        $stmt = $this->pdo->prepare(
            "SELECT `id` FROM `{$table}` WHERE {$rootClause} "
            . "AND `invoice_status` IN ('draft', 'verification', 'pending_approval') "
            . 'AND `special_access` != 3 LIMIT 1'
        );
        $params = isset($tableCols['root_invoice_id'])
            ? [':id' => $rootOrSourceInvoiceId, ':rid' => $rootOrSourceInvoiceId]
            : [':id' => $rootOrSourceInvoiceId];
        $stmt->execute($params);
        $found = $stmt->fetchColumn();

        return $found !== false ? (int) $found : null;
    }

    public function insertInvoiceWithLines(array $invoiceData, array $lines): int
    {
        return $this->runInTransaction(function () use ($invoiceData, $lines): int {
            $invTable = $this->prefix . 'mod_invoices_records';
            $lineTable = $this->prefix . 'mod_invoices_line_items';
            $invoiceId = $this->insertRow($invTable, $this->filterAvailableColumns($invTable, $invoiceData));
            foreach ($lines as $idx => $line) {
                $line['record_id'] = $invoiceId;
                $line['sort_order'] ??= ($idx + 1) * 10;
                $this->insertRow($lineTable, $this->filterAvailableColumns($lineTable, $line));
            }

            return $invoiceId;
        });
    }

    public function updateInvoiceFields(int $invoiceId, array $changes): void
    {
        $table = $this->prefix . 'mod_invoices_records';
        $this->updateRowById($table, $invoiceId, $this->filterAvailableColumns($table, $changes));
    }

    public function updateOrderInvoicingState(int $orderId, array $changes): void
    {
        $table = $this->prefix . 'mod_orders_records';
        $this->updateRowById($table, $orderId, $this->filterAvailableColumns($table, $changes));
    }

    public function saveAdvanceAllocations(int $settlementInvoiceId, array $allocations): void
    {
        $table = $this->prefix . 'rel_invoice_advances';
        $this->pdo->prepare("DELETE FROM `{$table}` WHERE `settlement_invoice_id` = :sid")
            ->execute([':sid' => $settlementInvoiceId]);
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
        $this->pdo->prepare("DELETE FROM `{$this->prefix}mod_invoice_ksef_documents` WHERE `invoice_id` = :id")
            ->execute([':id' => $invoiceId]);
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
        $this->pdo->prepare(
            "UPDATE `{$this->prefix}mod_invoice_ksef_documents` "
            . 'SET `upo_xml` = :upo, `upo_sha256_hex` = :hash WHERE `invoice_id` = :id'
        )->execute([':upo' => $upoXml, ':hash' => $upoSha256Hex, ':id' => $invoiceId]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function filterAvailableColumns(string $table, array $data): array
    {
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($liveCols === []) {
            return $data;
        }

        return array_filter(
            $data,
            static fn(string $col): bool => isset($liveCols[$col]),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** @param array<string, mixed> $data */
    private function insertRow(string $table, array $data): int
    {
        SqlIdentifierValidator::assertIdentifier($table);
        [$cols, $placeholders, $params] = [[], [], []];
        foreach ($data as $col => $val) {
            SqlIdentifierValidator::assertIdentifier($col);
            $cols[] = "`{$col}`";
            $placeholders[] = ":{$col}";
            $params[":{$col}"] = $val;
        }
        $sql = sprintf('INSERT INTO `%s` (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', $placeholders));
        $this->pdo->prepare($sql)->execute($params);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $changes */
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
        $this->pdo->prepare(sprintf('UPDATE `%s` SET %s WHERE `id` = :_id', $table, implode(', ', $sets)))
            ->execute($params);
    }
}
