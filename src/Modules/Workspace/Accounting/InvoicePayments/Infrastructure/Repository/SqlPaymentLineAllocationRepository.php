<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\InvoicePayments\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Workspace\Accounting\Invoices\Domain\ValueObject\InvoiceLineCalculationInput;
use PDO;

/**
 * Persistence gateway for per-line payment allocations (`{prefix}rel_payment_line_allocations`),
 * inventory line payment badges (`paid_amount`, `payment_details_json`), and lineage lookups.
 */
final readonly class SqlPaymentLineAllocationRepository
{
    /** @var array<string, string> */
    public const array INVENTORY_TABLES = [
        'invoices'          => 'mod_invoices_line_items',
        'cost_invoices'     => 'mod_cost_invoices_line_items',
        'proforma_invoices' => 'mod_proforma_invoices_line_items',
        'orders'            => 'mod_orders_line_items',
    ];

    public function __construct(
        private PDO $pdo,
        private string $prefix,
    ) {
        SqlIdentifierValidator::assertIdentifier(rtrim($this->prefix, '_'));
    }

    public function hasLineAllocationTable(): bool
    {
        return SqlTableSchemaHelper::getTableColumns($this->pdo, $this->prefix . 'rel_payment_line_allocations') !== [];
    }

    public function hasInventoryTable(string $targetModule): bool
    {
        $suffix = self::INVENTORY_TABLES[$targetModule] ?? '';

        return $suffix !== '' && SqlTableSchemaHelper::getTableColumns($this->pdo, $this->prefix . $suffix) !== [];
    }

    /** @return array<int, string> */
    public function fetchPaymentLineAllocationMap(int $paymentId, string $targetModule, int $targetRecordId): array
    {
        if (!$this->hasLineAllocationTable()) {
            return [];
        }
        $tbl = $this->prefix . 'rel_payment_line_allocations';
        $stmt = $this->pdo->prepare(
            "SELECT `target_line_id`, `allocated_amount` FROM `{$tbl}` "
            . 'WHERE `payment_id` = :pid AND `target_module` = :mod AND `target_record_id` = :rid'
        );
        $stmt->execute([':pid' => $paymentId, ':mod' => $targetModule, ':rid' => $targetRecordId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['target_line_id']] = (string) $r['allocated_amount'];
        }

        return $out;
    }

    /**
     * Fetches active target-state ("Po korekcie") lines for a document, auto-assigning missing `line_uuid`s.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchDocumentLines(string $targetModule, int $recordId, bool $ensureUuids = false): array
    {
        $suffix = self::INVENTORY_TABLES[$targetModule] ?? '';
        if ($suffix === '' || $recordId <= 0) {
            return [];
        }
        $table = $this->prefix . $suffix;
        $liveCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($liveCols === []) {
            return [];
        }
        $wanted = [
            'id', 'record_id', 'item_name', 'line_uuid', 'unit', 'quantity', 'gross_amount',
            'paid_amount', 'payment_details_json', 'is_before_correction', 'sort_order',
        ];
        $select = array_values(array_filter($wanted, static fn (string $c): bool => isset($liveCols[$c])));
        $colsSql = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $select ?: ['id']));
        $whereBefore = isset($liveCols['is_before_correction']) ? ' AND `is_before_correction` = 0' : '';
        $orderSql = isset($liveCols['sort_order']) ? ' ORDER BY `sort_order` ASC, `id` ASC' : ' ORDER BY `id` ASC';

        $stmt = $this->pdo->prepare(
            "SELECT {$colsSql} FROM `{$table}` WHERE `record_id` = :rid{$whereBefore}{$orderSql}"
        );
        $stmt->execute([':rid' => $recordId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($ensureUuids && isset($liveCols['line_uuid'])) {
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

    /**
     * Replaces per-line allocations for a single `(payment_id, target_module, target_record_id)` tuple.
     *
     * @param list<array{line_id: int, line_uuid: string, amount: string}> $lineAllocations
     */
    public function replaceDocumentLineAllocations(
        int $paymentId,
        string $targetModule,
        int $targetRecordId,
        array $lineAllocations,
        string $allocationDate,
    ): void {
        if (!$this->hasLineAllocationTable()) {
            return;
        }
        $table = $this->prefix . 'rel_payment_line_allocations';
        $this->pdo->prepare(
            "DELETE FROM `{$table}` WHERE `payment_id` = :pid AND `target_module` = :mod AND `target_record_id` = :rid"
        )->execute([':pid' => $paymentId, ':mod' => $targetModule, ':rid' => $targetRecordId]);

        if ($lineAllocations === []) {
            return;
        }
        $ins = $this->pdo->prepare(
            "INSERT INTO `{$table}` "
            . '(`payment_id`, `target_module`, `target_record_id`, `target_line_id`, `line_uuid`, '
            . '`allocated_amount`, `allocation_date`) VALUES (:pid, :mod, :rid, :lid, :uuid, :amt, :dt)'
        );
        foreach ($lineAllocations as $la) {
            $ins->execute([
                ':pid'  => $paymentId,
                ':mod'  => $targetModule,
                ':rid'  => $targetRecordId,
                ':lid'  => $la['line_id'],
                ':uuid' => $la['line_uuid'],
                ':amt'  => $la['amount'],
                ':dt'   => $allocationDate,
            ]);
        }
    }

    /**
     * Fetches active payment allocations for `(target_module, target_record_id)` from line allocations,
     * falling back to document-level M:M pivot rows when no line rows exist for legacy records.
     *
     * @return list<array<string, mixed>>
     */
    public function fetchActiveAllocationsForDocument(
        string $targetModule,
        string $pivotSuffix,
        string $fkColumn,
        int $targetRecordId,
    ): array {
        $payTable = $this->prefix . 'mod_invoice_payments_records';
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $payTable) === []) {
            return [];
        }
        $payCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $payTable);
        $dirSelect = isset($payCols['payment_direction'])
            ? '`p`.`payment_direction`'
            : "'incoming' AS `payment_direction`";
        $numSelect = isset($payCols['payment_number']) ? '`p`.`payment_number`' : "'' AS `payment_number`";
        $mthSelect = isset($payCols['payment_method_code'])
            ? '`p`.`payment_method_code`'
            : "'6' AS `payment_method_code`";
        $ksefSelect = isset($payCols['ksef_payment_id']) ? '`p`.`ksef_payment_id`' : 'NULL AS `ksef_payment_id`';

        if ($this->hasLineAllocationTable()) {
            $lineTable = $this->prefix . 'rel_payment_line_allocations';
            $stmt = $this->pdo->prepare(
                "SELECT `l`.`payment_id`, `l`.`target_line_id`, `l`.`line_uuid`, `l`.`allocated_amount`, "
                . "`l`.`allocation_date`, `p`.`payment_date`, {$dirSelect}, {$numSelect}, {$mthSelect}, {$ksefSelect} "
                . "FROM `{$lineTable}` `l` INNER JOIN `{$payTable}` `p` ON `p`.`id` = `l`.`payment_id` "
                . 'WHERE `l`.`target_module` = :mod AND `l`.`target_record_id` = :rid AND `p`.`special_access` = 1 '
                . 'ORDER BY `p`.`payment_date` ASC, `p`.`id` ASC, `l`.`id` ASC'
            );
            $stmt->execute([':mod' => $targetModule, ':rid' => $targetRecordId]);
            $lineRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($lineRows !== []) {
                return $lineRows;
            }
        }

        $pivotTable = $this->prefix . $pivotSuffix;
        SqlIdentifierValidator::assertIdentifier($pivotTable);
        SqlIdentifierValidator::assertIdentifier($fkColumn);
        $pivotRows = [];
        if (SqlTableSchemaHelper::getTableColumns($this->pdo, $pivotTable) !== []) {
            $stmt = $this->pdo->prepare(
                "SELECT `r`.`payment_id`, 0 AS `target_line_id`, '' AS `line_uuid`, `r`.`allocated_amount`, "
                . "`r`.`allocation_date`, `p`.`payment_date`, {$dirSelect}, {$numSelect}, {$mthSelect}, {$ksefSelect} "
                . "FROM `{$pivotTable}` `r` INNER JOIN `{$payTable}` `p` ON `p`.`id` = `r`.`payment_id` "
                . "WHERE `r`.`{$fkColumn}` = :rid AND `p`.`special_access` = 1 "
                . 'ORDER BY `p`.`payment_date` ASC, `p`.`id` ASC'
            );
            $stmt->execute([':rid' => $targetRecordId]);
            $pivotRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        return $pivotRows;
    }

    /**
     * Persists computed `paid_amount` and hidden `payment_details_json` onto a physical inventory line row.
     *
     * @param list<array<string, mixed>> $details
     */
    public function updateInventoryLinePaymentState(
        string $targetModule,
        int $lineId,
        string $paidAmount,
        array $details,
    ): void {
        $suffix = self::INVENTORY_TABLES[$targetModule] ?? '';
        if ($suffix === '' || $lineId <= 0) {
            return;
        }
        $table = $this->prefix . $suffix;
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if (!isset($cols['paid_amount'])) {
            return;
        }
        $sets = ['`paid_amount` = :paid'];
        $params = [':paid' => $paidAmount, ':id' => $lineId];
        if (isset($cols['payment_details_json'])) {
            $sets[] = '`payment_details_json` = :json';
            $params[':json'] = $details !== []
                ? json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                : null;
        }
        $this->pdo->prepare(sprintf('UPDATE `%s` SET %s WHERE `id` = :id', $table, implode(', ', $sets)))
            ->execute($params);
    }

    /**
     * Finds all invoices in the lineage chain impacted by an order, proforma, or root invoice payment change.
     *
     * @return list<int>
     */
    public function findDownstreamInvoiceIds(?int $orderId, ?int $proformaId, ?int $rootInvoiceId): array
    {
        $table = $this->prefix . 'mod_invoices_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $table);
        if ($cols === []) {
            return [];
        }
        $clauses = [];
        $params = [];
        if ($orderId !== null && $orderId > 0 && isset($cols['order_id'])) {
            $clauses[] = '`order_id` = :oid';
            $params[':oid'] = $orderId;
        }
        if ($proformaId !== null && $proformaId > 0 && isset($cols['proforma_id'])) {
            $clauses[] = '`proforma_id` = :pid';
            $params[':pid'] = $proformaId;
        }
        if ($rootInvoiceId !== null && $rootInvoiceId > 0) {
            $clauses[] = '`id` = :rid';
            $params[':rid'] = $rootInvoiceId;
            if (isset($cols['root_invoice_id'])) {
                $clauses[] = '`root_invoice_id` = :rrid';
                $params[':rrid'] = $rootInvoiceId;
            }
            if (isset($cols['corrected_invoice_id'])) {
                $clauses[] = '`corrected_invoice_id` = :crid';
                $params[':crid'] = $rootInvoiceId;
            }
        }
        if ($clauses === []) {
            return [];
        }
        $whereStatus = isset($cols['special_access']) ? ' AND `special_access` != 3' : '';
        $orSql = implode(' OR ', $clauses);
        $stmt = $this->pdo->prepare(
            sprintf('SELECT `id` FROM `%s` WHERE (%s)%s ORDER BY `id` ASC', $table, $orSql, $whereStatus)
        );
        $stmt->execute($params);

        return array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }
}
