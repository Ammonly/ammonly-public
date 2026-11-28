<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Cart\Domain\Repository\ShopCartRepositoryInterface;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bCommercialRepository;
use App\Modules\Shop\Checkout\Application\Service\ShopInputSanitizer;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Corporate B2B Commercial Bridge:
 * - Two-way `Cart <-> CRM #66 Quotes` (`s_mod_quotes_records` mirror + outbox) RFQ & 1-click acceptance
 * - Cryptographic Shareable / Assisted Carts (`{selector}.{verifier}` with optional locked sales-rep prices)
 */
final readonly class ShopB2bQuotesAndSharedCartsService
{
    private SqlShopB2bCommercialRepository $b2bRepo;
    private StorefrontConfigService $configService;

    public function __construct(
        private PDO $pdo,
        private ShopCartService $cartService,
        private ShopCartRepositoryInterface $cartRepo,
        ?SqlShopB2bCommercialRepository $b2bRepo = null,
        private ?ShopSyncOutboxService $outboxService = null,
        ?StorefrontConfigService $configService = null
    ) {
        $this->b2bRepo = $b2bRepo ?? new SqlShopB2bCommercialRepository($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
    }

    /** @return array{quote_id: int, quote_number: string} */
    public function submitCartAsRfq(Cart $cart, int $userId, string $notes = ''): array
    {
        if ($cart->isEmpty() || $userId <= 0) {
            throw new InvalidArgumentException('Cannot submit an empty cart or unauthenticated RFQ.');
        }
        if (!$this->b2bRepo->hasQuotesTable()) {
            throw new InvalidArgumentException('Storefront Quotes mirror table is not initialized.');
        }

        $rfqPrefix = SqlShopCheckoutLogisticsRepository::resolveDocumentPrefix($this->pdo, 'quotes');
        $quoteNo = $rfqPrefix . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        [$shopCompanyId, $crmCompanyId] = $this->resolveUserCompanyIds($userId);
        $validityDays = $this->configService->b2bRfqValidityDays();
        $validUntil = (new DateTimeImmutable(sprintf('+%d days', $validityDays)))->format('Y-m-d');
        $itemsPayload = $this->serializeCartItems($cart);
        $cleanNotes = ShopInputSanitizer::sanitizeText($notes, 800);
        $itemsJson = json_encode($itemsPayload, JSON_UNESCAPED_UNICODE) ?: '[]';
        $taxTotal = max(0.0, round($cart->totalGross - $cart->totalNet, 2));

        $quoteId = $this->b2bRepo->insertShopQuoteRow([
            ':subj'    => 'Storefront RFQ ' . $quoteNo,
            ':qno'     => $quoteNo,
            ':scmp'    => $shopCompanyId,
            ':ccmp'    => $crmCompanyId,
            ':uid'     => $userId,
            ':cart_id' => $cart->id > 0 ? $cart->id : null,
            ':vu'      => $validUntil,
            ':cur'     => $cart->currency,
            ':sub'     => $cart->totalNet,
            ':tax'     => $taxTotal,
            ':grand'   => $cart->totalGross,
            ':items'   => $itemsJson,
            ':notes'   => $cleanNotes ?: null,
        ]);
        if ($quoteId > 0) {
            $this->outboxService?->enqueueImmediateSync('shop_quote', $quoteId, 'create');
        }

        return ['quote_id' => $quoteId, 'quote_number' => $quoteNo];
    }

    /** @return list<array<string, mixed>> */
    public function listCustomerQuotes(int $userId): array
    {
        [$shopCompanyId, $crmCompanyId] = $this->resolveUserCompanyIds($userId);

        return $this->b2bRepo->fetchCustomerQuotes($userId, $shopCompanyId, $crmCompanyId);
    }

    public function acceptQuoteIntoCart(int $quoteId, int $userId, string $sessionToken): Cart
    {
        if ($quoteId <= 0 || $userId <= 0) {
            throw new InvalidArgumentException('Invalid quote or customer identifier.');
        }
        [$shopCompanyId, $crmCompanyId] = $this->resolveUserCompanyIds($userId);
        $row = $this->b2bRepo->fetchQuoteRowById($quoteId);
        $ownsByUser = $row !== null && (int) ($row['user_id'] ?? 0) === $userId;
        $ownsByShopComp = $row !== null
            && $shopCompanyId !== null
            && (int) ($row['company_id'] ?? 0) === $shopCompanyId;
        $ownsByCrmComp = $row !== null
            && $crmCompanyId !== null
            && (int) ($row['crm_company_id'] ?? 0) === $crmCompanyId;
        if ($row === null || (!$ownsByUser && !$ownsByShopComp && !$ownsByCrmComp)) {
            throw new InvalidArgumentException('Quote not found, expired, or access denied.');
        }
        $stage = strtolower(trim((string) ($row['quote_stage'] ?? '')));
        $today = (new DateTimeImmutable())->format('Y-m-d');
        $validUntil = isset($row['valid_until']) && $row['valid_until'] !== '' ? (string) $row['valid_until'] : null;
        $isAcceptableStage = in_array($stage, ['sent', 'approved', 'accepted'], true);
        if (!$isAcceptableStage || ($validUntil !== null && $validUntil < $today)) {
            throw new InvalidArgumentException('Quote is not in an acceptable stage or has expired.');
        }

        $this->b2bRepo->markQuoteAccepted($quoteId);
        $this->outboxService?->enqueueImmediateSync('shop_quote', $quoteId, 'update');
        $items = JsonArrayHelper::decode((string) ($row['items_json'] ?? '[]'));

        return $this->hydrateLockedItemsIntoCart($items, (string) $row['currency'], $sessionToken, $userId);
    }

    public function createShareableCartToken(
        Cart $cart,
        ?int $createdByUserId = null,
        bool $lockPrices = false,
        ?int $ttlHours = null
    ): string {
        if ($cart->isEmpty()) {
            throw new InvalidArgumentException('Cannot share an empty cart.');
        }
        $selector = bin2hex(random_bytes(8));
        $verifier = bin2hex(random_bytes(16));
        $effectiveTtl = $ttlHours ?? $this->configService->sharedCartTtlHours();
        $expiresAt = (new DateTimeImmutable(sprintf('+%d hours', max(1, $effectiveTtl))))->format('Y-m-d H:i:s');

        $this->b2bRepo->insertSharedCartRow([
            ':sel'   => $selector,
            ':vh'    => hash('sha256', $verifier),
            ':uid'   => $createdByUserId,
            ':lck'   => $lockPrices ? 1 : 0,
            ':cur'   => $cart->currency,
            ':items' => (string) json_encode($this->serializeCartItems($cart), JSON_UNESCAPED_UNICODE),
            ':exp'   => $expiresAt,
        ]);

        return $selector . '.' . $verifier;
    }

    /**
     * Read-only preview of a valid shareable cart without modifying the visitor's active cart.
     *
     * @return ?array{currency: string, is_price_locked: bool, items: list<array<string, mixed>>}
     */
    public function previewShareableCart(string $compoundToken): ?array
    {
        $row = $this->fetchValidSharedCartRow($compoundToken);
        if ($row === null) {
            return null;
        }
        $decoded = JsonArrayHelper::decode((string) $row['items_json']);
        $items = [];
        foreach ($decoded as $it) {
            if (is_array($it)) {
                $items[] = $it;
            }
        }

        return [
            'currency'        => (string) ($row['currency'] ?? 'PLN'),
            'is_price_locked' => !empty($row['is_price_locked']),
            'items'           => $items,
        ];
    }

    public function restoreShareableCart(string $compoundToken, string $sessionToken, ?int $userId = null): ?Cart
    {
        $row = $this->fetchValidSharedCartRow($compoundToken);
        if ($row === null) {
            return null;
        }

        $items = JsonArrayHelper::decode((string) $row['items_json']);
        if (!empty($row['is_price_locked'])) {
            return $this->hydrateLockedItemsIntoCart($items, (string) $row['currency'], $sessionToken, $userId);
        }

        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $type = (string) ($it['item_type'] ?? 'product');
            $targetId = $type === 'service' ? (int) ($it['service_id'] ?? 0) : (int) ($it['product_id'] ?? 0);
            $varId = isset($it['variant_id']) ? (int) $it['variant_id'] : null;
            if ($targetId > 0) {
                $qty = (int) ($it['quantity'] ?? 1);
                $this->cartService->addItem($sessionToken, $userId, $type, $targetId, $varId, $qty);
            }
        }

        return $this->cartService->getOrCreateCart($sessionToken, $userId);
    }

    /** @return ?array<string, mixed> */
    private function fetchValidSharedCartRow(string $compoundToken): ?array
    {
        $parts = explode('.', trim($compoundToken), 2);
        if (count($parts) !== 2 || strlen($parts[0]) !== 16 || strlen($parts[1]) < 16) {
            return null;
        }
        $nowStr = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $row = $this->b2bRepo->fetchActiveSharedCartBySelector($parts[0], $nowStr);
        $valid = $row !== null && hash_equals((string) $row['verifier_hash'], hash('sha256', $parts[1]));

        return $valid ? $row : null;
    }

    /** @return list<array<string, mixed>> */
    private function serializeCartItems(Cart $cart): array
    {
        return array_map(static fn(CartItem $i): array => [
            'item_type'        => $i->itemType,
            'product_id'       => $i->productId,
            'variant_id'       => $i->variantId,
            'service_id'       => $i->serviceId,
            'name'             => $i->itemName,
            'sku'              => $i->sku,
            'quantity'         => $i->quantity,
            'unit_price_net'   => $i->unitPriceNet,
            'unit_price_gross' => $i->unitPriceGross,
            'tax_rate'         => $i->taxRate,
        ], $cart->items);
    }

    /** @param array<int|string, mixed> $items */
    private function hydrateLockedItemsIntoCart(
        array $items,
        string $currency,
        string $sessionToken,
        ?int $userId
    ): Cart {
        $cart = $this->cartService->clearCart($sessionToken, $userId);
        $cart->currency = $currency;
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $qty = max(1, (int) ($it['quantity'] ?? 1));
            $gross = round((float) ($it['unit_price_gross'] ?? 0.0), 2);
            $net = round((float) ($it['unit_price_net'] ?? 0.0), 2);
            $line = new CartItem(
                0,
                $cart->id,
                (string) ($it['item_type'] ?? 'product'),
                isset($it['product_id']) ? (int) $it['product_id'] : null,
                isset($it['variant_id']) ? (int) $it['variant_id'] : null,
                isset($it['service_id']) ? (int) $it['service_id'] : null,
                (string) ($it['name'] ?? 'Item'),
                isset($it['sku']) ? (string) $it['sku'] : null,
                $net,
                $gross,
                (float) ($it['tax_rate'] ?? 0.0),
                $qty,
                round($gross * $qty, 2),
                ['price_locked' => '1', 'locked_max_qty' => (string) $qty]
            );
            $this->cartRepo->addItem($cart, $line);
        }

        return $cart;
    }

    /** @return array{0: ?int, 1: ?int} */
    private function resolveUserCompanyIds(int $userId): array
    {
        $row = $this->b2bRepo->fetchBuyerCompanyRow($userId);
        if ($row === null) {
            return [null, null];
        }
        $shopId = (int) $row['id'];
        $crmId = $row['crm_company_id'] !== null ? (int) $row['crm_company_id'] : null;

        return [$shopId, $crmId];
    }
}
