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
 * Projects shared Workspace `#66 Quotes` (`is_shared = 1`) and their line items into CMS
 * `mod_quotes_records` with batch preloading, verified CMS company/cart linkage, and
 * unshare revocation (never auto-provisioning CMS users for unshared quotes).
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final readonly class SqlCmsQuoteMirrorProjector
{
    public function __construct(
        private SqlCmsErpMirrorSyncRepository $repo
    ) {
    }

    public function projectWorkspaceQuotesToCms(int $limit = 100): int
    {
        if (
            !$this->repo->tableExists(AppTier::workspace()->moduleTable('quotes'))
            || !$this->repo->tableExists(AppTier::cms()->moduleTable('quotes'))
        ) {
            return 0;
        }

        return SyncExecutionContext::runSuppressed(fn(): int => $this->executeQuoteProjectionBatch($limit));
    }

    private function executeQuoteProjectionBatch(int $limit): int
    {
        $wsQuotesTbl = AppTier::workspace()->moduleTable('quotes');
        $cmsQuotesTbl = AppTier::cms()->moduleTable('quotes');
        $pdo = $this->repo->getPdo();
        $qCols = SqlTableSchemaHelper::getTableColumns($pdo, $wsQuotesTbl);
        if (!isset($qCols['is_shared'])) {
            return 0;
        }

        [$existingByWsId, $existingByNo] = $this->preloadExistingCmsQuotes($pdo, $cmsQuotesTbl);
        $wsRows = $this->fetchCandidateWorkspaceQuotes(
            $pdo, $wsQuotesTbl, $limit, array_keys($existingByWsId), array_keys($existingByNo)
        );
        if ($wsRows === []) {
            return 0;
        }

        $maps = [
            'comp' => $this->repo->preloadCompanyIdMap(),
            'cart' => $this->repo->preloadIdentityMapPairs('carts', 'cms_carts'),
            'prod' => $this->repo->preloadCatalogIdMap('products'),
            'srv'  => $this->repo->preloadCatalogIdMap('services'),
        ];
        $invByQuote = $this->preloadQuoteLineItemsByQuoteId($pdo, array_column($wsRows, 'id'));
        $contactsById = $this->preloadWorkspaceContactsById($pdo, $wsRows);
        $provisioner = new VirtualTierUserProvisioner($pdo);

        $synced = 0;
        foreach ($wsRows as $r) {
            $wsId = (int) $r['id'];
            $qno = (string) $r['quote_number'];
            $existingId = $existingByWsId[$wsId] ?? ($existingByNo[$qno] ?? 0);
            $projectedId = $this->upsertSingleQuoteMirror(
                $pdo,
                $r,
                $existingId,
                $maps,
                $invByQuote[$wsId] ?? [],
                $contactsById,
                $provisioner
            );
            if ($projectedId !== null) {
                $this->repo->recordIdentityMapping('quotes', $wsId, 'cms_quotes', $projectedId);
                $existingByWsId[$wsId] = $projectedId;
                $existingByNo[$qno] = $projectedId;
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * @param list<int>    $existingWsQuoteIds
     * @param list<string> $existingQuoteNos
     * @return list<array<string, mixed>>
     */
    private function fetchCandidateWorkspaceQuotes(
        PDO $wsPdo, string $wsQuotesTbl, int $limit, array $existingWsQuoteIds, array $existingQuoteNos
    ): array {
        $clauses = ['(`is_shared` = 1 AND COALESCE(`special_access`, 1) = 1)'];
        $params = [];
        if ($existingWsQuoteIds !== []) {
            $idsSql = implode(',', array_map('intval', array_slice($existingWsQuoteIds, 0, 500)));
            $clauses[] = "`id` IN ({$idsSql})";
        }
        foreach (array_slice($existingQuoteNos, 0, 300) as $idx => $no) {
            $ph = ':q' . $idx;
            $clauses[] = "`quote_number` = {$ph}";
            $params[$ph] = $no;
        }
        $where = '(' . implode(' OR ', $clauses) . ')';
        $stmt = $wsPdo->prepare(
            'SELECT `id`, `quote_number`, `subject`, `quote_stage`, `company_id`, `account_id`, `cart_id`, '
            . '`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, `description`, '
            . "`is_shared`, `special_access` FROM `{$wsQuotesTbl}` WHERE {$where} "
            . 'ORDER BY `updated_at` DESC, `id` DESC LIMIT :lim'
        );
        foreach ($params as $ph => $val) {
            $stmt->bindValue($ph, $val);
        }
        $stmt->bindValue(':lim', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed>             $r
     * @param array<string, array<int, int>>   $maps
     * @param list<array<string, mixed>>       $invRows
     * @param array<int, array<string, mixed>> $contactsById
     */
    private function upsertSingleQuoteMirror(
        PDO $cmsPdo,
        array $r,
        int $existingId,
        array $maps,
        array $invRows,
        array $contactsById,
        VirtualTierUserProvisioner $provisioner
    ): ?int {
        $wsAccess = (int) ($r['special_access'] ?? 1);
        $isActiveShared = (int) ($r['is_shared'] ?? 0) === 1 && $wsAccess === 1;
        $wsCompId = !empty($r['company_id']) ? (int) $r['company_id'] : null;
        $cmsCompId = $wsCompId !== null ? ($maps['comp'][$wsCompId] ?? null) : null;
        $wsCartId = !empty($r['cart_id']) ? (int) $r['cart_id'] : null;
        $hasVerifiedLink = $cmsCompId !== null || ($wsCartId !== null && isset($maps['cart'][$wsCartId]));

        if ($existingId <= 0 && (!$isActiveShared || !$hasVerifiedLink)) {
            return null;
        }

        $targetAccess = $this->resolveTargetAccess($isActiveShared, $wsAccess);
        $contactRow = !empty($r['account_id']) ? ($contactsById[(int) $r['account_id']] ?? null) : null;
        $cmsUserId = $isActiveShared
            ? $this->resolveCmsUserForWorkspaceQuoteContact($provisioner, $contactRow, $cmsCompId)
            : null;
        $itemsJson = $this->resolveQuoteItemsJson(
            (string) ($r['description'] ?? ''), $invRows, $maps['prod'], $maps['srv']
        );
        $params = [
            ':qno' => (string) $r['quote_number'], ':sbj' => (string) $r['subject'],
            ':stg' => (string) $r['quote_stage'], ':scmp' => $cmsCompId,
            ':uid' => $cmsUserId, ':vu' => $r['valid_until'] ?? null,
            ':cur' => (string) ($r['currency'] ?? 'EUR'), ':sub' => (float) $r['subtotal'],
            ':tax' => (float) $r['tax_total'], ':grd' => (float) $r['grand_total'],
            ':itms' => $itemsJson, ':sa' => $targetAccess,
        ];

        return $this->persistQuoteMirror($cmsPdo, $existingId, $params);
    }

    /** @param array<string, mixed> $params */
    private function persistQuoteMirror(PDO $cmsPdo, int $existingId, array $params): int
    {
        $cmsQuotesTbl = AppTier::cms()->moduleTable('quotes');
        if ($existingId > 0) {
            $cmsPdo->prepare(
                "UPDATE `{$cmsQuotesTbl}` SET `quote_number` = :qno, `subject` = :sbj, "
                . "`quote_stage` = CASE WHEN `order_id` IS NOT NULL THEN 'ordered' ELSE :stg END, "
                . '`company_id` = COALESCE(:scmp, `company_id`), `user_id` = COALESCE(:uid, `user_id`), '
                . '`valid_until` = :vu, `currency` = :cur, `subtotal` = :sub, `tax_total` = :tax, '
                . '`grand_total` = :grd, `items_json` = :itms, `special_access` = :sa WHERE `id` = :eid'
            )->execute($params + [':eid' => $existingId]);

            return $existingId;
        }
        $cmsPdo->prepare(
            "INSERT INTO `{$cmsQuotesTbl}` (`quote_number`, `subject`, `quote_stage`, `company_id`, `user_id`, "
            . '`valid_until`, `currency`, `subtotal`, `tax_total`, `grand_total`, `items_json`, `special_access`) '
            . 'VALUES (:qno, :sbj, :stg, :scmp, :uid, :vu, :cur, :sub, :tax, :grd, :itms, :sa)'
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
     * @param list<array<string, mixed>> $invRows
     * @param array<int, int>            $prodMap
     * @param array<int, int>            $srvMap
     */
    private function resolveQuoteItemsJson(
        string $description, array $invRows, array $prodMap, array $srvMap
    ): string {
        $meta = JsonArrayHelper::decode($description);
        $fallbackItems = is_array($meta['items'] ?? null) ? $meta['items'] : [];
        if ($invRows === []) {
            return (string) json_encode($fallbackItems, JSON_UNESCAPED_UNICODE);
        }
        $out = [];
        foreach ($invRows as $idx => $inv) {
            $prev = is_array($fallbackItems[$idx] ?? null) ? $fallbackItems[$idx] : [];
            $out[] = $this->mapQuoteLineItemRow($inv, $prev, $prodMap, $srvMap);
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
    private function mapQuoteLineItemRow(array $inv, array $prev, array $prodMap, array $srvMap): array
    {
        $qty = max(1, (int) round((float) ($inv['quantity'] ?? 1)));
        $net = round((float) ($inv['unit_price'] ?? 0.0), 2);
        $taxRate = (float) ($inv['tax_percent'] ?? 0.0);
        $gross = (float) ($inv['gross_amount'] ?? 0) > 0
            ? round(((float) $inv['gross_amount']) / $qty, 2)
            : round($net * (1.0 + ($taxRate / 100.0)), 2);
        $wsItemId = !empty($inv['item_id']) ? (int) $inv['item_id'] : null;
        $type = (string) ($inv['item_type'] ?? ($prev['item_type'] ?? 'product'));
        $isSrv = $type === 'service';
        $catalogMap = $isSrv ? $srvMap : $prodMap;
        $mappedId = $wsItemId !== null ? ($catalogMap[$wsItemId] ?? null) : null;

        return [
            'item_type' => $type, 'product_id' => !$isSrv ? ($prev['product_id'] ?? $mappedId) : null,
            'variant_id' => $prev['variant_id'] ?? null,
            'service_id' => $isSrv ? ($prev['service_id'] ?? $mappedId) : null,
            'name' => (string) ($inv['item_name'] ?? ($prev['name'] ?? 'Item')), 'sku' => $prev['sku'] ?? null,
            'quantity' => $qty, 'unit_price_net' => $net, 'unit_price_gross' => $gross, 'tax_rate' => $taxRate,
        ];
    }

    /** @return array{0: array<int, int>, 1: array<string, int>} */
    private function preloadExistingCmsQuotes(PDO $cmsPdo, string $cmsQuotesTbl): array
    {
        $byWsId = $this->repo->preloadIdentityMapPairs('quotes', 'cms_quotes');
        $byNo = [];
        $stmt = $cmsPdo->query("SELECT `id`, `quote_number` FROM `{$cmsQuotesTbl}`");
        foreach ($stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [] as $row) {
            $qno = trim((string) ($row['quote_number'] ?? ''));
            if ($qno !== '') {
                $byNo[$qno] = (int) $row['id'];
            }
        }

        return [$byWsId, $byNo];
    }

    /**
     * @param list<int|string> $wsQuoteIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function preloadQuoteLineItemsByQuoteId(PDO $wsPdo, array $wsQuoteIds): array
    {
        $lineItemsTbl = AppTier::workspace()->moduleSubTable('quotes_line_items');
        $ids = array_values(array_unique(array_filter(array_map('intval', $wsQuoteIds))));
        if ($ids === [] || !$this->repo->tableExists($lineItemsTbl)) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $wsPdo->prepare(
            'SELECT `record_id`, `item_id`, `item_type`, `item_name`, `quantity`, `unit_price`, '
            . "`tax_percent`, `gross_amount` FROM `{$lineItemsTbl}` WHERE `record_id` IN ({$ph}) "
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
     * @param list<array<string, mixed>> $wsRows
     * @return array<int, array<string, mixed>>
     */
    private function preloadWorkspaceContactsById(PDO $wsPdo, array $wsRows): array
    {
        $contactsTbl = AppTier::workspace()->moduleTable('contacts');
        if (!$this->repo->tableExists($contactsTbl)) {
            return [];
        }
        $ids = array_values(array_unique(array_filter(array_map(
            static fn(array $r): int => !empty($r['account_id']) ? (int) $r['account_id'] : 0,
            $wsRows
        ))));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $wsPdo->prepare(
            "SELECT `id`, `first_name`, `last_name`, `email`, `phone` FROM `{$contactsTbl}` WHERE `id` IN ({$ph})"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['id']] = $row;
        }

        return $map;
    }

    /** @param array<string, mixed>|null $contact */
    private function resolveCmsUserForWorkspaceQuoteContact(
        VirtualTierUserProvisioner $provisioner,
        ?array $contact,
        ?int $cmsCompanyId
    ): ?int {
        if ($contact === null || empty($contact['email'])) {
            return null;
        }

        return $provisioner->resolveOrCreateVirtualUser(
            AppTier::from('cms'),
            (string) $contact['email'],
            [
                'first_name' => isset($contact['first_name']) ? (string) $contact['first_name'] : null,
                'last_name'  => isset($contact['last_name']) ? (string) $contact['last_name'] : null,
                'phone'      => isset($contact['phone']) ? (string) $contact['phone'] : null,
                'company_id' => $cmsCompanyId,
            ]
        );
    }
}
