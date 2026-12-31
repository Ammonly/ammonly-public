<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\CostInvoices\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Exception;
use PDO;

/**
 * Write-side CQRS MariaDB persistence repository for atomic Cost Invoice (`#72`) -> Order (`#69` / `#158`)
 * cost allocations and Purchase Order cost-settlement balance synchronization.
 */
final readonly class SqlCostInvoiceOrderAllocationRepository
{
    private string $prefix;
    private SqlCostInvoiceOrderAllocationReadRepository $readRepo;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $raw = $tablePrefix ?? AppTier::workspace()->prefix();
        $this->prefix = TierRegistry::isValidPrefix($raw) ? $raw : AppTier::workspace()->prefix();
        $this->readRepo = new SqlCostInvoiceOrderAllocationReadRepository($this->pdo, $this->prefix);
    }

    public function prefix(): string { return $this->prefix; }

    public function readRepository(): SqlCostInvoiceOrderAllocationReadRepository { return $this->readRepo; }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runInTransaction(callable $callback): mixed
    {
        $owns = !$this->pdo->inTransaction();
        if ($owns) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $callback();
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }

            return $result;
        } catch (Exception $e) {
            if ($owns && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array<string, mixed>|null */
    public function findRowForUpdate(string $rawTable, int $id, bool $lock = true): ?array
    {
        if ($id <= 0 || !SqlTableSchemaHelper::tableExists($this->pdo, $rawTable)) {
            return null;
        }
        $tbl = SqlIdentifierValidator::quote($rawTable);
        $colsSql = SqlTableSchemaHelper::buildSelectColumnsSql($this->pdo, $rawTable);
        $driver = strtolower((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
        $forUpdate = ($lock && in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare(
            "SELECT {$colsSql} FROM {$tbl} WHERE `id` = :id AND `special_access` = 1{$forUpdate}"
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $attached = $this->readRepo->attachCoOwners($rawTable . '_co_owners', [$id => $row]);

        return $attached[$id] ?? $row;
    }

    /**
     * @param list<array<string, mixed>> $headerRows
     * @param list<array<string, mixed>> $lineRows
     * @return array<string, list<int>>
     */
    public function replaceAllCostInvoiceAllocations(int $costInvoiceId, array $headerRows, array $lineRows): array
    {
        $hdrTbl = SqlIdentifierValidator::quote($this->prefix . 'rel_cost_invoice_order_allocations');
        $lnTbl = SqlIdentifierValidator::quote($this->prefix . 'rel_cost_invoice_line_allocations');

        $affected = ['orders' => [], 'purchase_orders' => []];
        foreach ($this->readRepo->fetchAllocationsForCostInvoice($costInvoiceId)['headers'] as $h) {
            $m = (string) $h['target_module'];
            $affected[$m][(int) $h['target_record_id']] = (int) $h['target_record_id'];
        }

        $delLn = $this->pdo->prepare("DELETE FROM {$lnTbl} WHERE `cost_invoice_id` = :cid");
        $delLn->execute([':cid' => $costInvoiceId]);
        $delHdr = $this->pdo->prepare("DELETE FROM {$hdrTbl} WHERE `cost_invoice_id` = :cid");
        $delHdr->execute([':cid' => $costInvoiceId]);

        if ($headerRows !== []) {
            $hIns = $this->pdo->prepare(
                "INSERT INTO {$hdrTbl} (`cost_invoice_id`, `target_module`, `target_record_id`, "
                . "`allocated_net`, `allocated_gross`, `target_currency_net`, `exchange_rate_used`) "
                . "VALUES (:cid, :mod, :rid, :net, :gross, :tnet, :fx)"
            );
            foreach ($headerRows as $h) {
                $hIns->execute([
                    ':cid' => $costInvoiceId, ':mod' => $h['target_module'], ':rid' => $h['target_record_id'],
                    ':net' => $h['allocated_net'], ':gross' => $h['allocated_gross'],
                    ':tnet' => $h['target_currency_net'], ':fx' => $h['exchange_rate_used'],
                ]);
                $affected[$h['target_module']][$h['target_record_id']] = (int) $h['target_record_id'];
            }
        }
        if ($lineRows !== []) {
            $lIns = $this->pdo->prepare(
                "INSERT INTO {$lnTbl} (`cost_invoice_id`, `target_module`, `target_record_id`, "
                . "`target_line_id`, `target_line_uuid`, `allocated_net`, `allocated_gross`, `target_currency_net`) "
                . "VALUES (:cid, :mod, :rid, :lid, :luuid, :net, :gross, :tnet)"
            );
            foreach ($lineRows as $l) {
                $lIns->execute([
                    ':cid' => $costInvoiceId, ':mod' => $l['target_module'], ':rid' => $l['target_record_id'],
                    ':lid' => $l['target_line_id'], ':luuid' => $l['target_line_uuid'],
                    ':net' => $l['allocated_net'], ':gross' => $l['allocated_gross'],
                    ':tnet' => $l['target_currency_net'],
                ]);
            }
        }

        return [
            'orders'          => array_values($affected['orders']),
            'purchase_orders' => array_values($affected['purchase_orders']),
        ];
    }

    public function updateCostInvoiceSummary(
        int $costInvoiceId,
        string $allocatedNet,
        string $unallocatedNet,
        string $status,
    ): void {
        $tbl = SqlIdentifierValidator::quote($this->prefix . 'mod_cost_invoices_records');
        $stmt = $this->pdo->prepare(
            "UPDATE {$tbl} SET `allocated_cost_net` = :alloc, `unallocated_cost_net` = :unalloc, "
            . "`cost_allocation_status` = :st WHERE `id` = :id"
        );
        $stmt->execute([
            ':alloc' => $allocatedNet, ':unalloc' => $unallocatedNet, ':st' => $status, ':id' => $costInvoiceId,
        ]);
    }

    public function recalculatePurchaseOrderCostSummary(int $poId): void
    {
        $poRaw = $this->prefix . 'mod_purchase_orders_records';
        $hdrRaw = $this->prefix . 'rel_cost_invoice_order_allocations';
        $lnRaw = $this->prefix . 'rel_cost_invoice_line_allocations';
        $poLnRaw = $this->prefix . 'mod_purchase_orders_line_items';
        if ($poId <= 0 || !$this->tablesExist([$poRaw, $hdrRaw])) {
            return;
        }
        $poTbl = SqlIdentifierValidator::quote($poRaw);
        $hdrTbl = SqlIdentifierValidator::quote($hdrRaw);
        $poStmt = $this->pdo->prepare("SELECT `subtotal` FROM {$poTbl} WHERE `id` = :id");
        $poStmt->execute([':id' => $poId]);
        $subtotalVal = $poStmt->fetchColumn();
        if ($subtotalVal === false) {
            return;
        }
        $sumStmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(`target_currency_net`), 0) FROM {$hdrTbl} "
            . "WHERE `target_module` = 'purchase_orders' AND `target_record_id` = :id"
        );
        $sumStmt->execute([':id' => $poId]);
        $settled = BigDecimal::of((string) ($sumStmt->fetchColumn() ?: '0.00'))->toScale(2, RoundingMode::HalfUp);
        $subtotal = BigDecimal::of((string) $subtotalVal)->toScale(2, RoundingMode::HalfUp);
        $remaining = $subtotal->minus($settled);
        if ($remaining->isNegative()) {
            $remaining = BigDecimal::of('0.00');
        }
        $status = 'unsettled';
        if ($settled->isPositive()) {
            $status = $settled->isGreaterThanOrEqualTo($subtotal) && $subtotal->isPositive()
                ? 'settled'
                : 'partially_settled';
        }
        $this->pdo->prepare(
            "UPDATE {$poTbl} SET `settled_cost_net` = :set, `remaining_cost_net` = :rem, "
            . "`cost_settlement_status` = :st WHERE `id` = :id"
        )->execute([
            ':set' => $settled->__toString(), ':rem' => $remaining->__toString(), ':st' => $status, ':id' => $poId,
        ]);

        if ($this->tablesExist([$lnRaw, $poLnRaw])) {
            $this->syncPurchaseOrderLineSettledAmounts($poId, $poLnRaw, $lnRaw);
        }
    }

    private function syncPurchaseOrderLineSettledAmounts(int $poId, string $poLnRaw, string $lnRaw): void
    {
        $poLnTbl = SqlIdentifierValidator::quote($poLnRaw);
        $lnTbl = SqlIdentifierValidator::quote($lnRaw);
        $this->pdo->prepare("UPDATE {$poLnTbl} SET `settled_cost_net` = 0 WHERE `record_id` = :id")
            ->execute([':id' => $poId]);
        $stmt = $this->pdo->prepare(
            "SELECT `target_line_id`, `target_line_uuid`, COALESCE(SUM(`target_currency_net`), 0) AS `amt` "
            . "FROM {$lnTbl} WHERE `target_module` = 'purchase_orders' AND `target_record_id` = :id "
            . "GROUP BY `target_line_id`, `target_line_uuid`"
        );
        $stmt->execute([':id' => $poId]);
        $updUuid = $this->pdo->prepare(
            "UPDATE {$poLnTbl} SET `settled_cost_net` = :amt WHERE `record_id` = :rid AND `line_uuid` = :uuid"
        );
        $updId = $this->pdo->prepare(
            "UPDATE {$poLnTbl} SET `settled_cost_net` = :amt WHERE `record_id` = :rid AND `id` = :lid"
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $amt = BigDecimal::of((string) ($r['amt'] ?? '0.00'))->toScale(2, RoundingMode::HalfUp)->__toString();
            $uuid = trim((string) ($r['target_line_uuid'] ?? ''));
            if ($uuid !== '' && !str_starts_with($uuid, 'legacy-line-')) {
                $updUuid->execute([':amt' => $amt, ':rid' => $poId, ':uuid' => $uuid]);
            } elseif ((int) ($r['target_line_id'] ?? 0) > 0) {
                $updId->execute([':amt' => $amt, ':rid' => $poId, ':lid' => (int) $r['target_line_id']]);
            }
        }
    }

    /** @param list<string> $tables */
    private function tablesExist(array $tables): bool
    {
        foreach ($tables as $t) {
            if (!SqlTableSchemaHelper::tableExists($this->pdo, $t)) {
                return false;
            }
        }

        return true;
    }
}
