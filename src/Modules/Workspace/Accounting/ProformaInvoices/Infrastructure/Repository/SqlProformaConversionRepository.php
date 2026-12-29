<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\ProformaInvoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PDO;

/**
 * SQL persistence adapter for CRM Proforma Invoice (`#73`) conversion queries and M:M payment carry-over.
 */
final readonly class SqlProformaConversionRepository
{
    private string $prefix;

    public function __construct(
        private PDO $pdo,
        ?string $prefix = null,
    ) {
        $this->prefix = $prefix ?? AppTier::workspace()->prefix();
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** @return array<string, mixed>|null */
    public function findProformaForUpdate(int $proformaId): ?array
    {
        $table = $this->prefix . 'mod_proforma_invoices_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($cols === []) {
            return null;
        }
        $desired = [
            'id', 'proforma_number', 'subject', 'proforma_status', 'buyer_entity_type', 'calculation_basis',
            'structure_id', 'company_id', 'contact_id', 'recipient_company_id', 'payer_company_id',
            'opportunity_id', 'quote_id', 'order_id', 'contract_id', 'project_id', 'seller_bank_account_id',
            'issue_date', 'sale_date', 'converted_invoice_id', 'payment_method_code', 'currency', 'currency_id',
            'exchange_rate', 'currency_rate_date', 'currency_table_no',
            'grand_total', 'paid_amount', 'seller_snapshot_json', 'buyer_snapshot_json',
            'recipient_snapshot_json', 'payer_snapshot_json', 'special_access', 'owner', 'created_by',
        ];
        $sel = implode(', ', array_map(
            static fn(string $c): string => "`{$c}`",
            array_values(array_filter($desired, static fn(string $c): bool => isset($cols[$c])))
        ));
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lock = ($this->pdo->inTransaction() && in_array($driver, ['mysql', 'pgsql'], true)) ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$sel} FROM `{$table}` WHERE `id` = :id AND `special_access` != 3 LIMIT 1{$lock}"
        );
        $stmt->execute([':id' => $proformaId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    public function findProformaLines(int $proformaId): array
    {
        $table = $this->prefix . 'mod_proforma_invoices_line_items';
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($liveCols === []) {
            return [];
        }
        $desired = [
            'id', 'item_id', 'item_type', 'item_name', 'sku', 'line_uuid', 'pkwiu', 'cn_code', 'pkob', 'gtin_ean',
            'gtu_code', 'procedure_code', 'is_mpp_annex15', 'calculation_basis', 'currency', 'unit', 'quantity',
            'unit_price', 'unit_price_gross', 'discount_percent', 'discount_amount', 'purchase_cost', 'net_amount',
            'tax_percent', 'tax_code', 'tax_amount', 'gross_amount', 'sort_order',
        ];
        $sel = implode(', ', array_map(
            static fn (string $c): string => "`{$c}`",
            array_values(array_filter($desired, static fn (string $c): bool => isset($liveCols[$c])))
        ));
        $stmt = $this->pdo->prepare(
            "SELECT {$sel} FROM `{$table}` WHERE `record_id` = :rid ORDER BY `sort_order` ASC, `id` ASC"
        );
        $stmt->execute([':rid' => $proformaId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (isset($liveCols['line_uuid'], $liveCols['id'])) {
            $upd = $this->pdo->prepare("UPDATE `{$table}` SET `line_uuid` = :u WHERE `id` = :id");
            foreach ($rows as &$r) {
                $u = trim((string) ($r['line_uuid'] ?? ''));
                if ($u === '') {
                    $u = InvoiceLineCalculationInput::generateLineUuid();
                    $upd->execute([':u' => $u, ':id' => (int) $r['id']]);
                    $r['line_uuid'] = $u;
                }
            }
            unset($r);
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function fetchProformaPaymentAllocations(int $proformaId): array
    {
        $pivot = $this->prefix . 'rel_proformas_payments_records';
        $payTable = $this->prefix . 'mod_invoice_payments_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $pivot) === []) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `r`.`payment_id`, `r`.`allocated_amount`, `r`.`allocation_date`, `p`.`payment_date` "
            . "FROM `{$pivot}` `r` INNER JOIN `{$payTable}` `p` ON `p`.`id` = `r`.`payment_id` "
            . 'WHERE `r`.`proforma_id` = :pid AND `p`.`special_access` = 1 ORDER BY `p`.`payment_date` ASC'
        );
        $stmt->execute([':pid' => $proformaId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<array<string, mixed>> $proformaPayments */
    public function copyMmPaymentsToInvoice(int $invoiceId, array $proformaPayments, string $invoiceGrossStr): void
    {
        $invPivot = $this->prefix . 'rel_invoices_payments_records';
        if ($proformaPayments === [] || SqlTableSchemaHelper::getTableColumns($this->pdo, $invPivot) === []) {
            return;
        }
        $cap = BigDecimal::of($invoiceGrossStr);
        $used = BigDecimal::zero();
        $ins = $this->pdo->prepare(
            "INSERT INTO `{$invPivot}` (`invoice_id`, `payment_id`, `allocated_amount`, `allocation_date`) "
            . 'VALUES (:iid, :pid, :amt, :dt)'
        );
        foreach ($proformaPayments as $p) {
            $rem = $cap->minus($used);
            if ($rem->isLessThanOrEqualTo(BigDecimal::zero())) {
                break;
            }
            $rawAmt = BigDecimal::of((string) ($p['allocated_amount'] ?? '0.00'));
            $applied = ($rawAmt->isGreaterThan($rem) ? $rem : $rawAmt)->toScale(2, RoundingMode::HalfUp);
            if ($applied->isPositive()) {
                $used = $used->plus($applied);
                $dt = $p['allocation_date'] ?? $p['payment_date'] ?? date('Y-m-d');
                $pid = (int) $p['payment_id'];
                $amtStr = $applied->__toString();
                $ins->execute([':iid' => $invoiceId, ':pid' => $pid, ':amt' => $amtStr, ':dt' => $dt]);
            }
        }
    }

    public function markProformaConverted(int $proformaId, int $invoiceId): void
    {
        $this->pdo->prepare(
            "UPDATE `{$this->prefix}mod_proforma_invoices_records` "
            . "SET `proforma_status` = 'converted', `converted_invoice_id` = :iid WHERE `id` = :pid"
        )->execute([':iid' => $invoiceId, ':pid' => $proformaId]);
    }
}
