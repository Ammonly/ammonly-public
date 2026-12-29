<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\CmsComplaintTicketSyncService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository\SqlCmsCheckoutLogisticsRepository;
use PDO;

/**
 * Projects Workspace aftersales threads (`#50 Tickets`, `#85 Comments`), `#92 SoldItems`,
 * and `#99 Digitals` licenses into CMS (`t3_`) tables with strict sharing/visibility gates
 * and batch preloading (zero per-row N+1 SELECTs and zero cross-tier physical FK columns).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsAftersalesAndAssetProjector
{
    private SqlCmsRmaCommentProjector $commentProjector;

    public function __construct(
        private SqlCmsErpMirrorSyncRepository $repo,
        ?SqlCmsRmaCommentProjector $commentProjector = null
    ) {
        $this->commentProjector = $commentProjector ?? new SqlCmsRmaCommentProjector($repo);
    }

    public function projectSoldItemsAndDigitalsToCms(int $limit = 100): int
    {
        return $this->provisionPaidDigitalDeliveries($limit) + $this->syncSoldItems($limit);
    }

    public function projectRmaTicketsAndCommentsToCms(int $limit = 100): int
    {
        $cmsComplaintsTbl = AppTier::cms()->moduleTable('complaints');
        $wsTicketsTbl = AppTier::workspace()->moduleTable('tickets');
        if (!$this->repo->tableExists($cmsComplaintsTbl) || !$this->repo->tableExists($wsTicketsTbl)) {
            return 0;
        }
        $pdo = $this->repo->getPdo();
        $cCols = SqlTableSchemaHelper::getTableColumns($pdo, $cmsComplaintsTbl);
        $numCol = isset($cCols['complaint_number']) ? '`complaint_number`' : "'' AS `complaint_number`";
        $tnoCol = isset($cCols['ticket_no']) ? '`ticket_no`' : "'' AS `ticket_no`";
        $stmt = $pdo->prepare(
            "SELECT `id`, {$numCol}, {$tnoCol}, `status` FROM `{$cmsComplaintsTbl}` ORDER BY `id` DESC LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        $complaints = $stmt->fetchAll(PDO::FETCH_ASSOC);
        [$complaintByTicketId, $ticketsById] = $complaints !== []
            ? $this->correlateComplaintsWithWorkspaceTickets($pdo, $wsTicketsTbl, $complaints)
            : [[], []];
        if ($complaintByTicketId === []) {
            return 0;
        }
        $this->applyComplaintStatusUpdates(
            $pdo, $cmsComplaintsTbl, $complaintByTicketId, $ticketsById, isset($cCols['internal_notes'])
        );

        return $this->commentProjector->syncPublicTicketCommentsBatch($pdo, $pdo, $complaintByTicketId);
    }

    /**
     * @param list<array<string, mixed>> $complaints
     * @return array{0: array<int, int>, 1: array<int, array<string, mixed>>}
     */
    private function correlateComplaintsWithWorkspaceTickets(
        PDO $pdo, string $wsTicketsTbl, array $complaints
    ): array {
        $mappedWsByCms = array_flip($this->repo->preloadIdentityMapPairs('tickets', 'cms_complaints'));
        $complaintByTicketNo = [];
        $mappedWsIds = [];
        foreach ($complaints as $comp) {
            $cid = (int) $comp['id'];
            if (isset($mappedWsByCms[$cid])) {
                $mappedWsIds[$mappedWsByCms[$cid]] = $cid;
            }
            $tno = trim((string) (($comp['ticket_no'] ?? '') ?: ($comp['complaint_number'] ?? '')));
            if ($tno !== '') {
                $complaintByTicketNo[$tno] = $cid;
            }
        }

        $clauses = [];
        $bind = [];
        if ($mappedWsIds !== []) {
            $ids = array_keys($mappedWsIds);
            $clauses[] = '`id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $bind = array_merge($bind, $ids);
        }
        if ($complaintByTicketNo !== []) {
            $nos = array_keys($complaintByTicketNo);
            $clauses[] = '`ticket_no` IN (' . implode(',', array_fill(0, count($nos), '?')) . ')';
            $bind = array_merge($bind, $nos);
        }
        if ($clauses === []) {
            return [[], []];
        }

        $stmt = $pdo->prepare(
            "SELECT `id`, `ticket_no`, `ticket_status`, `resolution_comment` FROM `{$wsTicketsTbl}` "
            . 'WHERE ' . implode(' OR ', $clauses)
        );
        $stmt->execute($bind);
        $complaintByTicketId = [];
        $ticketsById = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $tRow) {
            $tid = (int) $tRow['id'];
            $tno = trim((string) ($tRow['ticket_no'] ?? ''));
            $cid = $mappedWsIds[$tid] ?? ($tno !== '' ? ($complaintByTicketNo[$tno] ?? 0) : 0);
            if ($cid > 0) {
                $complaintByTicketId[$tid] = $cid;
                $ticketsById[$tid] = $tRow;
            }
        }

        return [$complaintByTicketId, $ticketsById];
    }

    /**
     * @param array<int, int>                  $complaintByTicketId
     * @param array<int, array<string, mixed>> $ticketsById
     */
    private function applyComplaintStatusUpdates(
        PDO $cmsPdo, string $cmsComplaintsTbl, array $complaintByTicketId, array $ticketsById, bool $hasNotes
    ): void {
        foreach ($complaintByTicketId as $wsTicketId => $complaintId) {
            $tRow = $ticketsById[$wsTicketId] ?? null;
            if ($tRow === null) {
                continue;
            }
            $mapped = CmsComplaintTicketSyncService::mapTicketStatusToComplaintStatus(
                (string) ($tRow['ticket_status'] ?? 'verification'),
                $cmsPdo
            );
            $notesSql = $hasNotes ? ', `internal_notes` = COALESCE(:nt, `internal_notes`)' : '';
            $params = [':st' => $mapped, ':id' => $complaintId];
            if ($hasNotes) {
                $params[':nt'] = $tRow['resolution_comment'] ?? null;
            }
            $cmsPdo->prepare("UPDATE `{$cmsComplaintsTbl}` SET `status` = :st{$notesSql} WHERE `id` = :id")
                ->execute($params);
        }
    }

    private function provisionPaidDigitalDeliveries(int $limit): int
    {
        $digitalsTbl = AppTier::cms()->moduleTable('digital_deliveries');
        $ordersTbl = AppTier::cms()->moduleTable('orders');
        $orderItemsTbl = AppTier::cms()->moduleTable('order_items');
        $productsTbl = AppTier::cms()->moduleTable('products');
        if (
            !$this->repo->tableExists($digitalsTbl)
            || !$this->repo->tableExists($ordersTbl)
            || !$this->repo->tableExists($productsTbl)
        ) {
            return 0;
        }
        $cmsPdo = $this->repo->getPdo();
        $pCols = SqlTableSchemaHelper::getTableColumns($cmsPdo, $productsTbl);
        if (!isset($pCols['is_digital_or_custom'])) {
            return 0;
        }
        $stmt = $cmsPdo->prepare(
            'SELECT o.`id` AS `order_id`, o.`user_id`, oi.`name` '
            . "FROM `{$ordersTbl}` o "
            . "INNER JOIN `{$orderItemsTbl}` oi ON oi.`order_id` = o.`id` "
            . "INNER JOIN `{$productsTbl}` p ON p.`id` = oi.`product_id` "
            . "WHERE o.`payment_status` = 'paid' AND o.`user_id` IS NOT NULL AND p.`is_digital_or_custom` = 1 "
            . 'ORDER BY o.`id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $existingKeys = $this->preloadExistingDigitalKeys($cmsPdo, $digitalsTbl, array_column($rows, 'order_id'));
        $created = 0;
        foreach ($rows as $r) {
            $oid = (int) $r['order_id'];
            $name = (string) $r['name'];
            $key = $oid . '|' . $name;
            if (isset($existingKeys[$key])) {
                continue;
            }
            $lic = SqlCmsCheckoutLogisticsRepository::allocateDocumentNumber($cmsPdo, 'digitals');
            $cmsPdo->prepare(
                "INSERT INTO `{$digitalsTbl}` (`order_id`, `customer_id`, `digital_name`, "
                . '`license_key`, `download_url`, `special_access`) VALUES (:oid, :cid, :nm, :lic, :url, 1)'
            )->execute([
                ':oid' => $oid,
                ':cid' => (int) $r['user_id'],
                ':nm'  => $name,
                ':lic' => $lic,
                ':url' => '/cms/account/downloads',
            ]);
            $existingKeys[$key] = true;
            $created++;
        }

        return $created;
    }

    private function syncSoldItems(int $limit): int
    {
        $wsSoldTbl = AppTier::workspace()->moduleTable('sold_items');
        $cmsSoldTbl = AppTier::cms()->moduleTable('sold_items');
        if (!$this->repo->tableExists($wsSoldTbl) || !$this->repo->tableExists($cmsSoldTbl)) {
            return 0;
        }
        $pdo = $this->repo->getPdo();
        $sCols = SqlTableSchemaHelper::getTableColumns($pdo, $wsSoldTbl);
        if (!isset($sCols['is_shared'])) {
            return 0;
        }

        $compMap = $this->repo->preloadCompanyIdMap();
        $ordMap = $this->repo->preloadOrderIdMap();
        [$existingByWsId, $existingByNo] = $this->preloadExistingSoldItems($pdo, $cmsSoldTbl);
        $clauses = ['(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)'];
        $params = [];
        if ($existingByWsId !== []) {
            $idsSql = implode(',', array_map('intval', array_slice(array_keys($existingByWsId), 0, 500)));
            $clauses[] = "`id` IN ({$idsSql})";
        }
        foreach (array_slice(array_keys($existingByNo), 0, 300) as $idx => $no) {
            $ph = ':sn' . $idx;
            $clauses[] = "`sold_item_no` = {$ph}";
            $params[$ph] = $no;
        }
        $where = '(' . implode(' OR ', $clauses) . ')';
        $stmt = $pdo->prepare(
            'SELECT `id`, `sold_item_no`, `sold_item_name`, `item_type`, `status`, `identifier`, `quantity`, '
            . '`company_id`, `order_id`, `sold_date`, `expiry_date`, `is_shared`, `special_access` '
            . "FROM `{$wsSoldTbl}` WHERE {$where} ORDER BY `id` DESC LIMIT :lim"
        );
        foreach ($params as $ph => $val) {
            $stmt->bindValue($ph, $val);
        }
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $cnt = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $wsId = (int) $r['id'];
            $sno = trim((string) ($r['sold_item_no'] ?? ''));
            $existingId = $existingByWsId[$wsId] ?? ($sno !== '' ? ($existingByNo[$sno] ?? 0) : 0);
            $savedId = $this->upsertSoldItemMirror($pdo, $cmsSoldTbl, $r, $compMap, $ordMap, $existingId);
            if ($savedId !== null) {
                $this->repo->recordIdentityMapping('sold_items', $wsId, 'cms_sold_items', $savedId);
                $existingByWsId[$wsId] = $savedId;
                if ($sno !== '') {
                    $existingByNo[$sno] = $savedId;
                }
                $cnt++;
            }
        }

        return $cnt;
    }

    /**
     * @param array<string, mixed> $r
     * @param array<int, int>      $compMap
     * @param array<int, int>      $ordMap
     */
    private function upsertSoldItemMirror(
        PDO $cmsPdo, string $cmsSoldTbl, array $r, array $compMap, array $ordMap, int $existingId
    ): ?int {
        $wsCompId = !empty($r['company_id']) ? (int) $r['company_id'] : null;
        $wsOrdId = !empty($r['order_id']) ? (int) $r['order_id'] : null;
        $cmsCompId = $wsCompId !== null ? ($compMap[$wsCompId] ?? null) : null;
        $cmsOrdId = $wsOrdId !== null ? ($ordMap[$wsOrdId] ?? null) : null;
        $wsAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $wsAccess === 1;
        if ($existingId <= 0 && (!$isActiveShared || ($cmsCompId === null && $cmsOrdId === null))) {
            return null;
        }
        $targetAccess = $this->resolveTargetAccess($isActiveShared, $wsAccess);
        $params = [
            ':no' => $r['sold_item_no'] ?? null, ':nm' => (string) $r['sold_item_name'],
            ':tp' => (string) ($r['item_type'] ?? 'product'), ':st' => (string) ($r['status'] ?? 'active'),
            ':idn' => $r['identifier'] ?? null, ':qty' => max(1, (int) ($r['quantity'] ?? 1)),
            ':sc' => $cmsCompId, ':so' => $cmsOrdId,
            ':sd' => $r['sold_date'] ?? null, ':ed' => $r['expiry_date'] ?? null, ':sa' => $targetAccess,
        ];
        if ($existingId > 0) {
            $cmsPdo->prepare(
                "UPDATE `{$cmsSoldTbl}` SET `sold_item_no` = :no, `sold_item_name` = :nm, `item_type` = :tp, "
                . '`status` = :st, `identifier` = :idn, `quantity` = :qty, `company_id` = :sc, `order_id` = :so, '
                . '`sold_date` = :sd, `expiry_date` = :ed, `special_access` = :sa WHERE `id` = :id'
            )->execute($params + [':id' => $existingId]);

            return $existingId;
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsSoldTbl}` (`sold_item_no`, `sold_item_name`, `item_type`, `status`, `identifier`, "
            . '`quantity`, `company_id`, `order_id`, `sold_date`, `expiry_date`, `special_access`) '
            . 'VALUES (:no, :nm, :tp, :st, :idn, :qty, :sc, :so, :sd, :ed, :sa)'
        )->execute($params);

        return (int) $cmsPdo->lastInsertId();
    }

    private function resolveTargetAccess(bool $isActiveShared, int $wsAccess): int
    {
        if ($isActiveShared) {
            return 1;
        }

        return $wsAccess !== 1 ? $wsAccess : 0;
    }

    /**
     * @param list<int|string> $orderIds
     * @return array<string, true>
     */
    private function preloadExistingDigitalKeys(PDO $cmsPdo, string $digitalsTbl, array $orderIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $cmsPdo->prepare(
            "SELECT `order_id`, `digital_name` FROM `{$digitalsTbl}` WHERE `order_id` IN ({$ph})"
        );
        $stmt->execute($ids);
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $keys[((int) $row['order_id']) . '|' . ((string) $row['digital_name'])] = true;
        }

        return $keys;
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingSoldItems(PDO $cmsPdo, string $cmsSoldTbl): array
    {
        $byWsId = $this->repo->preloadIdentityMapPairs('sold_items', 'cms_sold_items');
        $byNo = [];
        $stmt = $cmsPdo->query("SELECT `id`, `sold_item_no` FROM `{$cmsSoldTbl}`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $no = trim((string) ($r['sold_item_no'] ?? ''));
            if ($no !== '') {
                $byNo[$no] = (int) $r['id'];
            }
        }

        return [$byWsId, $byNo];
    }
}
