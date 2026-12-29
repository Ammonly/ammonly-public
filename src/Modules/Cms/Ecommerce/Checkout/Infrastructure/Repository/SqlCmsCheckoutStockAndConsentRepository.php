<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\CartItem;
use App\Modules\Cms\Ecommerce\Checkout\Domain\Exception\CmsCheckoutException;
use InvalidArgumentException;
use PDO;

/**
 * PDO repository checking digital/custom Art. 38 consent requirements and atomically
 * decrementing product & variant inventory during checkout order submission.
 */
final readonly class SqlCmsCheckoutStockAndConsentRepository
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? CmsTierContext::prefix();
    }

    public function cartRequiresDigitalConsent(Cart $cart): bool
    {
        $productsTable = $this->productsTable();
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $productsTable);
        $productIds = [];
        foreach ($cart->items as $item) {
            if ($item->itemType === 'service' || !empty($item->attributesSnapshot['cpq'])) {
                return true;
            }
            if ($item->productId !== null && $item->productId > 0) {
                $productIds[$item->productId] = $item->productId;
            }
        }
        if ($productIds === [] || !isset($prodCols['is_digital_or_custom'])) {
            return false;
        }
        $ids = array_values($productIds);
        $inSql = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM `{$productsTable}` WHERE `id` IN ({$inSql}) AND `is_digital_or_custom` = 1 LIMIT 1"
        );
        $stmt->execute($ids);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $formData */
    public function verifyAvailabilityAndDigitalConsent(Cart $cart, string $orderType, array $formData): void
    {
        $prodCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->productsTable());
        $varCols = SqlTableSchemaHelper::getTableColumns($this->pdo, $this->variantsTable());
        $requiresDigital = !empty($formData['digital_consent_required']);

        $orderedItems = $cart->items;
        usort(
            $orderedItems,
            static fn(CartItem $a, CartItem $b): int => ($a->productId ?? 0) <=> ($b->productId ?? 0)
                ?: (($a->variantId ?? 0) <=> ($b->variantId ?? 0))
        );

        foreach ($orderedItems as $item) {
            if ($item->itemType === 'service' || !empty($item->attributesSnapshot['cpq'])) {
                $requiresDigital = true;
            }
            if ($prodCols !== [] && $this->verifyCartItemAndDetectDigital($item, $prodCols, $varCols)) {
                $requiresDigital = true;
            }
        }

        if ($orderType === 'b2c' && $requiresDigital && empty($formData['digital_consent_accepted'])) {
            throw new InvalidArgumentException(
                'Explicit consent for immediate digital/custom performance (Art. 38) is required.'
            );
        }
    }

    /**
     * @param array<string, mixed> $prodCols
     * @param array<string, mixed> $varCols
     */
    private function verifyCartItemAndDetectDigital(CartItem $item, array $prodCols, array $varCols): bool
    {
        if ($item->itemType !== 'product' || $item->productId === null) {
            return false;
        }
        $qty = max(1, $item->quantity);
        if ($item->variantId !== null && $varCols !== []) {
            $this->verifyAndReserveVariantStock($item, $varCols, $qty);
        }
        $cols = ['`id`'];
        if (isset($prodCols['is_digital_or_custom'])) {
            $cols[] = '`is_digital_or_custom`';
        }
        if (isset($prodCols['stock_quantity'])) {
            $cols[] = '`stock_quantity`';
        }
        $selectCols = implode(', ', $cols);
        $predParts = ['1 = 1'];
        if (isset($prodCols['is_for_sale'])) {
            $predParts[] = '`is_for_sale` = 1';
        }
        if (isset($prodCols['special_access'])) {
            $predParts[] = '`special_access` = 1';
        }
        $pred = implode(' AND ', $predParts);
        $pStmt = $this->pdo->prepare(
            "SELECT {$selectCols} FROM `" . $this->productsTable() . "` WHERE `id` = :id AND {$pred} LIMIT 1"
        );
        $pStmt->execute([':id' => $item->productId]);
        $pRow = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($pRow)) {
            throw new CmsCheckoutException('Product is currently unavailable: ' . $item->itemName);
        }
        $hasProdStock = array_key_exists('stock_quantity', $pRow) && $pRow['stock_quantity'] !== null;
        if ($item->variantId === null && $hasProdStock) {
            $this->decrementProductStockAtomically($item->productId, $qty, $item->itemName);
        }

        return !empty($pRow['is_digital_or_custom']);
    }

    /** @param array<string, mixed> $varCols */
    private function verifyAndReserveVariantStock(CartItem $item, array $varCols, int $qty): void
    {
        $variantsTable = $this->variantsTable();
        $hasStock = isset($varCols['stock_quantity']);
        $sel = $hasStock ? '`id`, `stock_quantity`' : '`id`';
        $activePred = isset($varCols['special_access']) ? ' AND `special_access` = 1' : '';
        $vStmt = $this->pdo->prepare(
            "SELECT {$sel} FROM `{$variantsTable}` WHERE `id` = :vid AND `product_id` = :pid{$activePred} LIMIT 1"
        );
        $vStmt->execute([':vid' => $item->variantId, ':pid' => $item->productId]);
        $vRow = $vStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($vRow)) {
            throw new CmsCheckoutException('Selected product variant is unavailable: ' . $item->itemName);
        }
        if ($hasStock && $vRow['stock_quantity'] !== null) {
            $upd = $this->pdo->prepare(
                "UPDATE `{$variantsTable}` SET `stock_quantity` = `stock_quantity` - :qty "
                . "WHERE `id` = :vid AND `product_id` = :pid{$activePred} AND `stock_quantity` >= :min_qty"
            );
            $upd->execute([':qty' => $qty, ':vid' => $item->variantId, ':pid' => $item->productId, ':min_qty' => $qty]);
            if ($upd->rowCount() !== 1) {
                throw new CmsCheckoutException('Insufficient variant stock available: ' . $item->itemName);
            }
        }
    }

    private function decrementProductStockAtomically(int $productId, int $qty, string $itemName): void
    {
        $upd = $this->pdo->prepare(
            'UPDATE `' . $this->productsTable() . '` SET `stock_quantity` = `stock_quantity` - :qty '
            . 'WHERE `id` = :id AND `stock_quantity` >= :min_qty'
        );
        $upd->execute([':qty' => $qty, ':id' => $productId, ':min_qty' => $qty]);
        if ($upd->rowCount() !== 1) {
            throw new CmsCheckoutException('Insufficient stock available for product: ' . $itemName);
        }
    }

    private function productsTable(): string
    {
        return $this->tablePrefix . 'mod_products_records';
    }

    private function variantsTable(): string
    {
        return $this->tablePrefix . 'mod_product_variants_records';
    }
}
