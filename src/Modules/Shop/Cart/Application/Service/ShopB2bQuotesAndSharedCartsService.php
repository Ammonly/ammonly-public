<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Application\Security\DeclarativeRecordLockPolicyLoader;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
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
 *
 * Cart lines are always priced in the storefront base currency (checkout projects them to the buyer's currency),
 * so CRM quote prices issued in another currency are converted to base before they are locked into the cart.
 */
final readonly class ShopB2bQuotesAndSharedCartsService
{
    private SqlShopB2bCommercialRepository $b2bRepo;
    private StorefrontConfigService $configService;
    private StorefrontCurrencyService $currencyService;

    public function __construct(
        private PDO $pdo,
        private ShopCartService $cartService,
        private ShopCartRepositoryInterface $cartRepo,
        ?SqlShopB2bCommercialRepository $b2bRepo = null,
        private ?ShopSyncOutboxService $outboxService = null,
        ?StorefrontConfigService $configService = null,
        ?StorefrontCurrencyService $currencyService = null
    ) {
        $this->b2bRepo = $b2bRepo ?? new SqlShopB2bCommercialRepository($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
        $this->currencyService = $currencyService
            ?? new StorefrontCurrencyService($pdo, $this->configService, $this->b2bRepo);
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
            ':cur'     => $this->currencyService->resolveBaseCurrencyCode(),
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
        $isAcceptableStage = in_array($stage, ['sent', 'approved', 'accepted'], true) && empty($row['order_id']);
        if (!$isAcceptableStage || ($validUntil !== null && $validUntil < $today)) {
            throw new InvalidArgumentException('Quote is not in an acceptable stage or has expired.');
        }

        $quoteCurrency = strtoupper(trim((string) ($row['currency'] ?? '')));
        $baseCurrency = $this->currencyService->resolveBaseCurrencyCode();
        $items = $this->convertQuoteItemsToBaseCurrency(
            JsonArrayHelper::decode((string) ($row['items_json'] ?? '[]')),
            $quoteCurrency
        );
        $this->markAcceptedIfNeeded($quoteId, $stage);
        $picklistLocked = $this->isQuoteStageLockedByPicklist($stage)
            || $this->isQuoteStageLockedByPicklist('accepted');

        return $this->hydrateLockedItemsIntoCart(
            $items, $baseCurrency, $sessionToken, $userId, $picklistLocked, $quoteId
        );
    }

    private function markAcceptedIfNeeded(int $quoteId, string $stage): void
    {
        if ($stage === 'accepted') {
            return;
        }
        if (!$this->b2bRepo->markQuoteAccepted($quoteId)) {
            throw new InvalidArgumentException('Quote is no longer available for acceptance.');
        }
        $this->outboxService?->enqueueImmediateSync('shop_quote', $quoteId, 'update');
    }

    private function isQuoteStageLockedByPicklist(string $stageValue): bool
    {
        $lower = strtolower(trim($stageValue));
        if ($lower === '') {
            return false;
        }
        $loader = new DeclarativeRecordLockPolicyLoader($this->pdo, AppTier::shop()->prefix());
        $shopMeta = $loader->resolveModuleLockMeta('shop_quotes', ['quote_stage' => $lower], [], []);
        $fieldSpec = $shopMeta['picklist_fields']['quote_stage']
            ?? $loader->resolveModuleLockMeta('quotes', ['quote_stage' => $lower], [], [])
                ['picklist_fields']['quote_stage']
            ?? ['picklist_id' => 0, 'picklist_name' => 'quote_stage'];
        $policy = $loader->findOptionPolicy($fieldSpec['picklist_id'], $fieldSpec['picklist_name'], $lower);

        return $policy !== null && $policy['locks_record_edit'];
    }

    /**
     * @param array<int|string, mixed> $items Quote lines priced in `$quoteCurrency`.
     * @return array<int|string, mixed> Lines priced in the base currency with locked contract metadata.
     */
    private function convertQuoteItemsToBaseCurrency(array $items, string $quoteCurrency): array
    {
        if ($quoteCurrency === '' || !$this->currencyService->isCurrencyActive($quoteCurrency)) {
            throw new InvalidArgumentException('Quote currency is not available on the storefront.');
        }
        $snapshot = $this->currencyService->resolveCurrencySnapshot($quoteCurrency);
        foreach ($items as $key => $item) {
            if (!is_array($item)) { continue; }
            $origNet = round((float) ($item['unit_price_net'] ?? 0.0), 2);
            $origGross = round((float) ($item['unit_price_gross'] ?? 0.0), 2);
            $item['locked_currency'] = $quoteCurrency;
            $item['locked_unit_price_net'] = number_format($origNet, 2, '.', '');
            $item['locked_unit_price_gross'] = number_format($origGross, 2, '.', '');
            $item['unit_price_net'] = $snapshot['is_base']
                ? $origNet : $this->currencyService->convertToBase($origNet, $quoteCurrency);
            $item['unit_price_gross'] = $snapshot['is_base']
                ? $origGross : $this->currencyService->convertToBase($origGross, $quoteCurrency);
            $items[$key] = $item;
        }

        return $items;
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
        if ($lockPrices && $this->cartHasLockedOrQuoteItems($cart)) {
            throw new InvalidArgumentException(
                'Price-locked or quote-backed carts cannot be shared with locked prices.'
            );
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
            'currency'        => (string) ($row['currency'] ?? 'EUR'),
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
            $sel = explode('.', trim($compoundToken), 2)[0];
            $cur = (string) $row['currency'];
            return $this->hydrateLockedItemsIntoCart($items, $cur, $sessionToken, $userId, false, null, $sel);
        }

        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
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
            'item_type'               => $i->itemType,
            'product_id'              => $i->productId,
            'variant_id'              => $i->variantId,
            'service_id'              => $i->serviceId,
            'name'                    => $i->itemName,
            'sku'                     => $i->sku,
            'quantity'                => $i->quantity,
            'unit_price_net'          => $i->unitPriceNet,
            'unit_price_gross'        => $i->unitPriceGross,
            'tax_rate'                => $i->taxRate,
            'locked_currency'         => $i->attributesSnapshot['locked_currency'] ?? null,
            'locked_unit_price_net'   => $i->attributesSnapshot['locked_unit_price_net'] ?? null,
            'locked_unit_price_gross' => $i->attributesSnapshot['locked_unit_price_gross'] ?? null,
            'source_quote_id'         => $i->attributesSnapshot['source_quote_id'] ?? null,
        ], $cart->items);
    }

    private function cartHasLockedOrQuoteItems(Cart $cart): bool
    {
        foreach ($cart->items as $item) {
            $s = $item->attributesSnapshot;
            if (($s['price_locked'] ?? '') === '1' || (int) ($s['source_quote_id'] ?? 0) > 0
                || ($s['shared_cart_selector'] ?? '') !== ''
            ) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int|string, mixed> $items */
    private function hydrateLockedItemsIntoCart(
        array $items, string $currency, string $sessionToken, ?int $userId,
        bool $picklistLocked = false, ?int $sourceQuoteId = null, ?string $sharedCartSelector = null
    ): Cart {
        $cart = $this->cartService->clearCart($sessionToken, $userId);
        $cart->currency = $currency;
        $this->cartRepo->save($cart);
        foreach ($items as $it) {
            if (is_array($it)) {
                $item = $this->buildLockedCartItem(
                    $cart->id, $it, $picklistLocked, $sourceQuoteId, $sharedCartSelector
                );
                $this->cartRepo->addItem($cart, $item);
            }
        }

        return $this->cartService->getOrCreateCart($sessionToken, $userId);
    }

    /** @param array<string, mixed> $it */
    private function buildLockedCartItem(
        int $cartId, array $it, bool $picklistLocked = false,
        ?int $sourceQuoteId = null, ?string $sharedCartSelector = null
    ): CartItem {
        $qty = max(1, (int) ($it['quantity'] ?? 1));
        $gross = round((float) ($it['unit_price_gross'] ?? 0.0), 2);
        $net = round((float) ($it['unit_price_net'] ?? 0.0), 2);
        $attrs = ['price_locked' => '1', 'locked_max_qty' => (string) $qty];
        if ($picklistLocked) { $attrs['picklist_state_locked'] = '1'; }
        $effQuoteId = $sourceQuoteId ?? (int) ($it['source_quote_id'] ?? 0);
        if ($effQuoteId > 0) { $attrs['source_quote_id'] = (string) $effQuoteId; }
        if ($sharedCartSelector !== null && $sharedCartSelector !== '') {
            $attrs['shared_cart_selector'] = $sharedCartSelector;
        }
        foreach (['locked_currency', 'locked_unit_price_net', 'locked_unit_price_gross'] as $lk) {
            $val = $it[$lk] ?? null;
            if (is_string($val) && $val !== '') {
                $attrs[$lk] = $val;
            }
        }

        return new CartItem(
            0, $cartId, (string) ($it['item_type'] ?? 'product'),
            isset($it['product_id']) ? (int) $it['product_id'] : null,
            isset($it['variant_id']) ? (int) $it['variant_id'] : null,
            isset($it['service_id']) ? (int) $it['service_id'] : null,
            (string) ($it['name'] ?? 'Item'), isset($it['sku']) ? (string) $it['sku'] : null,
            $net, $gross, (float) ($it['tax_rate'] ?? 0.0), $qty, round($gross * $qty, 2), $attrs
        );
    }

    /** @return array{0: ?int, 1: ?int} */
    private function resolveUserCompanyIds(int $userId): array
    {
        $row = $this->b2bRepo->fetchBuyerCompanyRow($userId);
        if ($row === null) { return [null, null]; }
        $crmId = $row['crm_company_id'] !== null ? (int) $row['crm_company_id'] : null;
        return [(int) $row['id'], $crmId];
    }
}
