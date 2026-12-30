<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Tier\Policy\TierVisibilityAccessPolicy;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Core\Commerce\Cart\Application\Service\CmsItemPricingCascadeService;
use App\Core\Commerce\Cart\Domain\Model\CartItem;
use App\Core\Commerce\Checkout\Domain\Exception\CmsCheckoutException;
use App\Core\Commerce\Tax\Infrastructure\Repository\SqlTierTaxRateRepository;
use App\Modules\Panel\Finance\Taxes\Domain\ValueObject\TaxRateClass;
use DateTimeImmutable;
use PDO;
use PDOException;

/**
 * SQL-backed live catalog refresher re-verifying product/service availability, sale windows,
 * category `view_access`, variant overrides, and volume/contract pricing cascade on `s_*` tables.
 *
 * @package App\Core\Commerce\Checkout\Infrastructure\Repository
 */
final readonly class SqlLiveCartCatalogRefresher
{
    private TierVisibilityAccessPolicy $accessPolicy;

    public function __construct(
        ?TierVisibilityAccessPolicy $accessPolicy = null
    ) {
        $this->accessPolicy = $accessPolicy ?? new TierVisibilityAccessPolicy();
    }

    /** @param array<string, mixed> $visitorCtx */
    public function refreshItem(
        CartItem $item,
        PDO $pdo,
        array $visitorCtx,
        CmsItemPricingCascadeService $cascade
    ): void {
        $target = $this->resolveCatalogTarget($item);
        if ($target === null) {
            return;
        }
        try {
            $row = $this->fetchAndValidateCatalogRow(
                $pdo,
                $target['table'],
                $target['id'],
                $target['label'],
                $item->itemName,
                $visitorCtx
            );
            if ($row !== null) {
                $this->applySqlCatalogRowToItem($item, $pdo, $row, $target, $visitorCtx, $cascade);
            }
        } catch (PDOException $e) {
            if (!$this->isIgnorableSchemaException($e)) {
                throw $e;
            }
        }
    }

    /** @return ?array{is_product: bool, table: string, id: int, label: string} */
    private function resolveCatalogTarget(CartItem $item): ?array
    {
        if ($item->itemType === 'product' && $item->productId !== null) {
            return [
                'is_product' => true,
                'table'      => ActiveTierContext::tier()->moduleTable('products'),
                'id'         => $item->productId,
                'label'      => 'Product',
            ];
        }
        if ($item->itemType === 'service' && $item->serviceId !== null) {
            return [
                'is_product' => false,
                'table'      => ActiveTierContext::tier()->moduleTable('services'),
                'id'         => $item->serviceId,
                'label'      => 'Service',
            ];
        }

        return null;
    }

    /**
     * @param array<string, mixed>                                          $row
     * @param array{is_product: bool, table: string, id: int, label: string} $target
     * @param array<string, mixed>                                          $visitorCtx
     */
    private function applySqlCatalogRowToItem(
        CartItem $item,
        PDO $pdo,
        array $row,
        array $target,
        array $visitorCtx,
        CmsItemPricingCascadeService $cascade
    ): void {
        $taxRate = (float) ($row['tax_rate'] ?? $item->taxRate);
        [$gross, $net] = [(float) $row['sales_price_gross'], (float) $row['sales_price_net']];
        if ($gross <= 0.0 && $net > 0.0) {
            $gross = round($net * (1.0 + (max(0.0, $taxRate) / 100.0)), 2);
        } elseif ($net <= 0.0 && $gross > 0.0) {
            $net = $taxRate > 0.0 ? round($gross / (1.0 + ($taxRate / 100.0)), 2) : round($gross, 2);
        }
        if ($target['is_product'] && $item->variantId !== null) {
            [$gross, $net] = $this->resolveVariantPrice($pdo, $item, $target['id'], $gross, $net, $taxRate);
        }
        if ($target['is_product']) {
            $parcelSize = strtolower(trim((string) ($row['parcel_size'] ?? '')));
            $item->isDigitalOrCustom = !empty($row['is_digital_or_custom']) || $parcelSize === 'electronic';
            $catId = isset($row['category_id']) ? (int) $row['category_id'] : null;
            $uid = is_int($visitorCtx['user_id'] ?? null) ? $visitorCtx['user_id'] : null;
            [$gross, $net] = $cascade->resolveProductUnitPrices(
                $target['id'],
                $catId,
                $item->quantity,
                [
                    'gross'        => $gross,
                    'net'          => $net,
                    'tax_rate'     => $taxRate,
                    'locked_gross' => $item->unitPriceGross,
                    'locked_net'   => $item->unitPriceNet,
                ],
                $uid,
                $item->attributesSnapshot
            );
        } elseif ((string) ($item->attributesSnapshot['price_locked'] ?? '') === '1') {
            return;
        }
        $this->stampCatalogTaxMetadata($item, $pdo, $row);
        $item->unitPriceGross = $gross;
        $item->unitPriceNet = $net;
        $item->taxRate = $taxRate;
        $item->recalculate();
    }

    /** @param array<string, mixed> $row */
    private function stampCatalogTaxMetadata(CartItem $item, PDO $pdo, array $row): void
    {
        $item->attributesSnapshot['tax_calc_mode'] = (new SqlTierTaxRateRepository($pdo))
            ->resolveDefaultCalculationMode()
            ->value;
        if (array_key_exists('tax_class', $row)) {
            $item->attributesSnapshot['tax_class'] = TaxRateClass::normalize(
                $row['tax_class'] !== null ? (string) $row['tax_class'] : null
            )->value;
        }
    }

    /**
     * @param array<string, mixed> $visitorCtx
     * @return array<string, mixed>|null
     */
    private function fetchAndValidateCatalogRow(
        PDO $pdo,
        string $table,
        int $entityId,
        string $label,
        string $itemName,
        array $visitorCtx
    ): ?array {
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if ($cols !== [] && (!isset($cols['sales_price_gross']) || !isset($cols['is_for_sale']))) {
            return null;
        }
        $select = '`sales_price_gross`, `sales_price_net`, `tax_rate`, `is_for_sale`, `special_access`'
            . $this->appendOptionalColumns($cols, [
                'category_id', 'sale_start_date', 'sale_end_date', 'tax_class', 'is_digital_or_custom', 'parcel_size',
            ]);
        $stmt = $pdo->prepare("SELECT {$select} FROM `{$table}` WHERE `id` = :eid LIMIT 1");
        $stmt->execute([':eid' => $entityId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $catId = is_array($row) && isset($row['category_id']) ? (int) $row['category_id'] : null;
        if (
            !is_array($row)
            || empty($row['is_for_sale'])
            || (int) ($row['special_access'] ?? 0) !== 1
            || !$this->isWithinSaleWindow($row)
            || !$this->isCategoryAccessible($catId, $pdo, $visitorCtx)
        ) {
            throw new CmsCheckoutException($label . ' is no longer available: ' . $itemName);
        }

        return $row;
    }

    /** @return array{0: float, 1: float} */
    private function resolveVariantPrice(
        PDO $pdo,
        CartItem $item,
        int $entityId,
        float $gross,
        float $net,
        float $taxRate
    ): array {
        $shopPrefix = ActiveTierContext::prefix();
        $sql = 'SELECT `price_override_gross`, `price_override_net`, `special_access` '
            . "FROM `{$shopPrefix}mod_product_variants_records` WHERE `id` = :vid AND `product_id` = :pid LIMIT 1";
        $vStmt = $pdo->prepare($sql);
        $vStmt->execute([':vid' => $item->variantId, ':pid' => $entityId]);
        $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($vRow) || ((int) ($vRow['special_access'] ?? 0)) !== 1) {
            throw new CmsCheckoutException('Selected product variant is unavailable: ' . $item->itemName);
        }
        if ($vRow['price_override_gross'] === null) {
            return [$gross, $net];
        }
        $overrideGross = (float) $vRow['price_override_gross'];
        $overrideNet = $vRow['price_override_net'] !== null
            ? (float) $vRow['price_override_net']
            : round($overrideGross / (1.0 + ($taxRate / 100.0)), 2);

        return [$overrideGross, $overrideNet];
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string>         $optional
     */
    private function appendOptionalColumns(array $cols, array $optional): string
    {
        $present = array_filter($optional, static fn(string $c): bool => $cols === [] || isset($cols[$c]));

        return $present !== [] ? ', `' . implode('`, `', $present) . '`' : '';
    }

    private function isIgnorableSchemaException(PDOException $e): bool
    {
        $msg = $e->getMessage();

        return str_contains($msg, 'no such table')
            || str_contains($msg, 'no such column')
            || in_array((string) $e->getCode(), ['42S02', '42S22'], true);
    }

    /** @param array<string, mixed> $row */
    private function isWithinSaleWindow(array $row): bool
    {
        $today = (new DateTimeImmutable())->format('Y-m-d');
        $start = !empty($row['sale_start_date']) ? substr((string) $row['sale_start_date'], 0, 10) : null;
        $end = !empty($row['sale_end_date']) ? substr((string) $row['sale_end_date'], 0, 10) : null;

        return ($start === null || $start <= $today) && ($end === null || $end >= $today);
    }

    /** @param array<string, mixed> $visitorCtx */
    private function isCategoryAccessible(?int $categoryId, PDO $pdo, array $visitorCtx): bool
    {
        if ($categoryId === null || $categoryId <= 0) {
            return true;
        }
        $map = $this->loadCategoryMap($pdo);
        if ($map === null) {
            return true;
        }
        $accessible = isset($map[$categoryId]);
        $cursorId = $accessible ? $categoryId : null;
        $visited = [];
        while ($cursorId !== null && $cursorId > 0 && !isset($visited[$cursorId])) {
            $visited[$cursorId] = true;
            $cat = $map[$cursorId] ?? null;
            if (
                $cat === null
                || (int) ($cat['special_access'] ?? 0) !== 1
                || !$this->accessPolicy->canAccess((string) ($cat['view_access'] ?? 'guest'), $visitorCtx, $cat)
            ) {
                $accessible = false;
                break;
            }
            $cursorId = isset($cat['parent_id']) ? (int) $cat['parent_id'] : null;
        }

        return $accessible;
    }

    /** @return array<int, array<string, mixed>>|null */
    private function loadCategoryMap(PDO $pdo): ?array
    {
        $shopPrefix = ActiveTierContext::prefix();
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, ActiveTierContext::tier()->moduleTable('categories'));
        if ($cols !== [] && !isset($cols['view_access'])) {
            return null;
        }
        $catTable = ActiveTierContext::tier()->moduleTable('categories');
        $quotedCat = SqlIdentifierValidator::quote($catTable);
        $coSelect = (new \App\Core\Engine\Application\Persistence\CoOwnerSnapshotColumn())
            ->selectOrNull($pdo, $catTable, $quotedCat);
        $select = '`id`, `parent_id`, `view_access`, `special_access`'
            . $this->appendOptionalColumns($cols, ['owner']) . ', ' . $coSelect;
        $stmt = $pdo->query("SELECT {$select} FROM {$quotedCat}");
        if ($stmt === false) {
            return null;
        }
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(int) $r['id']] = $r;
        }

        return $map;
    }
}
