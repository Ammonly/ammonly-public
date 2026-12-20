<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Sync\Application\Service\SyncExecutionContext;
use App\Core\Sync\Application\Service\VirtualTierUserProvisioner;
use App\Core\Tier\Domain\Model\AppTier;
use App\Shared\Utils\JsonArrayHelper;
use PDO;

/**
 * Projects shared CRM `#66 Quotes` (`is_shared = 1`) and their line items into Tier 4
 * `s_mod_quotes_records` with batch preloading, verified Shop company/cart linkage, and
 * unshare revocation (never auto-provisioning Shop users for unshared quotes).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlShopQuoteMirrorProjector
{
    public function __construct(
        private SqlShopErpMirrorSyncRepository $repo
    ) {
    }

    public function projectCrmQuotesToShop(int $limit = 100): int
    {
        if (
            !$this->repo->tableExists(AppTier::crm()->moduleTable('quotes'))
            || !$this->repo->tableExists(AppTier::shop()->moduleTable('quotes'))
        ) {
            return 0;
        }

        return SyncExecutionContext::runSuppressed(fn(): int => $this->executeQuoteProjectionBatch($limit));
    }

    private function executeQuoteProjectionBatch(int $limit): int
    {
        $shopCompaniesTable = AppTier::shop()->moduleTable('companies');
        $shopProductsTable = AppTier::shop()->moduleTable('products');
        $shopServicesTable = AppTier::shop()->moduleTable('services');
        $pool = $this->repo->getPool();
        $crmPdo = $pool->crm();
        $shopPdo = $pool->shop();
        $qCols = SqlTableSchemaHelper::getTableColumns($crmPdo, AppTier::crm()->moduleTable('quotes'));
        if (!isset($qCols['is_shared'])) {
            return 0;
        }

        [$existingByCrmId, $existingByNo] = $this->preloadExistingShopQuotes($shopPdo);
        $crmRows = $this->fetchCandidateCrmQuotes($crmPdo, $limit, array_keys($existingByCrmId));
        if ($crmRows === []) {
            return 0;
        }

        $maps = [
            'comp' => $this->preloadShopCatalogByCrmId($shopPdo, $shopCompaniesTable, 'crm_company_id'),
            'cart' => $this->preloadShopCatalogByCrmId($shopPdo, AppTier::shop()->moduleTable('cart'), 'crm_cart_id'),
            'prod' => $this->preloadShopCatalogByCrmId($shopPdo, $shopProductsTable, 'crm_product_id'),
            'srv'  => $this->preloadShopCatalogByCrmId($shopPdo, $shopServicesTable, 'crm_service_id'),
        ];
        $invByQuote = $this->preloadQuoteInventoryByQuoteId($crmPdo, array_column($crmRows, 'id'));
        $contactsById = $this->preloadCrmContactsById($crmPdo, $crmRows);
        $provisioner = new VirtualTierUserProvisioner($shopPdo);

        $synced = 0;
        foreach ($crmRows as $r) {
            $crmId = (int) $r['id'];
            $qno = (string) $r['quote_number'];
            $existingId = $existingByCrmId[$crmId] ?? ($existingByNo[$qno] ?? 0);
            $projectedId = $this->upsertSingleQuoteMirror(
                $shopPdo,
                $r,
                $existingId,
                $maps,
                $invByQuote[$crmId] ?? [],
                $contactsById,
                $provisioner
            );
            if ($projectedId !== null) {
                $existingByCrmId[$crmId] = $projectedId;
                $existingByNo[$qno] = $projectedId;
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * @param list<int> $existingCrmQuoteIds
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateCrmQuotes(PDO $crmPdo, int $limit, array $existingCrmQuoteIds): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $where = '(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)';
        if ($existingCrmQuoteIds !== []) {
            $idsSql = implode(',', array_map('intval', array_slice($existingCrmQuoteIds, 0, 500)));
            $where = "({$where} OR `id` IN ({$idsSql}))";
        }
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `quote_number`, `subject`, `quote_stage`, `company_id`, `account_id`, `cart_id`, '
            . '`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, `description`, '
            . "`is_shared`, `special_access` FROM `{$crmPrefix}mod_quotes_records` WHERE {$where} "
            . 'ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed>               $r
     * @param array<string, array<int, int>>     $maps
     * @param list<array<string, mixed>>         $invRows
     * @param array<int, array<string, mixed>>   $contactsById
     */
    private function upsertSingleQuoteMirror(
        PDO $shopPdo,
        array $r,
        int $existingId,
        array $maps,
        array $invRows,
        array $contactsById,
        VirtualTierUserProvisioner $provisioner
    ): ?int {
        $crmId = (int) $r['id'];
        $crmAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $crmAccess === 1;
        $crmCompId = !empty($r['company_id']) ? (int) $r['company_id'] : null;
        $shopCompId = $crmCompId !== null ? ($maps['comp'][$crmCompId] ?? null) : null;
        $crmCartId = !empty($r['cart_id']) ? (int) $r['cart_id'] : null;
        $hasVerifiedLink = $shopCompId !== null || ($crmCartId !== null && isset($maps['cart'][$crmCartId]));

        if ($existingId <= 0 && (!$isActiveShared || !$hasVerifiedLink)) {
            return null;
        }

        $targetAccess = $this->resolveTargetAccess($isActiveShared, $crmAccess);
        $contactRow = !empty($r['account_id']) ? ($contactsById[(int) $r['account_id']] ?? null) : null;
        $shopUserId = $isActiveShared
            ? $this->resolveShopUserForCrmQuoteContact($provisioner, $contactRow, $shopCompId)
            : null;
        $itemsJson = $this->resolveQuoteItemsJson(
            (string) ($r['description'] ?? ''),
            $invRows,
            $maps['prod'],
            $maps['srv']
        );
        $params = [
            ':cid' => $crmId, ':qno' => (string) $r['quote_number'], ':sbj' => (string) $r['subject'],
            ':stg' => (string) $r['quote_stage'], ':scmp' => $shopCompId, ':ccmp' => $crmCompId,
            ':uid' => $shopUserId, ':vu' => $r['valid_until'] ?? null,
            ':cur' => (string) ($r['currency'] ?? 'EUR'), ':sub' => (float) $r['subtotal'],
            ':tax' => (float) $r['tax_total'], ':grd' => (float) $r['grand_total'],
            ':itms' => $itemsJson, ':sa' => $targetAccess,
        ];

        return $this->persistQuoteMirror($shopPdo, $existingId, $params);
    }

    /** @param array<string, mixed> $params */
    private function persistQuoteMirror(PDO $shopPdo, int $existingId, array $params): int
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($existingId > 0) {
            $shopPdo->prepare(
                "UPDATE `{$shopPrefix}mod_quotes_records` SET `crm_quote_id` = :cid, `quote_number` = :qno, `subject` "
                    . '= :sbj, `quote_stage` = CASE WHEN `order_id` IS NOT NULL THEN \'ordered\' ELSE :stg END, '
                . '`company_id` = COALESCE(:scmp, `company_id`), `crm_company_id` = :ccmp, '
                . '`user_id` = COALESCE(:uid, `user_id`), `valid_until` = :vu, `currency` = :cur, `subtotal` = :sub, '
                . '`tax_total` = :tax, `grand_total` = :grd, `items_json` = :itms, `special_access` = :sa '
                . 'WHERE `id` = :eid'
            )->execute($params + [':eid' => $existingId]);
            return $existingId;
        }
        $shopPdo->prepare(
            "INSERT INTO `{$shopPrefix}mod_quotes_records` (`crm_quote_id`, `quote_number`, `subject`, `quote_stage`, "
            . '`company_id`, `crm_company_id`, `user_id`, `valid_until`, `currency`, `subtotal`, `tax_total`, '
            . '`grand_total`, `items_json`, `special_access`) VALUES (:cid, :qno, :sbj, :stg, :scmp, :ccmp, :uid, '
            . ':vu, :cur, :sub, :tax, :grd, :itms, :sa)'
        )->execute($params);

        return (int) $shopPdo->lastInsertId();
    }

    private function resolveTargetAccess(bool $isActiveShared, int $crmAccess): int
    {
        if ($isActiveShared) {
            return 1;
        }

        return $crmAccess !== 1 ? $crmAccess : 0;
    }

    /**
     * @param list<array<string, mixed>> $invRows
     * @param array<int, int>            $prodMap
     * @param array<int, int>            $srvMap
     */
    private function resolveQuoteItemsJson(
        string $description,
        array $invRows,
        array $prodMap,
        array $srvMap
    ): string {
        $meta = JsonArrayHelper::decode($description);
        $fallbackItems = is_array($meta['items'] ?? null) ? $meta['items'] : [];
        if ($invRows === []) {
            return (string) json_encode($fallbackItems, JSON_UNESCAPED_UNICODE);
        }
        $out = [];
        foreach ($invRows as $idx => $inv) {
            $prev = is_array($fallbackItems[$idx] ?? null) ? $fallbackItems[$idx] : [];
            $out[] = $this->mapQuoteInventoryRow($inv, $prev, $prodMap, $srvMap);
        }

        return (string) json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $inv
     * @param array<string, mixed> $prev
     * @param array<int, int>      $prodMap
     * @param array<int, int>      $srvMap
     * @return array<string, mixed>
     */
    private function mapQuoteInventoryRow(array $inv, array $prev, array $prodMap, array $srvMap): array
    {
        $qty = max(1, (int) round((float) ($inv['quantity'] ?? 1)));
        $net = round((float) ($inv['unit_price'] ?? 0.0), 2);
        $taxRate = (float) ($inv['tax_percent'] ?? 0.0);
        $gross = (float) ($inv['gross_amount'] ?? 0) > 0
            ? round(((float) $inv['gross_amount']) / $qty, 2)
            : round($net * (1.0 + ($taxRate / 100.0)), 2);
        $crmItemId = !empty($inv['item_id']) ? (int) $inv['item_id'] : null;
        $type = (string) ($inv['item_type'] ?? ($prev['item_type'] ?? 'product'));
        $isSrv = $type === 'service';
        $catalogMap = $isSrv ? $srvMap : $prodMap;
        $mappedId = $crmItemId !== null ? ($catalogMap[$crmItemId] ?? null) : null;

        return [
            'item_type' => $type, 'product_id' => !$isSrv ? ($prev['product_id'] ?? $mappedId) : null,
            'variant_id' => $prev['variant_id'] ?? null,
            'service_id' => $isSrv ? ($prev['service_id'] ?? $mappedId) : null,
            'name' => (string) ($inv['item_name'] ?? ($prev['name'] ?? 'Item')), 'sku' => $prev['sku'] ?? null,
            'quantity' => $qty, 'unit_price_net' => $net, 'unit_price_gross' => $gross, 'tax_rate' => $taxRate,
        ];
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingShopQuotes(PDO $shopPdo): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        $byCrmId = [];
        $byNo = [];
        $stmt = $shopPdo->query("SELECT `id`, `crm_quote_id`, `quote_number` FROM `{$shopPrefix}mod_quotes_records`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $sid = (int) $row['id'];
            if (!empty($row['crm_quote_id'])) {
                $byCrmId[(int) $row['crm_quote_id']] = $sid;
            }
            $qno = trim((string) ($row['quote_number'] ?? ''));
            if ($qno !== '') {
                $byNo[$qno] = $sid;
            }
        }

        return [$byCrmId, $byNo];
    }

    /**
     * @param list<int|string> $crmQuoteIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function preloadQuoteInventoryByQuoteId(PDO $crmPdo, array $crmQuoteIds): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        $ids = array_values(array_unique(array_filter(array_map('intval', $crmQuoteIds))));
        if ($ids === [] || !$this->repo->tableExists(AppTier::crm()->prefix() . 'mod_quotes_inventory')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $crmPdo->prepare(
            'SELECT `record_id`, `item_id`, `item_type`, `item_name`, `quantity`, `unit_price`, '
            . "`tax_percent`, `gross_amount` FROM `{$crmPrefix}mod_quotes_inventory` WHERE `record_id` IN ({$ph}) "
            . 'ORDER BY `sort_order` ASC, `id` ASC'
        );
        $stmt->execute($ids);
        $grouped = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grouped[(int) $row['record_id']][] = $row;
        }

        return $grouped;
    }

    /**
     * @param list<array<string, mixed>> $crmRows
     * @return array<int, array<string, mixed>>
     */
    private function preloadCrmContactsById(PDO $crmPdo, array $crmRows): array
    {
        $crmPrefix = AppTier::crm()->prefix();
        if (!$this->repo->tableExists(AppTier::crm()->moduleTable('contacts'))) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(
            static fn(array $r): int => !empty($r['account_id']) ? (int) $r['account_id'] : 0,
            $crmRows
        ))));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $crmPdo->prepare(
            'SELECT `id`, `first_name`, `last_name`, `email`, `phone` '
            . "FROM `{$crmPrefix}mod_contacts_records` WHERE `id` IN ({$ph})"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    /** @return array<int, int> */
    private function preloadShopCatalogByCrmId(PDO $shopPdo, string $table, string $crmCol): array
    {
        if (!$this->repo->tableExists($table)) {
            return [];
        }
        $cols = SqlTableSchemaHelper::getTableColumns($shopPdo, $table);
        if (!isset($cols[$crmCol])) {
            return [];
        }
        $map = [];
        $stmt = $shopPdo->query("SELECT `id`, `{$crmCol}` FROM `{$table}` WHERE `{$crmCol}` IS NOT NULL");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $r) {
            $map[(int) $r[$crmCol]] = (int) $r['id'];
        }

        return $map;
    }

    /** @param array<string, mixed>|null $contact */
    private function resolveShopUserForCrmQuoteContact(
        VirtualTierUserProvisioner $provisioner,
        ?array $contact,
        ?int $shopCompanyId
    ): ?int {
        if ($contact === null || empty($contact['email'])) {
            return null;
        }

        return $provisioner->resolveOrCreateVirtualUser(
            AppTier::from('shop'),
            (string) $contact['email'],
            [
                'first_name' => isset($contact['first_name']) ? (string) $contact['first_name'] : null,
                'last_name'  => isset($contact['last_name']) ? (string) $contact['last_name'] : null,
                'phone'      => isset($contact['phone']) ? (string) $contact['phone'] : null,
                'company_id' => $shopCompanyId,
            ]
        );
    }
}
