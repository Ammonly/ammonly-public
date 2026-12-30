<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use PDO;
use PDOException;
use PDOStatement;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Domain\DTO\SyncIdentityMapPayloadDto;
use App\Core\Sync\Infrastructure\Security\CmsToWorkspaceCorrelationOwnershipGuard;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;

/**
 * Outbound CMS -> Workspace persistence adapter and cross-tier identity/natural-key mapper for
 * `#66 Quotes`, `#85 RMA Comments`, `#84 Calendar`, and ERP read-model projectors.
 */
final readonly class SqlCmsErpMirrorSyncRepository
{
    private const int DEFAULT_PROFILE_ID = 2;

    private SqlCmsCalendarReservationRepository $calendarRepo;
    private SqlSyncIdentityMapRepository $identityMap;
    private SqlCmsRmaCommentProjector $rmaComments;

    public function __construct(private PDO $pdo)
    {
        $this->identityMap = new SqlSyncIdentityMapRepository($this->pdo);
        $this->calendarRepo = new SqlCmsCalendarReservationRepository($this);
        $this->rmaComments = new SqlCmsRmaCommentProjector($this);
    }

    public function getPdo(): PDO { return $this->pdo; }
    public function identityMap(): SqlSyncIdentityMapRepository { return $this->identityMap; }
    public function tableExists(string $table): bool { return SqlTableSchemaHelper::tableExists($this->pdo, $table); }

    public function recordIdentityMapping(
        string $wsModule, int $wsId, string $cmsModule, int $cmsId, int $profileId = self::DEFAULT_PROFILE_ID
    ): void {
        if ($wsId > 0 && $cmsId > 0) {
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                $profileId, 'workspace', $wsModule, $wsId, 'cms', $cmsModule, $cmsId
            ));
        }
    }

    public function resolveMappedTargetId(
        string $sourceTier, string $sourceModule, int $sourceId, string $targetTier, string $targetModule
    ): ?int {
        if ($sourceId <= 0) {
            return null;
        }
        $direct = $this->identityMap->resolveTargetId(
            $sourceTier, $sourceModule, $sourceId, $targetTier, $targetModule
        );
        if ($direct !== null || $sourceTier !== 'cms') {
            return $direct;
        }
        $alt = str_starts_with($sourceModule, 'cms_') ? substr($sourceModule, 4) : ('cms_' . $sourceModule);
        return $this->identityMap->resolveTargetId('cms', $alt, $sourceId, $targetTier, $targetModule);
    }

    /** @return array<int, int> Workspace ID => CMS ID */
    public function preloadIdentityMapPairs(string $wsModule, string $cmsModule): array
    {
        $tbl = SyncTierTableResolver::resolveAccessibleTable($this->pdo, 'core_sync_identity_map');
        if ($tbl === null) {
            return [];
        }
        $alt = str_starts_with($cmsModule, 'cms_') ? substr($cmsModule, 4) : ('cms_' . $cmsModule);
        $aliases = array_values(array_unique([$cmsModule, $alt]));
        $ph = implode(', ', array_fill(0, count($aliases), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `source_tier`, `source_record_id`, `target_record_id` FROM `{$tbl}` "
            . "WHERE (`source_tier` IN ('workspace', 'crm') AND `source_module` = ? "
            . "AND `target_tier` IN ('cms', 'shop') AND `target_module` IN ({$ph})) "
            . "OR (`source_tier` IN ('cms', 'shop') AND `source_module` IN ({$ph}) "
            . "AND `target_tier` IN ('workspace', 'crm') AND `target_module` = ?)"
        );
        $stmt->execute([$wsModule, ...$aliases, ...$aliases, $wsModule]);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (in_array($r['source_tier'], ['workspace', 'crm'], true)) {
                $map[(int) $r['source_record_id']] = (int) $r['target_record_id'];
            } else {
                $map[(int) $r['target_record_id']] ??= (int) $r['source_record_id'];
            }
        }
        return $map;
    }

    /** @return array<int, int> */
    public function preloadCompanyIdMap(): array
    {
        return $this->preloadNaturalKeyIdMap('companies', 'cms_companies', 'tax_identifier', 'vat_id', 'tax');
    }

    /** @return array<int, int> */
    public function preloadContactIdMap(): array
    {
        return $this->preloadNaturalKeyIdMap('contacts', 'cms_contacts', 'email', 'email', 'lower');
    }

    /** @return array<int, int> */
    public function preloadOrderIdMap(): array
    {
        return $this->preloadNaturalKeyIdMap('orders', 'cms_orders', 'order_number', 'order_number', 'trim');
    }

    /** @return array<int, int> */
    public function preloadCatalogIdMap(string $module): array
    {
        return $this->preloadNaturalKeyIdMap($module, 'cms_' . $module, 'sku', 'sku', 'trim');
    }

    /** @return array<int, int> */
    public function preloadNaturalKeyIdMap(
        string $wsMod, string $cmsMod, string $wsCol, string $cmsCol, string $normMode = 'trim'
    ): array {
        $map = $this->preloadIdentityMapPairs($wsMod, $cmsMod);
        $wsTbl = AppTier::workspace()->moduleTable($wsMod);
        $cmsTbl = AppTier::cms()->moduleTable($wsMod);
        if (!SqlTableSchemaHelper::hasColumn($this->pdo, $wsTbl, $wsCol)
            || !SqlTableSchemaHelper::hasColumn($this->pdo, $cmsTbl, $cmsCol)) {
            return $map;
        }
        $cmsByKey = [];
        $cmsStmt = $this->pdo->query("SELECT `id`, `{$cmsCol}` FROM `{$cmsTbl}` WHERE `{$cmsCol}` IS NOT NULL");
        foreach ($cmsStmt !== false ? $cmsStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $k = self::normalizeKey((string) $r[$cmsCol], $normMode);
            if ($k !== '') {
                $cmsByKey[$k] = (int) $r['id'];
            }
        }
        $wsStmt = $cmsByKey !== []
            ? $this->pdo->query("SELECT `id`, `{$wsCol}` FROM `{$wsTbl}` WHERE `{$wsCol}` IS NOT NULL")
            : false;
        foreach ($wsStmt !== false ? $wsStmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $wsId = (int) $r['id'];
            $k = self::normalizeKey((string) $r[$wsCol], $normMode);
            if (!isset($map[$wsId]) && $k !== '' && isset($cmsByKey[$k])) {
                $map[$wsId] = $cmsByKey[$k];
            }
        }
        return $map;
    }

    /** @param array<string, mixed> $cmsRow */
    public function resolveWorkspaceCompanyIdForCmsRecord(array $cmsRow): ?int
    {
        $cmsCompId = !empty($cmsRow['company_id']) ? (int) $cmsRow['company_id'] : 0;
        if ($cmsCompId <= 0) {
            return null;
        }
        $mapped = $this->resolveMappedTargetId('cms', 'cms_companies', $cmsCompId, 'workspace', 'companies');
        return $mapped ?? (array_flip($this->preloadCompanyIdMap())[$cmsCompId] ?? null);
    }

    /** @return ?array<string, mixed> */
    public function findCmsQuoteById(int $cmsQuoteId): ?array
    {
        $quotesTbl = AppTier::cms()->moduleTable('quotes');
        if ($cmsQuoteId <= 0 || !$this->tableExists($quotesTbl)) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `id`, `quote_number`, `subject`, `quote_stage`, `company_id`, `user_id`, `cart_id`, '
            . '`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, `items_json`, '
            . "`rfq_notes`, `special_access` FROM `{$quotesTbl}` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $cmsQuoteId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function syncCmsCustomerToWorkspace(int $cmsUserId): ?int
    {
        return (new SqlCmsCustomerIdentitySyncRepository($this))->syncCmsCustomerToWorkspace($cmsUserId);
    }

    /** @param array<string, mixed> $quoteRow */
    public function upsertWorkspaceQuoteFromCms(array $quoteRow, ?int $wsCompanyId, int $ownerId = 1): int
    {
        if (!$this->tableExists(AppTier::workspace()->moduleTable('quotes'))) {
            return 0;
        }
        $identitySync = new SqlCmsCustomerIdentitySyncRepository($this);
        $wsContactId = !empty($quoteRow['user_id'])
            ? $identitySync->resolveWorkspaceContactIdForCmsUser((int) $quoteRow['user_id'])
            : null;
        $catalogMaps = $identitySync->preloadWorkspaceCatalogIdsByCmsId();
        return SyncExecutionContext::runSuppressed(
            fn(): int => $this->persistWorkspaceQuoteFromCms(
                $quoteRow, $wsCompanyId, $wsContactId, $catalogMaps, $ownerId
            )
        );
    }

    /**
     * @param array<string, mixed>                                        $quoteRow
     * @param array{products: array<int, int>, services: array<int, int>} $catalogMaps
     */
    private function persistWorkspaceQuoteFromCms(
        array $quoteRow, ?int $wsCompanyId, ?int $wsContactId, array $catalogMaps, int $ownerId
    ): int {
        $wsQuotesTbl = AppTier::workspace()->moduleTable('quotes');
        $quoteNo = (string) $quoteRow['quote_number'];
        $cmsQuoteId = (int) ($quoteRow['id'] ?? 0);
        [$allowed, $existingId, $isWsOriginated] = CmsToWorkspaceCorrelationOwnershipGuard::resolveQuoteTarget(
            $this->pdo, $quoteRow, $quoteNo, $cmsQuoteId, $wsCompanyId, $this->identityMap
        );
        if (!$allowed) {
            error_log("[SqlCmsErpMirrorSyncRepository] Blocked CMS->Workspace quote retargeting (#{$cmsQuoteId}).");
            return 0;
        }
        $items = array_values(JsonArrayHelper::decode((string) ($quoteRow['items_json'] ?? '[]')));
        $desc = (string) json_encode(
            ['rfq_notes' => (string) ($quoteRow['rfq_notes'] ?? ''), 'items' => $items],
            JSON_UNESCAPED_UNICODE
        );
        if ($existingId > 0) {
            $setSql = $isWsOriginated ? '`quote_stage` = :stg' : '`quote_stage` = :stg, `description` = :dsc';
            $upd = [':stg' => (string) $quoteRow['quote_stage'], ':id' => $existingId]
                + ($isWsOriginated ? [] : [':dsc' => $desc]);
            $this->pdo->prepare("UPDATE `{$wsQuotesTbl}` SET {$setSql} WHERE `id` = :id AND `special_access` = 1")
                ->execute($upd);
            return $existingId;
        }
        $currencyCode = (string) ($quoteRow['currency'] ?? 'EUR');
        $hasCurId = SqlTableSchemaHelper::hasColumn($this->pdo, $wsQuotesTbl, 'currency_id');
        $optCol = $hasCurId ? '`currency_id`, ' : '';
        $optVal = $hasCurId ? ':cur_id, ' : '';
        $params = [
            ':subj' => (string) $quoteRow['subject'], ':qno' => $quoteNo,
            ':stg' => (string) $quoteRow['quote_stage'], ':cid' => $wsCompanyId, ':uid' => $wsContactId,
            ':vu' => $quoteRow['valid_until'] ?? null, ':cur' => $currencyCode,
            ':sub' => (float) ($quoteRow['subtotal'] ?? 0.0), ':tax' => (float) ($quoteRow['tax_total'] ?? 0.0),
            ':grand' => (float) ($quoteRow['grand_total'] ?? 0.0), ':dsc' => $desc,
            ':cby' => $ownerId, ':own' => $ownerId,
        ];
        if ($hasCurId) {
            $params[':cur_id'] = (new SqlCmsCustomerSyncHelper($this->pdo, null))
                ->resolveWorkspaceCurrencyId($currencyCode);
        }
        $this->pdo->prepare(
            "INSERT INTO `{$wsQuotesTbl}` (`subject`, `quote_number`, `quote_stage`, `category`, `company_id`, "
            . "`account_id`, {$optCol}`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, "
            . '`description`, `created_by`, `owner`, `special_access`) '
            . "VALUES (:subj, :qno, :stg, 'products', :cid, :uid, {$optVal}:vu, :cur, :sub, :tax, :grand, :dsc, "
            . ':cby, :own, 1)'
        )->execute($params);
        $wsId = (int) $this->pdo->lastInsertId();
        $this->linkCmsQuoteToWorkspace($cmsQuoteId, $wsId);
        $this->replaceWorkspaceQuoteLineItems($wsId, $items, $currencyCode, $ownerId, $catalogMaps);
        return $wsId;
    }

    /**
     * @param list<mixed>                                                 $items
     * @param array{products: array<int, int>, services: array<int, int>} $catalogMaps
     */
    private function replaceWorkspaceQuoteLineItems(
        int $wsQuoteId, array $items, string $currency, int $ownerId, array $catalogMaps
    ): void {
        $lineItemsTbl = AppTier::workspace()->moduleSubTable('quotes_line_items');
        if ($wsQuoteId <= 0 || $items === [] || !$this->tableExists($lineItemsTbl)) {
            return;
        }
        $startedTx = !$this->pdo->inTransaction();
        if ($startedTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare("DELETE FROM `{$lineItemsTbl}` WHERE `record_id` = :rid")
                ->execute([':rid' => $wsQuoteId]);
            $ins = $this->pdo->prepare(
                "INSERT INTO `{$lineItemsTbl}` (`record_id`, `item_id`, `item_type`, `item_name`, `currency`, "
                . '`exchange_rate`, `unit`, `quantity`, `unit_price`, `net_amount`, `discount_percent`, '
                . '`discount_amount`, `price_after_discount`, `tax_percent`, `tax_amount`, `gross_amount`, '
                . '`sort_order`, `created_by`, `owner`) VALUES (:rid, :iid, :tp, :nm, :cur, 1.00000000, :unit, '
                . ':qty, :un, :net, 0.00, 0.00000000, :pad, :txp, :txa, :gr, :srt, :cby, :own)'
            );
            foreach ($items as $idx => $it) {
                if (is_array($it)) {
                    $this->insertQuoteLineItemRow($ins, $wsQuoteId, $idx, $it, $currency, $ownerId, $catalogMaps);
                }
            }
            if ($startedTx) {
                $this->pdo->commit();
            }
        } catch (PDOException $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed>                                        $it
     * @param array{products: array<int, int>, services: array<int, int>} $catalogMaps
     */
    private function insertQuoteLineItemRow(
        PDOStatement $ins, int $wsQuoteId, int $idx, array $it, string $currency, int $ownerId, array $catalogMaps
    ): void {
        $qty = max(1, (int) ($it['quantity'] ?? 1));
        $uNet = round((float) ($it['unit_price_net'] ?? 0.0), 2);
        $uGross = round((float) ($it['unit_price_gross'] ?? 0.0), 2);
        $netAmt = round($uNet * $qty, 2);
        $grossAmt = round($uGross * $qty, 2);
        $isSrv = ($it['item_type'] ?? 'product') === 'service';
        $cmsItemId = (int) ($isSrv ? ($it['service_id'] ?? 0) : ($it['product_id'] ?? 0));
        $mapPool = $isSrv ? $catalogMaps['services'] : $catalogMaps['products'];
        $ins->execute([
            ':rid' => $wsQuoteId, ':iid' => $cmsItemId > 0 ? ($mapPool[$cmsItemId] ?? null) : null,
            ':tp' => $isSrv ? 'service' : 'product', ':nm' => (string) ($it['name'] ?? 'Item'),
            ':cur' => $currency, ':unit' => 'pcs', ':qty' => $qty, ':un' => $uNet,
            ':net' => $netAmt, ':pad' => $netAmt, ':txp' => (float) ($it['tax_rate'] ?? 0.0),
            ':txa' => round($grossAmt - $netAmt, 2), ':gr' => $grossAmt,
            ':srt' => ($idx + 1) * 10, ':cby' => $ownerId, ':own' => $ownerId,
        ]);
    }

    public function linkCmsQuoteToWorkspace(int $cmsQuoteId, int $wsQuoteId): void
    {
        if ($cmsQuoteId > 0 && $wsQuoteId > 0) {
            $this->identityMap->recordMapping(new SyncIdentityMapPayloadDto(
                self::DEFAULT_PROFILE_ID, 'cms', 'cms_quotes', $cmsQuoteId, 'workspace', 'quotes', $wsQuoteId
            ));
        }
    }

    /** @return ?array<string, mixed> */
    public function findCmsComplaintCommentWithParent(int $cmsCommentId): ?array
    {
        return $this->rmaComments->findCmsComplaintCommentWithParent($cmsCommentId);
    }

    public function persistTicketCommentAcrossTiers(
        int $cmsCommentId, int $wsTicketId, string $content, string $author
    ): int {
        return $this->rmaComments->persistTicketCommentAcrossTiers($cmsCommentId, $wsTicketId, $content, $author);
    }

    /** @return ?array<string, mixed> */
    public function findCmsAppointmentById(int $cmsAppointmentId): ?array
    {
        return $this->calendarRepo->findCmsAppointmentById($cmsAppointmentId);
    }

    public function hasWorkspaceCalendarConflict(string $uid, string $startStr, string $endStr): bool
    {
        return $this->calendarRepo->hasWorkspaceCalendarConflict($uid, $startStr, $endStr);
    }

    /** @param array<string, mixed> $appt @return array{status: string, event_id: ?int} */
    public function reserveWorkspaceCalendarEventAtomic(array $appt, ?int $wsCompanyId): array
    {
        return $this->calendarRepo->reserveWorkspaceCalendarEventAtomic($appt, $wsCompanyId);
    }

    /** @param array<string, mixed> $appt */
    public function upsertWorkspaceCalendarEvent(array $appt, ?int $wsCompanyId): int
    {
        return $this->calendarRepo->upsertWorkspaceCalendarEvent($appt, $wsCompanyId);
    }

    public function updateCmsAppointmentSyncState(int $cmsId, ?int $wsEventId, string $status): void
    {
        $this->calendarRepo->updateCmsAppointmentSyncState($cmsId, $wsEventId, $status);
    }

    public static function normalizeTaxId(string $raw): string
    {
        $alnum = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $raw));
        if (strlen($alnum) > 2 && ctype_alpha(substr($alnum, 0, 2)) && ctype_digit(substr($alnum, 2))) {
            return substr($alnum, 2);
        }
        return $alnum;
    }

    private static function normalizeKey(string $raw, string $mode): string
    {
        return match ($mode) {
            'tax'   => self::normalizeTaxId($raw),
            'lower' => strtolower(trim($raw)),
            default => trim($raw),
        };
    }
}
