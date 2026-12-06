<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\ShopComplaintTicketSyncService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use PDO;

/**
 * Projects CRM/Helpdesk aftersales threads (`#50/#2050 Tickets`, `#85/#2085 Comments`),
 * `#92 SoldItems`, and `#99 Digitals` licenses into Tier 4 `s_*` storefront tables with
 * strict sharing/visibility gates and batch preloading (zero per-row N+1 SELECTs).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopAftersalesAndAssetProjector
{
    private SqlShopRmaCommentProjector $commentProjector;

    public function __construct(
        private SqlShopErpMirrorSyncRepository $repo,
        ?SqlShopRmaCommentProjector $commentProjector = null
    ) {
        $this->commentProjector = $commentProjector ?? new SqlShopRmaCommentProjector($repo);
    }

    public function projectSoldItemsAndDigitalsToShop(int $limit = 100): int
    {
        return $this->provisionPaidDigitalDeliveries($limit) + $this->syncSoldItems($limit);
    }

    public function projectRmaTicketsAndCommentsToShop(int $limit = 100): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (
            !$this->repo->tableExists(AppTier::shop()->moduleTable('complaints'))
            || !$this->repo->tableExists(AppTier::crm()->moduleTable('tickets'))
        ) {
            return 0;
        }
        $pool = $this->repo->getPool();
        $shopPdo = $pool->shop();
        $crmPdo = $pool->crm();
        $cCols = SqlTableSchemaHelper::getTableColumns($shopPdo, AppTier::shop()->moduleTable('complaints'));
        if (!isset($cCols['crm_ticket_id'])) {
            return 0;
        }
        $stmt = $shopPdo->prepare(
            "SELECT `id`, `crm_ticket_id`, `status` FROM `{$shopPrefix}mod_complaints_records` "
            . 'WHERE `crm_ticket_id` IS NOT NULL AND `crm_ticket_id` > 0 ORDER BY `id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        $complaints = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $complaintByTicketId = [];
        foreach ($complaints as $comp) {
            $complaintByTicketId[(int) $comp['crm_ticket_id']] = (int) $comp['id'];
        }
        $ticketsById = $this->preloadCrmTicketsById($crmPdo, array_keys($complaintByTicketId));
        $this->applyComplaintStatusUpdates($shopPdo, $complaints, $ticketsById, isset($cCols['internal_notes']));

        return $this->commentProjector->syncPublicTicketCommentsBatch($crmPdo, $shopPdo, $complaintByTicketId);
    }

    /**
     * @param list<array<string, mixed>>        $complaints
     * @param array<int, array<string, mixed>>  $ticketsById
     */
    private function applyComplaintStatusUpdates(
        PDO $shopPdo,
        array $complaints,
        array $ticketsById,
        bool $hasNotes
    ): void {
        $shopPrefix = AppTier::shop()->prefix();
        foreach ($complaints as $comp) {
            $tRow = $ticketsById[(int) $comp['crm_ticket_id']] ?? null;
            if ($tRow === null) {
                continue;
            }
            $mapped = ShopComplaintTicketSyncService::mapTicketStatusToComplaintStatus(
                (string) ($tRow['ticket_status'] ?? 'verification')
            );
            $notesSql = $hasNotes ? ', `internal_notes` = COALESCE(:nt, `internal_notes`)' : '';
            $params = [':st' => $mapped, ':id' => (int) $comp['id']];
            if ($hasNotes) {
                $params[':nt'] = $tRow['resolution_comment'] ?? null;
            }
            $shopPdo->prepare("UPDATE `{$shopPrefix}mod_complaints_records` SET `status` = :st{$notesSql} "
                . "WHERE `id` = :id")
                ->execute($params);
        }
    }

    private function provisionPaidDigitalDeliveries(int $limit): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        if (
            !$this->repo->tableExists(AppTier::shop()->moduleTable('digital_deliveries'))
            || !$this->repo->tableExists(AppTier::shop()->moduleTable('orders'))
            || !$this->repo->tableExists(AppTier::shop()->moduleTable('products'))
        ) {
            return 0;
        }
        $shopPdo = $this->repo->getPool()->shop();
        $pCols = SqlTableSchemaHelper::getTableColumns($shopPdo, AppTier::shop()->moduleTable('products'));
        if (!isset($pCols['is_digital_or_custom'])) {
            return 0;
        }
        $stmt = $shopPdo->prepare(
            'SELECT o.`id` AS `order_id`, o.`user_id`, oi.`name` '
            . "FROM `{$shopPrefix}mod_orders_records` o "
            . "INNER JOIN `{$shopPrefix}mod_order_items_records` oi ON oi.`order_id` = o.`id` "
            . "INNER JOIN `{$shopPrefix}mod_products_records` p ON p.`id` = oi.`product_id` "
            . "WHERE o.`payment_status` = 'paid' AND o.`user_id` IS NOT NULL AND p.`is_digital_or_custom` = 1 "
            . 'ORDER BY o.`id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $existingKeys = $this->preloadExistingDigitalKeys($shopPdo, array_column($rows, 'order_id'));
        $created = 0;
        foreach ($rows as $r) {
            $oid = (int) $r['order_id'];
            $name = (string) $r['name'];
            $key = $oid . '|' . $name;
            if (isset($existingKeys[$key])) {
                continue;
            }
            $lic = SqlShopCheckoutLogisticsRepository::allocateDocumentNumber($shopPdo, 'digitals');
            $shopPdo->prepare(
                "INSERT INTO `{$shopPrefix}mod_digital_deliveries_records` (`order_id`, `customer_id`, `digital_name`, "
                . '`license_key`, `download_url`, `special_access`) VALUES (:oid, :cid, :nm, :lic, :url, 1)'
            )->execute([
                ':oid' => $oid,
                ':cid' => (int) $r['user_id'],
                ':nm'  => $name,
                ':lic' => $lic,
                ':url' => '/shop/account/downloads',
            ]);
            $existingKeys[$key] = true;
            $created++;
        }

        return $created;
    }

    private function syncSoldItems(int $limit): int
    {
        $crmPrefix = AppTier::crm()->prefix();
        if (
            !$this->repo->tableExists(AppTier::crm()->moduleTable('sold_items'))
            || !$this->repo->tableExists(AppTier::shop()->moduleTable('sold_items'))
        ) {
            return 0;
        }
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $shopPdo = $pool->shop();
        $sCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('sold_items'));
        if (!isset($sCols['is_shared'])) {
            return 0;
        }

        $compMap = $this->preloadShopIdMap(AppTier::shop()->moduleTable('companies'), 'crm_company_id');
        $ordMap = $this->preloadShopIdMap(AppTier::shop()->moduleTable('orders'), 'crm_order_id');
        $existingMap = $this->preloadShopIdMap(AppTier::shop()->moduleTable('sold_items'), 'crm_sold_item_id');
        $where = '(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)';
        if ($existingMap !== []) {
            $idsSql = implode(',', array_map('intval', array_slice(array_keys($existingMap), 0, 500)));
            $where = "({$where} OR `id` IN ({$idsSql}))";
        }
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `sold_item_no`, `sold_item_name`, `item_type`, `status`, `identifier`, `quantity`, '
            . '`company_id`, `order_id`, `sold_date`, `expiry_date`, `is_shared`, `special_access` '
            . "FROM `{$crmPrefix}mod_sold_items_records` WHERE {$where} ORDER BY `id` DESC LIMIT :lim"
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        $cnt = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $sid = (int) $r['id'];
            if ($this->upsertSoldItemMirror($shopPdo, $r, $compMap, $ordMap, isset($existingMap[$sid]))) {
                $existingMap[$sid] = 1;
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
        PDO $shopPdo,
        array $r,
        array $compMap,
        array $ordMap,
        bool $exists
    ): bool {
        $shopPrefix = AppTier::shop()->prefix();
        $sid = (int) $r['id'];
        $ccmp = !empty($r['company_id']) ? (int) $r['company_id'] : null;
        $cord = !empty($r['order_id']) ? (int) $r['order_id'] : null;
        $shopCompId = $ccmp !== null ? ($compMap[$ccmp] ?? null) : null;
        $shopOrdId = $cord !== null ? ($ordMap[$cord] ?? null) : null;
        $crmAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $crmAccess === 1;
        if (!$exists && (!$isActiveShared || ($shopCompId === null && $shopOrdId === null))) {
            return false;
        }
        $targetAccess = $this->resolveTargetAccess($isActiveShared, $crmAccess);
        $params = [
            ':s' => $sid, ':no' => $r['sold_item_no'] ?? null, ':nm' => (string) $r['sold_item_name'],
            ':tp' => (string) ($r['item_type'] ?? 'product'), ':st' => (string) ($r['status'] ?? 'active'),
            ':idn' => $r['identifier'] ?? null, ':qty' => max(1, (int) ($r['quantity'] ?? 1)),
            ':sc' => $shopCompId, ':cc' => $ccmp, ':so' => $shopOrdId, ':co' => $cord,
            ':sd' => $r['sold_date'] ?? null, ':ed' => $r['expiry_date'] ?? null, ':sa' => $targetAccess,
        ];
        $sql = $exists
            ? "UPDATE `{$shopPrefix}mod_sold_items_records` SET `sold_item_no` = :no, `sold_item_name` = :nm, "
            . '`item_type` = :tp, `status` = :st, `identifier` = :idn, `quantity` = :qty, `company_id` = :sc, '
            . '`crm_company_id` = :cc, `order_id` = :so, `crm_order_id` = :co, `sold_date` = :sd, '
            . '`expiry_date` = :ed, `special_access` = :sa WHERE `crm_sold_item_id` = :s'
            : "INSERT INTO `{$shopPrefix}mod_sold_items_records` (`crm_sold_item_id`, `sold_item_no`, "
                . "`sold_item_name`, "
            . '`item_type`, `status`, `identifier`, `quantity`, `company_id`, `crm_company_id`, `order_id`, '
            . '`crm_order_id`, `sold_date`, `expiry_date`, `special_access`) '
            . 'VALUES (:s, :no, :nm, :tp, :st, :idn, :qty, :sc, :cc, :so, :co, :sd, :ed, :sa)';
        $shopPdo->prepare($sql)->execute($params);

        return true;
    }

    private function resolveTargetAccess(bool $isActiveShared, int $crmAccess): int
    {
        if ($isActiveShared) {
            return 1;
        }

        return $crmAccess !== 1 ? $crmAccess : 0;
    }

    /**
     * @param list<int> $crmTicketIds
     * @return array<int, array<string, mixed>>
     */
    private function preloadCrmTicketsById(PDO $crmPdo, array $crmTicketIds): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $ids = array_values(array_unique(array_filter(array_map('intval', $crmTicketIds))));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $crmPdo->prepare(
            "SELECT `id`, `ticket_status`, `resolution_comment` FROM `{$crmPrefix}mod_tickets_records` "
                . "WHERE `id` IN ({$ph})"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    /**
     * @param list<int|string> $orderIds
     * @return array<string, true>
     */
    private function preloadExistingDigitalKeys(PDO $shopPdo, array $orderIds): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $shopPdo->prepare(
            "SELECT `order_id`, `digital_name` FROM `{$shopPrefix}mod_digital_deliveries_records` "
                . "WHERE `order_id` IN ({$ph})"
        );
        $stmt->execute($ids);
        $keys = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $keys[((int) $row['order_id']) . '|' . ((string) $row['digital_name'])] = true;
        }

        return $keys;
    }

    /** @return array<int, int> */
    private function preloadShopIdMap(string $table, string $crmCol): array
    {
        if (!$this->repo->tableExists($table)) {
            return [];
        }
        $map = [];
        $stmt = $this->repo->getPool()->shop()->query(
            "SELECT `id`, `{$crmCol}` FROM `{$table}` WHERE `{$crmCol}` IS NOT NULL"
        );
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r[$crmCol]] = (int) $r['id'];
        }

        return $map;
    }
}
