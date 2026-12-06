<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Domain\Policy\SharedRecordPolicy;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;

/**
 * Inbound `CRM -> Shop` read-model projector for `#70 Sales Invoices`, strictly enforcing
 * `SharedRecordPolicy` (`is_shared = 1 AND invoice_status = 'accepted'`), revoking existing
 * mirrors on status/sharing changes, and eliminating N+1 lookups via batch preloading.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopInvoiceMirrorProjector
{
    public function __construct(
        private SqlShopErpMirrorSyncRepository $repo
    ) {
    }

    public function projectCrmInvoicesToShop(int $limit = 100): int
    {
        if (
            !$this->repo->tableExists(AppTier::crm()->moduleTable('invoices'))
            || !$this->repo->tableExists(AppTier::shop()->moduleTable('invoices'))
        ) {
            return 0;
        }

        return SyncExecutionContext::runSuppressed(fn(): int => $this->executeInvoiceBatch($limit));
    }

    private function executeInvoiceBatch(int $limit): int
    {
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $shopPdo = $pool->shop();
        $iCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('invoices'));
        if (!isset($iCols['is_shared'])) {
            return 0;
        }

        [$existingByCrmId, $existingByNo] = $this->preloadExistingShopInvoices($shopPdo);
        $crmRows = $this->fetchCandidateCrmInvoices($crmPdo, $limit, array_keys($existingByCrmId));
        if ($crmRows === []) {
            return 0;
        }

        $maps = [
            'comp' => $this->preloadShopIdMap($shopPdo, AppTier::shop()->moduleTable('companies'), 'crm_company_id'),
            'cont' => $this->preloadShopIdMap($shopPdo, AppTier::shop()->moduleTable('contacts'), 'crm_contact_id'),
            'ord'  => $this->preloadShopOrderMap($crmPdo, $shopPdo),
        ];

        $synced = 0;
        foreach ($crmRows as $inv) {
            $crmId = (int) $inv['id'];
            $invNo = (string) $inv['invoice_number'];
            $existingId = $existingByCrmId[$crmId] ?? ($existingByNo[$invNo] ?? 0);
            $projectedId = $this->projectSingleInvoiceRow($shopPdo, $inv, $existingId, $maps);
            if ($projectedId !== null) {
                $existingByCrmId[$crmId] = $projectedId;
                $existingByNo[$invNo] = $projectedId;
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * @param list<int> $existingCrmInvoiceIds
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateCrmInvoices(PDO $crmPdo, int $limit, array $existingCrmInvoiceIds): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $where = "(`is_shared` = 1 AND `invoice_status` = 'accepted' AND COALESCE(`special_access`, 1) = 1)";
        if ($existingCrmInvoiceIds !== []) {
            $idsSql = implode(',', array_map('intval', array_slice($existingCrmInvoiceIds, 0, 500)));
            $where = "({$where} OR `id` IN ({$idsSql}))";
        }
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `invoice_number`, `invoice_kind`, `invoice_status`, `buyer_entity_type`, '
            . '`company_id`, `contact_id`, `order_id`, `issue_date`, `payment_due_date`, `payment_status`, '
            . '`currency`, `subtotal`, `tax_total`, `grand_total`, `ksef_number`, '
            . '`ksef_qr_verification_url`, `is_shared`, `special_access` '
            . "FROM `{$crmPrefix}mod_invoices_records` WHERE {$where} ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed>           $inv
     * @param array<string, array<int, int>> $maps
     */
    private function projectSingleInvoiceRow(PDO $shopPdo, array $inv, int $existingId, array $maps): ?int
    {
        $crmAccess = (int) ($inv['special_access'] ?? 1);
        $passesGate = SharedRecordPolicy::passesModuleSyncGate('invoices', $inv) && $crmAccess === 1;
        if ($existingId <= 0 && !$passesGate) {
            return null;
        }

        $crmOrderId = !empty($inv['order_id']) ? (int) $inv['order_id'] : 0;
        $shopOrderId = $crmOrderId > 0 ? ($maps['ord'][$crmOrderId] ?? null) : null;
        $shopCompId = !empty($inv['company_id']) ? ($maps['comp'][(int) $inv['company_id']] ?? null) : null;
        $shopContId = !empty($inv['contact_id']) ? ($maps['cont'][(int) $inv['contact_id']] ?? null) : null;

        $targetAccess = $this->resolveTargetAccess($passesGate, $crmAccess);
        $targetShared = $passesGate ? 1 : 0;
        $savedId = $this->upsertShopInvoiceMirror(
            $shopPdo,
            $inv,
            $existingId,
            ['order' => $shopOrderId, 'company' => $shopCompId, 'contact' => $shopContId],
            $targetShared,
            $targetAccess
        );
        if ($passesGate && $shopOrderId !== null && $this->repo->tableExists(AppTier::shop()->moduleTable('orders'))) {
            $this->syncOrderKsefAndPaymentFromInvoice($shopPdo, $shopOrderId, $inv);
        }

        return $savedId;
    }

    /**
     * @param array<string, mixed>                                  $inv
     * @param array{order: ?int, company: ?int, contact: ?int}      $links
     */
    private function upsertShopInvoiceMirror(
        PDO $shopPdo,
        array $inv,
        int $existingId,
        array $links,
        int $targetShared,
        int $targetAccess
    ): int {
        $shopPrefix = AppTier::shop()->prefix();
        $params = [
            ':cid' => (int) $inv['id'], ':oid' => $links['order'], ':cmp' => $links['company'],
            ':cnt' => $links['contact'], ':no' => (string) $inv['invoice_number'],
            ':knd' => (string) ($inv['invoice_kind'] ?? 'VAT'),
            ':st' => (string) ($inv['invoice_status'] ?? 'accepted'),
            ':btp' => (string) ($inv['buyer_entity_type'] ?? 'person'), ':idt' => (string) $inv['issue_date'],
            ':pdt' => $inv['payment_due_date'] ?? null, ':pst' => (string) ($inv['payment_status'] ?? 'unpaid'),
            ':cur' => (string) ($inv['currency'] ?? 'EUR'), ':sub' => (float) ($inv['subtotal'] ?? 0.0),
            ':tax' => (float) ($inv['tax_total'] ?? 0.0), ':grd' => (float) ($inv['grand_total'] ?? 0.0),
            ':ksf' => $inv['ksef_number'] ?? null, ':qr' => $inv['ksef_qr_verification_url'] ?? null,
            ':shr' => $targetShared, ':sa' => $targetAccess,
        ];
        if ($existingId > 0) {
            $shopPdo->prepare(
                "UPDATE `{$shopPrefix}mod_invoices_records` SET `crm_invoice_id` = :cid, "
                . '`order_id` = COALESCE(:oid, `order_id`), `company_id` = COALESCE(:cmp, `company_id`), '
                . '`contact_id` = COALESCE(:cnt, `contact_id`), `invoice_number` = :no, `invoice_kind` = :knd, '
                . '`invoice_status` = :st, `buyer_entity_type` = :btp, `issue_date` = :idt, '
                . '`payment_due_date` = :pdt, `payment_status` = :pst, `currency` = :cur, `subtotal` = :sub, '
                . '`tax_total` = :tax, `grand_total` = :grd, `ksef_number` = :ksf, '
                . '`ksef_qr_verification_url` = :qr, `is_shared` = :shr, `special_access` = :sa WHERE `id` = :eid'
            )->execute($params + [':eid' => $existingId]);
            return $existingId;
        }
        $shopPdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_invoices_records` (`crm_invoice_id`, `order_id`, `company_id`, "
                . "`contact_id`, "
            . '`invoice_number`, `invoice_kind`, `invoice_status`, `buyer_entity_type`, `issue_date`, '
            . '`payment_due_date`, `payment_status`, `currency`, `subtotal`, `tax_total`, `grand_total`, '
            . '`ksef_number`, `ksef_qr_verification_url`, `is_shared`, `special_access`) '
            . 'VALUES (:cid, :oid, :cmp, :cnt, :no, :knd, :st, :btp, :idt, :pdt, :pst, :cur, :sub, :tax, :grd, '
            . ':ksf, :qr, :shr, :sa)'
        )->execute($params);

        return (int) $shopPdo->lastInsertId();
    }

    private function resolveTargetAccess(bool $passesGate, int $crmAccess): int
    {
        if ($passesGate) {
            return 1;
        }

        return $crmAccess !== 1 ? $crmAccess : 0;
    }

    /** @param array<string, mixed> $inv */
    private function syncOrderKsefAndPaymentFromInvoice(PDO $shopPdo, int $shopOrderId, array $inv): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $ksef = trim((string) ($inv['ksef_number'] ?? ''));
        $isPaid = (string) ($inv['payment_status'] ?? '') === 'paid';
        if ($ksef === '' && !$isPaid) {
            return;
        }
        $sets = [];
        $params = [':oid' => $shopOrderId];
        if ($ksef !== '') {
            $sets[] = '`ksef_reference_number` = :ksf';
            $params[':ksf'] = $ksef;
        }
        if ($isPaid) {
            $sets[] = "`payment_status` = CASE WHEN `payment_status` IN ('pending', 'unpaid') "
                . "THEN 'paid' ELSE `payment_status` END";
        }
        $shopPdo->prepare(
            "UPDATE `{$shopPrefix}mod_orders_records` SET " . implode(', ', $sets) . ' WHERE `id` = :oid'
        )->execute($params);
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingShopInvoices(PDO $shopPdo): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $byCrmId = [];
        $byNo = [];
        $stmt = $shopPdo->query("SELECT `id`, `crm_invoice_id`, `invoice_number` "
            . "FROM `{$shopPrefix}mod_invoices_records`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $sid = (int) $row['id'];
            if (!empty($row['crm_invoice_id'])) {
                $byCrmId[(int) $row['crm_invoice_id']] = $sid;
            }
            $no = trim((string) ($row['invoice_number'] ?? ''));
            if ($no !== '') {
                $byNo[$no] = $sid;
            }
        }

        return [$byCrmId, $byNo];
    }

    /** @return array<int, int> */
    private function preloadShopIdMap(PDO $shopPdo, string $table, string $crmCol): array
    {
        if (!$this->repo->tableExists($table)) {
            return [];
        }
        $map = [];
        $stmt = $shopPdo->query("SELECT `id`, `{$crmCol}` FROM `{$table}` WHERE `{$crmCol}` IS NOT NULL");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r[$crmCol]] = (int) $r['id'];
        }

        return $map;
    }

    /** @return array<int, int> */
    private function preloadShopOrderMap(PDO $crmPdo, PDO $shopPdo): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $map = $this->preloadShopIdMap($shopPdo, AppTier::shop()->moduleTable('orders'), 'crm_order_id');
        if ($this->repo->tableExists(AppTier::crm()->moduleTable('orders'))) {
            $cols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('orders'));
            if (isset($cols['shop_order_id'])) {
                $stmt = $crmPdo->query(
                    "SELECT `id`, `shop_order_id` FROM `{$crmPrefix}mod_orders_records` "
                        . "WHERE `shop_order_id` IS NOT NULL"
                );
                foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
                    $map[(int) $r['id']] ??= (int) $r['shop_order_id'];
                }
            }
        }

        return $map;
    }
}
