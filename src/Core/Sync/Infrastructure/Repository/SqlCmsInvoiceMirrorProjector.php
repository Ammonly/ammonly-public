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
 * Inbound `Workspace -> CMS` read-model projector for `#70 Sales Invoices`, strictly enforcing
 * `SharedRecordPolicy` (`is_shared = 1 AND invoice_status = 'accepted'`), revoking existing
 * mirrors on status/sharing changes, and eliminating N+1 lookups via batch preloading.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsInvoiceMirrorProjector
{
    public function __construct(
        private SqlCmsErpMirrorSyncRepository $repo
    ) {
    }

    public function projectWorkspaceInvoicesToCms(int $limit = 100): int
    {
        if (
            !$this->repo->tableExists(AppTier::workspace()->moduleTable('invoices'))
            || !$this->repo->tableExists(AppTier::cms()->moduleTable('invoices'))
        ) {
            return 0;
        }

        return SyncExecutionContext::runSuppressed(fn(): int => $this->executeInvoiceBatch($limit));
    }

    private function executeInvoiceBatch(int $limit): int
    {
        $pdo = $this->repo->getPdo();
        $wsInvoicesTbl = AppTier::workspace()->moduleTable('invoices');
        $cmsInvoicesTbl = AppTier::cms()->moduleTable('invoices');
        $iCols = SqlTableSchemaHelper::getTableColumns($pdo, $wsInvoicesTbl);
        if (!isset($iCols['is_shared'])) {
            return 0;
        }

        [$existingByWsId, $existingByNo] = $this->preloadExistingCmsInvoices($pdo, $cmsInvoicesTbl);
        $wsRows = $this->fetchCandidateWorkspaceInvoices(
            $pdo, $wsInvoicesTbl, $limit, array_keys($existingByWsId), array_keys($existingByNo)
        );
        if ($wsRows === []) {
            return 0;
        }

        $maps = [
            'comp' => $this->repo->preloadCompanyIdMap(),
            'cont' => $this->repo->preloadContactIdMap(),
            'ord'  => $this->repo->preloadOrderIdMap(),
        ];

        $synced = 0;
        foreach ($wsRows as $inv) {
            $wsId = (int) $inv['id'];
            $invNo = (string) $inv['invoice_number'];
            $existingId = $existingByWsId[$wsId] ?? ($existingByNo[$invNo] ?? 0);
            $projectedId = $this->projectSingleInvoiceRow($pdo, $cmsInvoicesTbl, $inv, $existingId, $maps);
            if ($projectedId !== null) {
                $this->repo->recordIdentityMapping('invoices', $wsId, 'cms_invoices', $projectedId);
                $existingByWsId[$wsId] = $projectedId;
                $existingByNo[$invNo] = $projectedId;
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * @param list<int>    $existingWsInvoiceIds
     * @param list<string> $existingInvoiceNos
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateWorkspaceInvoices(
        PDO $wsPdo, string $wsInvoicesTbl, int $limit, array $existingWsInvoiceIds, array $existingInvoiceNos
    ): array {
        $clauses = ["(`is_shared` = 1 AND `invoice_status` = 'accepted' AND COALESCE(`special_access`, 1) = 1)"];
        $params = [];
        if ($existingWsInvoiceIds !== []) {
            $idsSql = implode(',', array_map('intval', array_slice($existingWsInvoiceIds, 0, 500)));
            $clauses[] = "`id` IN ({$idsSql})";
        }
        foreach (array_slice($existingInvoiceNos, 0, 300) as $idx => $no) {
            $ph = ':no' . $idx;
            $clauses[] = "`invoice_number` = {$ph}";
            $params[$ph] = $no;
        }
        $where = '(' . implode(' OR ', $clauses) . ')';
        $stmt = $wsPdo->prepare(
            'SELECT `id`, `invoice_number`, `invoice_kind`, `invoice_status`, `buyer_entity_type`, '
            . '`company_id`, `contact_id`, `order_id`, `issue_date`, `payment_due_date`, `payment_status`, '
            . '`currency`, `subtotal`, `tax_total`, `grand_total`, `ksef_number`, '
            . '`ksef_qr_verification_url`, `is_shared`, `special_access` '
            . "FROM `{$wsInvoicesTbl}` WHERE {$where} ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim"
        );
        foreach ($params as $ph => $val) {
            $stmt->bindValue($ph, $val);
        }
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed>           $inv
     * @param array<string, array<int, int>> $maps
     */
    private function projectSingleInvoiceRow(
        PDO $cmsPdo, string $cmsInvoicesTbl, array $inv, int $existingId, array $maps
    ): ?int {
        $wsAccess = (int) ($inv['special_access'] ?? 1);
        $passesGate = SharedRecordPolicy::passesModuleSyncGate('invoices', $inv) && $wsAccess === 1;
        if ($existingId <= 0 && !$passesGate) {
            return null;
        }

        $wsOrderId = !empty($inv['order_id']) ? (int) $inv['order_id'] : 0;
        $cmsOrderId = $wsOrderId > 0 ? ($maps['ord'][$wsOrderId] ?? null) : null;
        $cmsCompId = !empty($inv['company_id']) ? ($maps['comp'][(int) $inv['company_id']] ?? null) : null;
        $cmsContId = !empty($inv['contact_id']) ? ($maps['cont'][(int) $inv['contact_id']] ?? null) : null;

        $targetAccess = $this->resolveTargetAccess($passesGate, $wsAccess);
        $targetShared = $passesGate ? 1 : 0;
        $savedId = $this->upsertCmsInvoiceMirror(
            $cmsPdo,
            $cmsInvoicesTbl,
            $inv,
            $existingId,
            ['order' => $cmsOrderId, 'company' => $cmsCompId, 'contact' => $cmsContId],
            $targetShared,
            $targetAccess
        );
        if ($passesGate && $cmsOrderId !== null && $this->repo->tableExists(AppTier::cms()->moduleTable('orders'))) {
            $this->syncOrderKsefAndPaymentFromInvoice($cmsPdo, $cmsOrderId, $inv);
        }

        return $savedId;
    }

    /**
     * @param array<string, mixed>                             $inv
     * @param array{order: ?int, company: ?int, contact: ?int} $links
     */
    private function upsertCmsInvoiceMirror(
        PDO $cmsPdo,
        string $cmsInvoicesTbl,
        array $inv,
        int $existingId,
        array $links,
        int $targetShared,
        int $targetAccess
    ): int {
        $params = [
            ':oid' => $links['order'], ':cmp' => $links['company'],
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
            $cmsPdo->prepare(
                "UPDATE `{$cmsInvoicesTbl}` SET "
                . '`order_id` = COALESCE(:oid, `order_id`), `company_id` = COALESCE(:cmp, `company_id`), '
                . '`contact_id` = COALESCE(:cnt, `contact_id`), `invoice_number` = :no, `invoice_kind` = :knd, '
                . '`invoice_status` = :st, `buyer_entity_type` = :btp, `issue_date` = :idt, '
                . '`payment_due_date` = :pdt, `payment_status` = :pst, `currency` = :cur, `subtotal` = :sub, '
                . '`tax_total` = :tax, `grand_total` = :grd, `ksef_number` = :ksf, '
                . '`ksef_qr_verification_url` = :qr, `is_shared` = :shr, `special_access` = :sa WHERE `id` = :eid'
            )->execute($params + [':eid' => $existingId]);

            return $existingId;
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsInvoicesTbl}` (`order_id`, `company_id`, `contact_id`, "
            . '`invoice_number`, `invoice_kind`, `invoice_status`, `buyer_entity_type`, `issue_date`, '
            . '`payment_due_date`, `payment_status`, `currency`, `subtotal`, `tax_total`, `grand_total`, '
            . '`ksef_number`, `ksef_qr_verification_url`, `is_shared`, `special_access`) '
            . 'VALUES (:oid, :cmp, :cnt, :no, :knd, :st, :btp, :idt, :pdt, :pst, :cur, :sub, :tax, :grd, '
            . ':ksf, :qr, :shr, :sa)'
        )->execute($params);

        return (int) $cmsPdo->lastInsertId();
    }

    private function resolveTargetAccess(bool $passesGate, int $wsAccess): int
    {
        if ($passesGate) {
            return 1;
        }

        return $wsAccess !== 1 ? $wsAccess : 0;
    }

    /** @param array<string, mixed> $inv */
    private function syncOrderKsefAndPaymentFromInvoice(PDO $cmsPdo, int $cmsOrderId, array $inv): void
    {
        $ordersTbl = AppTier::cms()->moduleTable('orders');
        $ksef = trim((string) ($inv['ksef_number'] ?? ''));
        $isPaid = (string) ($inv['payment_status'] ?? '') === 'paid';
        if ($ksef === '' && !$isPaid) {
            return;
        }
        $sets = [];
        $params = [':oid' => $cmsOrderId];
        if ($ksef !== '') {
            $sets[] = '`ksef_reference_number` = :ksf';
            $params[':ksf'] = $ksef;
        }
        if ($isPaid) {
            $sets[] = "`payment_status` = CASE WHEN `payment_status` IN ('pending', 'unpaid') "
                . "THEN 'paid' ELSE `payment_status` END";
        }
        $cmsPdo->prepare("UPDATE `{$ordersTbl}` SET " . implode(', ', $sets) . ' WHERE `id` = :oid')
            ->execute($params);
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingCmsInvoices(PDO $cmsPdo, string $cmsInvoicesTbl): array
    {
        $byWsId = $this->repo->preloadIdentityMapPairs('invoices', 'cms_invoices');
        $byNo = [];
        $stmt = $cmsPdo->query("SELECT `id`, `invoice_number` FROM `{$cmsInvoicesTbl}`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $no = trim((string) ($row['invoice_number'] ?? ''));
            if ($no !== '') {
                $byNo[$no] = (int) $row['id'];
            }
        }

        return [$byWsId, $byNo];
    }
}
