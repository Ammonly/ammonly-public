<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Infrastructure\Security\ShopToCrmCorrelationOwnershipGuard;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Outbound Shop -> CRM/Helpdesk persistence adapter for Storefront `#66 Quotes`,
 * `#85/#2085 RMA Comments`, and `#84 Calendar` slot reservations via `PanelShopTierConnectionPool`.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SqlShopErpMirrorSyncRepository
{
    private const string SQL_FROM_OPEN = 'FROM `';
    private const string SQL_UPDATE_OPEN = 'UPDATE `';

    /** @var array<string, bool> */
    private array $tableCache = [];

    private readonly PanelShopTierConnectionPool $pool;
    private readonly SqlShopCalendarReservationRepository $calendarRepo;

    public function __construct(
        PDO $pdo,
        ?PanelShopTierConnectionPool $pool = null
    ) {
        $this->pool = $pool ?? PanelShopTierConnectionPool::fromEnvironment($pdo);
        $this->calendarRepo = new SqlShopCalendarReservationRepository($this);
    }

    private static function shopQuotesTable(): string
    {
        return AppTier::shop()->moduleTable('quotes');
    }

    private static function crmQuotesTable(): string
    {
        return AppTier::crm()->moduleTable('quotes');
    }

    private static function shopCommentsTable(): string
    {
        return AppTier::shop()->moduleTable('complaint_comments');
    }

    public function getPool(): PanelShopTierConnectionPool
    {
        return $this->pool;
    }

    public function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableCache)) {
            return $this->tableCache[$table];
        }
        $targetPdo = $this->pool->pdoForTable($table);
        $isSqlite = (string) $targetPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1"
            : 'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1';
        $stmt = $targetPdo->prepare($sql);
        $stmt->execute([':t' => $table]);

        return $this->tableCache[$table] = ($stmt->fetchColumn() !== false);
    }

    /** @return ?array<string, mixed> */
    public function findShopQuoteById(int $shopQuoteId): ?array
    {
        if ($shopQuoteId <= 0 || !$this->tableExists(self::shopQuotesTable())) {
            return null;
        }
        $stmt = $this->pool->shop()->prepare(
            'SELECT `id`, `crm_quote_id`, `quote_number`, `subject`, `quote_stage`, `company_id`, '
            . '`crm_company_id`, `user_id`, `cart_id`, `valid_until`, `currency`, `subtotal`, '
            . '`tax_total`, `grand_total`, `items_json`, `rfq_notes`, `special_access` '
            . self::SQL_FROM_OPEN . self::shopQuotesTable() . '` WHERE `id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $shopQuoteId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function syncShopCustomerToCrm(int $shopUserId): ?int
    {
        return (new SqlShopCustomerIdentitySyncRepository($this))->syncShopCustomerToCrm($shopUserId);
    }

    /** @param array<string, mixed> $quoteRow */
    public function upsertCrmQuoteFromShop(array $quoteRow, ?int $crmCompanyId, int $ownerId = 1): int
    {
        if (!$this->tableExists(self::crmQuotesTable())) {
            return 0;
        }
        $identitySync = new SqlShopCustomerIdentitySyncRepository($this);
        $crmContactId = !empty($quoteRow['user_id'])
            ? $identitySync->resolveCrmContactIdForShopUser((int) $quoteRow['user_id'])
            : null;
        $catalogMaps = $identitySync->preloadCrmCatalogIdsByShopId();

        return SyncExecutionContext::runSuppressed(
            fn(): int => $this->persistCrmQuoteFromShop($quoteRow, $crmCompanyId, $crmContactId, $catalogMaps, $ownerId)
        );
    }

    /**
     * @param array<string, mixed>                                         $quoteRow
     * @param array{products: array<int, int>, services: array<int, int>} $catalogMaps
     */
    private function persistCrmQuoteFromShop(
        array $quoteRow,
        ?int $crmCompanyId,
        ?int $crmContactId,
        array $catalogMaps,
        int $ownerId,
    ): int {
        $crmPdo = $this->pool->crm();
        $quoteNo = (string) $quoteRow['quote_number'];
        $shopQuoteId = (int) ($quoteRow['id'] ?? 0);
        [$allowed, $existingId, $isCrmOriginated] = ShopToCrmCorrelationOwnershipGuard::resolveQuoteTarget(
            $crmPdo,
            $quoteRow,
            $quoteNo,
            $shopQuoteId,
            $crmCompanyId,
            new SqlSyncIdentityMapRepository($this->pool->panel())
        );
        if (!$allowed) {
            error_log(sprintf(
                '[SqlShopErpMirrorSyncRepository] Blocked Shop->CRM quote retargeting (shop_quote_id=%d).',
                $shopQuoteId
            ));
            return 0;
        }
        $items = array_values(JsonArrayHelper::decode((string) ($quoteRow['items_json'] ?? '[]')));
        $desc = (string) json_encode([
            'rfq_notes' => (string) ($quoteRow['rfq_notes'] ?? ''),
            'items'     => $items,
        ], JSON_UNESCAPED_UNICODE);

        if ($existingId > 0) {
            $setSql = $isCrmOriginated ? '`quote_stage` = :stg' : '`quote_stage` = :stg, `description` = :dsc';
            $updParams = [':stg' => (string) $quoteRow['quote_stage'], ':id' => $existingId]
                + ($isCrmOriginated ? [] : [':dsc' => $desc]);
            $crmPdo->prepare(
                self::SQL_UPDATE_OPEN . self::crmQuotesTable() . "` SET {$setSql} "
                . 'WHERE `id` = :id AND `special_access` = 1'
            )->execute($updParams);

            return $existingId;
        }

        $currencyCode = (string) ($quoteRow['currency'] ?? 'EUR');
        $qCols = SqlTableSchemaHelper::getTableColumns($crmPdo, self::crmQuotesTable());
        $hasCurId = isset($qCols['currency_id']);
        $hasShopQid = isset($qCols['shop_quote_id']) && $shopQuoteId > 0;
        $optCols = ($hasCurId ? '`currency_id`, ' : '') . ($hasShopQid ? '`shop_quote_id`, ' : '');
        $optVals = ($hasCurId ? ':cur_id, ' : '') . ($hasShopQid ? ':sqid, ' : '');
        $params = [
            ':subj' => (string) $quoteRow['subject'], ':qno' => $quoteNo,
            ':stg' => (string) $quoteRow['quote_stage'], ':cid' => $crmCompanyId, ':uid' => $crmContactId,
            ':vu' => $quoteRow['valid_until'] ?? null, ':cur' => $currencyCode,
            ':sub' => (float) ($quoteRow['subtotal'] ?? 0.0), ':tax' => (float) ($quoteRow['tax_total'] ?? 0.0),
            ':grand' => (float) ($quoteRow['grand_total'] ?? 0.0), ':dsc' => $desc,
            ':cby' => $ownerId, ':own' => $ownerId,
        ];
        if ($hasCurId) {
            $params[':cur_id'] = (new SqlShopCustomerSyncHelper($this->pool->panel(), null, $this->pool))
                ->resolveCrmCurrencyId($currencyCode);
        }
        if ($hasShopQid) {
            $params[':sqid'] = $shopQuoteId;
        }
        $crmPdo->prepare(
            'INSERT INTO `' . self::crmQuotesTable() . '` '
            . "(`subject`, `quote_number`, `quote_stage`, `category`, `company_id`, `account_id`, {$optCols}"
            . '`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, `description`, '
            . '`created_by`, `owner`, `special_access`) '
            . "VALUES (:subj, :qno, :stg, 'products', :cid, :uid, {$optVals}:vu, :cur, "
            . ':sub, :tax, :grand, :dsc, :cby, :own, 1)'
        )->execute($params);
        $crmId = (int) $crmPdo->lastInsertId();
        $this->replaceCrmQuoteInventory($crmId, $items, $currencyCode, $ownerId, $catalogMaps);

        return $crmId;
    }

    /**
     * @param list<mixed>                                               $items
     * @param array{products: array<int, int>, services: array<int, int>} $catalogMaps
     */
    private function replaceCrmQuoteInventory(
        int $crmQuoteId, array $items, string $currency, int $ownerId, array $catalogMaps
    ): void {
        $crmPrefix = AppTier::crm()->prefix();
        if ($crmQuoteId <= 0 || !$this->tableExists(AppTier::crm()->prefix()
            . 'mod_quotes_inventory') || $items === []) {
            return;
        }
        $crmPdo = $this->pool->crm();
        $startedTx = !$crmPdo->inTransaction();
        if ($startedTx) {
            $crmPdo->beginTransaction();
        }
        try {
            $crmPdo->prepare("DELETE FROM `{$crmPrefix}mod_quotes_inventory` WHERE `record_id` = :rid")
                ->execute([':rid' => $crmQuoteId]);
            $ins = $crmPdo->prepare(
                "INSERT INTO `{$crmPrefix}mod_quotes_inventory` ("
                . '`record_id`, `item_id`, `item_type`, `item_name`, `currency`, `exchange_rate`, `unit`, '
                . '`quantity`, `unit_price`, `net_amount`, `discount_percent`, `discount_amount`, '
                . '`price_after_discount`, `tax_percent`, `tax_amount`, `gross_amount`, `sort_order`, '
                . '`created_by`, `owner`) VALUES ('
                . ':rid, :iid, :tp, :nm, :cur, 1.00000000, :unit, :qty, :un, :net, 0.00, 0.00000000, '
                . ':pad, :txp, :txa, :gr, :srt, :cby, :own)'
            );
            foreach ($items as $idx => $it) {
                if (!is_array($it)) {
                    continue;
                }
                $this->insertQuoteInventoryRow($ins, $crmQuoteId, $idx, $it, $currency, $ownerId, $catalogMaps);
            }
            if ($startedTx) {
                $crmPdo->commit();
            }
        } catch (PDOException $e) {
            if ($startedTx && $crmPdo->inTransaction()) {
                $crmPdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed>                                        $it
     * @param array{products: array<int, int>, services: array<int, int>} $catalogMaps
     */
    private function insertQuoteInventoryRow(
        PDOStatement $ins,
        int $crmQuoteId,
        int $idx,
        array $it,
        string $currency,
        int $ownerId,
        array $catalogMaps
    ): void {
        $qty = max(1, (int) ($it['quantity'] ?? 1));
        $uNet = round((float) ($it['unit_price_net'] ?? 0.0), 2);
        $uGross = round((float) ($it['unit_price_gross'] ?? 0.0), 2);
        $netAmt = round($uNet * $qty, 2);
        $grossAmt = round($uGross * $qty, 2);
        $isSrv = ($it['item_type'] ?? 'product') === 'service';
        $shopItemId = (int) ($isSrv ? ($it['service_id'] ?? 0) : ($it['product_id'] ?? 0));
        $mapPool = $isSrv ? $catalogMaps['services'] : $catalogMaps['products'];
        $crmItemId = $shopItemId > 0 ? ($mapPool[$shopItemId] ?? null) : null;
        $ins->execute([
            ':rid' => $crmQuoteId, ':iid' => $crmItemId, ':tp' => $isSrv ? 'service' : 'product',
            ':nm' => (string) ($it['name'] ?? 'Item'), ':cur' => $currency, ':unit' => 'pcs',
            ':qty' => $qty, ':un' => $uNet, ':net' => $netAmt, ':pad' => $netAmt,
            ':txp' => (float) ($it['tax_rate'] ?? 0.0), ':txa' => round($grossAmt - $netAmt, 2),
            ':gr' => $grossAmt, ':srt' => ($idx + 1) * 10, ':cby' => $ownerId, ':own' => $ownerId,
        ]);
    }

    public function linkShopQuoteToCrm(int $shopQuoteId, int $crmQuoteId): void
    {
        if (!$this->tableExists(self::shopQuotesTable())) {
            return;
        }
        $this->pool->shop()
            ->prepare(self::SQL_UPDATE_OPEN . self::shopQuotesTable() . '` SET `crm_quote_id` = :cid WHERE `id` = :id')
            ->execute([':cid' => $crmQuoteId, ':id' => $shopQuoteId]);
    }

    /** @return ?array<string, mixed> */
    public function findShopComplaintCommentWithParent(int $shopCommentId): ?array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($shopCommentId <= 0 || !$this->tableExists(self::shopCommentsTable())) {
            return null;
        }
        $stmt = $this->pool->shop()->prepare(
            'SELECT cc.`id`, cc.`complaint_id`, cc.`crm_comment_id`, cc.`helpdesk_comment_id`, cc.`content`, '
            . 'cc.`author_display_name`, cc.`author_origin_type`, cc.`is_synced`, '
            . 'c.`crm_ticket_id`, c.`helpdesk_ticket_id` '
            . self::SQL_FROM_OPEN . self::shopCommentsTable() . '` cc '
            . "INNER JOIN `{$shopPrefix}mod_complaints_records` c ON c.`id` = cc.`complaint_id` "
            . 'WHERE cc.`id` = :id LIMIT 1'
        );
        $stmt->execute([':id' => $shopCommentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    public function persistTicketCommentAcrossTiers(
        int $shopCommentId,
        int $crmTicketId,
        int $hdTicketId,
        string $content,
        string $author
    ): int {
        $crmPrefix = AppTier::crm()->prefix();
        $helpdeskPrefix = AppTier::helpdesk()->prefix();
        $crmCommentId = 0;
        if ($crmTicketId > 0 && $this->tableExists(AppTier::crm()->moduleTable('comments'))) {
            $crmPdo = $this->pool->crm();
            $ins = $crmPdo->prepare(
                "INSERT INTO `{$crmPrefix}mod_comments_records` "
                . '(`content`, `target_module`, `target_record_id`, `ticket_id`, `author_display_name`, '
                . '`author_origin_type`, `is_sync_enabled`, `created_by`, `owner`, `special_access`) '
                . "VALUES (:cnt, 'tickets', :tid1, :tid2, :auth, 'helpdesk_contact', 1, 1, 1, 1)"
            );
            $ins->execute([':cnt' => $content, ':tid1' => $crmTicketId, ':tid2' => $crmTicketId, ':auth' => $author]);
            $crmCommentId = (int) $crmPdo->lastInsertId();
        }

        $hdCommentId = null;
        if ($hdTicketId > 0 && $this->tableExists(AppTier::helpdesk()->moduleTable('comments'))) {
            $hdPdo = $this->pool->helpdesk();
            $hdIns = $hdPdo->prepare(
                "INSERT INTO `{$helpdeskPrefix}mod_comments_records` "
                . '(`content`, `target_module`, `target_record_id`, `ticket_id`, `author_display_name`, '
                . '`author_origin_type`, `created_by`, `owner`, `special_access`) '
                . "VALUES (:cnt, 'tickets', :tid1, :tid2, :auth, 'helpdesk_contact', 1, 1, 1)"
            );
            $hdIns->execute([':cnt' => $content, ':tid1' => $hdTicketId, ':tid2' => $hdTicketId, ':auth' => $author]);
            $hdCommentId = (int) $hdPdo->lastInsertId();
        }

        if ($crmCommentId > 0 && $this->tableExists(self::shopCommentsTable())) {
            $this->pool->shop()->prepare(
                self::SQL_UPDATE_OPEN . self::shopCommentsTable() . '` SET `crm_comment_id` = :cid, '
                . '`helpdesk_comment_id` = :hid, `is_synced` = 1 WHERE `id` = :id'
            )->execute([':cid' => $crmCommentId, ':hid' => $hdCommentId, ':id' => $shopCommentId]);
        }

        return $crmCommentId;
    }

    /** @return ?array<string, mixed> */
    public function findShopAppointmentById(int $shopAppointmentId): ?array
    {
        return $this->calendarRepo->findShopAppointmentById($shopAppointmentId);
    }

    public function hasCrmCalendarConflict(string $uid, string $startStr, string $endStr): bool
    {
        return $this->calendarRepo->hasCrmCalendarConflict($uid, $startStr, $endStr);
    }

    /**
     * @param array<string, mixed> $appt
     * @return array{status: string, event_id: ?int}
     */
    public function reserveCrmCalendarEventAtomic(array $appt, ?int $crmCompanyId): array
    {
        return $this->calendarRepo->reserveCrmCalendarEventAtomic($appt, $crmCompanyId);
    }

    /** @param array<string, mixed> $appt */
    public function upsertCrmCalendarEvent(array $appt, ?int $crmCompanyId): int
    {
        return $this->calendarRepo->upsertCrmCalendarEvent($appt, $crmCompanyId);
    }

    public function updateShopAppointmentSyncState(int $shopId, ?int $crmEventId, string $status): void
    {
        $this->calendarRepo->updateShopAppointmentSyncState($shopId, $crmEventId, $status);
    }
}
