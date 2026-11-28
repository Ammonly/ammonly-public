<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopCartWalletAndSavedRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Coupons\Application\DTO\ShopCouponCalculationDto;
use App\Modules\Shop\Coupons\Application\Service\ShopAutomaticPromotionService;
use App\Modules\Shop\Coupons\Application\Service\ShopDiscountEngineService;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use PDO;

/**
 * Extended Cart 2.0 application service: persists cart coupon codes, manages Save-for-Later items,
 * executes bulk SKU/CSV quick-order additions, and renders Preliminary Quote HTML/PDF.
 */
final readonly class ShopCartExtendedService
{
    private const string PREVIEW_GUEST_EMAIL = 'guest-cart-preview@local.invalid';
    private SqlShopCartWalletAndSavedRepository $repo;
    private SqlShopShippingAndPaymentMethodRepository $methodRepo;
    private StorefrontConfigService $configService;

    public function __construct(
        PDO $pdo,
        private ShopCartService $cartService,
        private ?ShopDiscountEngineService $discountEngine = null,
        private ?ShopAutomaticPromotionService $autoPromo = null,
        private ?ShopEwalletService $ewalletService = null,
        ?SqlShopCartWalletAndSavedRepository $repo = null,
        ?SqlShopShippingAndPaymentMethodRepository $methodRepo = null,
        ?StorefrontConfigService $configService = null
    ) {
        $this->repo = $repo ?? new SqlShopCartWalletAndSavedRepository($pdo);
        $this->methodRepo = $methodRepo ?? new SqlShopShippingAndPaymentMethodRepository($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(
            new SqlStorefrontLayoutRepository($pdo), [], $this->methodRepo
        );
    }

    /** @return array<string, mixed> */
    public function buildCartEnrichment(Cart $cart, ?int $userId = null, ?float $freeShipMin = null): array
    {
        $freeShipMin ??= $this->configService->freeShippingThreshold();
        $couponCode = $cart->id > 0 ? $this->getAppliedCouponCode($cart->id) : '';
        $previewEmail = ($userId === null || $userId <= 0) ? self::PREVIEW_GUEST_EMAIL : null;
        $couponCalc = ($couponCode !== '' && $this->discountEngine !== null && !$cart->isEmpty())
            ? $this->discountEngine->evaluateCode($couponCode, $cart->totalGross, $cart->items, $userId, $previewEmail)
            : null;
        $auto = $this->autoPromo?->evaluateAutomaticCartPromotions($cart->totalGross, $cart->items) ?? [
            'discount_gross' => 0.0, 'applied_label' => null, 'applied_code' => null, 'is_free_shipping' => false,
        ];
        $progress = $this->autoPromo?->resolveMotivationalProgressBar($cart->totalGross, $freeShipMin)
            ?? ['percent' => 0, 'next_label' => 'free_shipping', 'remaining_gross' => $freeShipMin, 'stages' => []];

        $couponDisc = ($couponCalc !== null && $couponCalc->isValid) ? $couponCalc->discountAmountGross : 0.0;
        $totalDiscount = max($couponDisc, $auto['discount_gross']);

        return [
            'applied_coupon_code'      => $couponCode,
            'coupon_calc'              => $couponCalc,
            'auto_promo'               => $auto,
            'cart_discount_gross'      => $totalDiscount,
            'cart_payable_gross'       => max(0.0, round($cart->totalGross - $totalDiscount, 2)),
            'motivational_bar'         => $progress,
            'shipping_methods'         => $this->methodRepo->findActiveShippingMethods(true),
            'free_shipping_threshold'  => $freeShipMin,
            'saved_items'              => $this->listSavedForLater($cart->sessionToken, $userId),
            'ewallet_summary'          => ($userId !== null && $userId > 0)
                ? $this->ewalletService?->getWalletSummary($userId)
                : null,
        ];
    }

    public function applyOrClearCouponCode(Cart $cart, string $rawCode, ?int $userId = null): ?ShopCouponCalculationDto
    {
        $clean = strtoupper(trim($rawCode));
        if ($cart->id <= 0 || !$this->repo->hasCartCouponColumn() || $clean === '') {
            $this->repo->updateCartCouponCode($cart->id, null);
            return null;
        }
        if ($this->discountEngine === null) {
            return ShopCouponCalculationDto::invalid('Promotions are currently unavailable.');
        }

        $previewEmail = ($userId === null || $userId <= 0) ? self::PREVIEW_GUEST_EMAIL : null;
        $calc = $this->discountEngine->evaluateCode($clean, $cart->totalGross, $cart->items, $userId, $previewEmail);
        if ($calc->isValid) {
            $this->repo->updateCartCouponCode($cart->id, $clean);
        }

        return $calc;
    }

    public function getAppliedCouponCode(int $cartId): string
    {
        return $this->repo->fetchCartCouponCode($cartId);
    }

    public function saveItemForLater(string $sessionToken, ?int $userId, int $cartItemId): bool
    {
        if (!$this->repo->hasSavedItemsTable()) {
            return false;
        }
        $cart = $this->cartService->findExistingCart($sessionToken, $userId);
        $item = $cart?->findItem($cartItemId);
        if ($cart === null || $item === null) {
            return false;
        }

        $this->repo->insertSavedCartItem($cart->sessionToken, $userId, $item);
        $this->cartService->removeItem($cart->sessionToken, $cartItemId, $userId);

        return true;
    }

    public function moveSavedItemToCart(string $sessionToken, ?int $userId, int $savedId): bool
    {
        $row = $this->repo->fetchSavedCartItemRow($savedId);
        $belongsToUser = $row !== null && $userId !== null && $userId > 0 && (int) ($row['user_id'] ?? 0) === $userId;
        $belongsToSession = $row !== null
            && $row['user_id'] === null
            && $sessionToken !== ''
            && (string) $row['session_token'] === $sessionToken;
        if ($row === null || (!$belongsToUser && !$belongsToSession)) {
            return false;
        }

        $targetId = $row['item_type'] === 'service' ? (int) $row['service_id'] : (int) $row['product_id'];
        $varId = $row['variant_id'] !== null ? (int) $row['variant_id'] : null;
        $snap = !empty($row['attributes_snapshot']) ? json_decode((string) $row['attributes_snapshot'], true) : [];
        $cpq = is_array($snap) && is_array($snap['cpq'] ?? null) ? $snap['cpq'] : [];
        $this->cartService->addItem(
            $sessionToken,
            $userId,
            (string) $row['item_type'],
            $targetId,
            $varId,
            (int) $row['quantity'],
            $cpq
        );
        $this->repo->deleteSavedCartItem($savedId);

        return true;
    }

    public function redeemGiftCardForUser(int $userId, string $giftCardCode): float
    {
        if ($this->ewalletService === null) {
            throw new \InvalidArgumentException('eWallet service is currently unavailable.');
        }

        return $this->ewalletService->redeemGiftCard($userId, $giftCardCode);
    }

    /** @return list<array<string, mixed>> */
    public function listSavedForLater(string $sessionToken, ?int $userId = null): array
    {
        return $this->repo->fetchSavedItemsForActor($sessionToken, $userId);
    }

    public function bulkAddBySkuCsv(string $sessionToken, ?int $userId, string $rawLines): int
    {
        $added = 0;
        $lines = array_slice(preg_split('/\r?\n/', trim($rawLines)) ?: [], 0, 50);
        foreach ($lines as $line) {
            $parts = preg_split('/[;,\s]+/', trim($line));
            $sku = strtoupper(trim((string) ($parts[0] ?? '')));
            $qty = max(1, min(999, (int) ($parts[1] ?? 1)));
            if ($sku === '' || $sku === 'SKU') {
                continue;
            }
            [$prodId, $varId] = $this->repo->findProductOrVariantBySku($sku);
            if ($prodId > 0) {
                try {
                    $this->cartService->addItem($sessionToken, $userId, 'product', $prodId, $varId, $qty);
                    $added++;
                } catch (\RuntimeException | \InvalidArgumentException $e) {
                    error_log('[ShopCartExtendedService] CSV SKU skipped: ' . $e->getMessage());
                }
            }
        }

        return $added;
    }

    public function renderPreliminaryQuoteHtml(Cart $cart, string $storeName = 'Online Store'): string
    {
        $rows = '';
        foreach ($cart->items as $idx => $item) {
            $rows .= sprintf(
                '<tr><td>%d</td><td>%s (%s)</td><td>%d</td><td>%s %s</td><td>%s %s</td></tr>',
                $idx + 1,
                htmlspecialchars($item->itemName, ENT_QUOTES, 'UTF-8'),
                htmlspecialchars((string) ($item->sku ?? '-'), ENT_QUOTES, 'UTF-8'),
                $item->quantity,
                number_format($item->unitPriceGross, 2, ',', ' '),
                htmlspecialchars($cart->currency, ENT_QUOTES, 'UTF-8'),
                number_format($item->totalGross, 2, ',', ' '),
                htmlspecialchars($cart->currency, ENT_QUOTES, 'UTF-8')
            );
        }
        $safeStore = htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8');
        $safeCurrency = htmlspecialchars($cart->currency, ENT_QUOTES, 'UTF-8');
        $totNet = number_format($cart->totalNet, 2, ',', ' ');
        $totGross = number_format($cart->totalGross, 2, ',', ' ');

        return "<!DOCTYPE html><html lang=\"en\"><head><meta charset=\"utf-8\">"
            . "<title>Preliminary Cart Quote</title></head><body>"
            . "<h1>Preliminary Commercial Offer - {$safeStore}</h1>"
            . "<table border=\"1\" cellpadding=\"6\" cellspacing=\"0\" width=\"100%\">"
            . "<thead><tr><th>#</th><th>Item</th><th>Qty</th><th>Unit Gross</th><th>Total Gross</th></tr></thead>"
            . "<tbody>{$rows}</tbody></table>"
            . "<p><strong>Total Net:</strong> {$totNet} {$safeCurrency} | "
            . "<strong>Total Gross:</strong> {$totGross} {$safeCurrency}</p></body></html>";
    }
}
