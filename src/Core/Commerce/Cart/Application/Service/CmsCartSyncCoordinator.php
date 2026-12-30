<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\CmsSyncOutboxService;
use App\Core\Commerce\Cart\Application\Support\CmsCartCookieToken;
use App\Core\Commerce\Cart\Domain\Model\Cart;
use App\Core\Commerce\Cart\Domain\Model\CartItem;
use App\Core\Commerce\Cart\Domain\Repository\CmsCartIdentitySyncRepositoryInterface;
use App\Core\Commerce\Cart\Domain\Repository\CmsCartRepositoryInterface;
use App\Core\Commerce\Cart\Infrastructure\Repository\SqlTierCartIdentitySyncRepository;
use App\Core\Tier\Application\Service\ActiveTierContext;
use DateTimeImmutable;
use PDO;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};

/**
 * Binds customer/contact/company identity to storefront carts, merges guest carts on login,
 * and schedules debounced or immediate outbox synchronization to Panel/CRM.
 */
final readonly class CmsCartSyncCoordinator
{
    public const string ENTITY_CART = 'cms_cart';
    public const int DEFAULT_DEBOUNCE_SECONDS = 45;
    private const string COOKIE_NAME = 'ammonly_cart_id';
    private CmsCartIdentitySyncRepositoryInterface $identitySyncRepository;

    public function __construct(
        private ?PDO $pdo = null,
        private ?CmsSyncOutboxService $outboxService = null,
        ?CmsCartIdentitySyncRepositoryInterface $identitySyncRepository = null,
    ) {
        $this->identitySyncRepository = $identitySyncRepository ?? new SqlTierCartIdentitySyncRepository($pdo);
    }

    /** Persists customer identity metadata on cart header and queues debounced or immediate outbox sync. */
    public function syncCartMutation(
        Cart $cart, ?int $userId = null, string $cartStatus = 'active',
        bool $immediate = false, ?int $debounceSeconds = null
    ): void {
        if ($cart->id <= 0) { return; }
        $effectiveUserId = ($userId !== null && $userId > 0) ? $userId : $cart->userId;
        $this->persistCartIdentityAndStatus($cart->id, $effectiveUserId, $cartStatus);
        $resolvedDebounce = $debounceSeconds
            ?? RuntimeSettingResolver::getInt('sync.cart_debounce_seconds', $this->pdo, ActiveTierContext::prefix());
        if ($cart->itemsCount > 0 || $effectiveUserId !== null
            || $cartStatus === 'converted_order' || $this->identitySyncRepository->hasCustomerEmail($cart->id)
        ) {
            $this->enqueueOutboxSync($cart, $cartStatus, $immediate, $resolvedDebounce);
        }
    }

    /** Marks cart as `converted_order` with resolved customer/contact/company links and queues immediate sync. */
    public function markCartConverted(
        Cart $cart, ?int $userId, ?int $contactId, ?int $companyId,
        string $email, string $firstName, string $lastName
    ): void {
        if ($cart->id <= 0) { return; }
        $this->identitySyncRepository->updateCartMetadata($cart->id, [
            'user_id' => $userId, 'contact_id' => $contactId, 'company_id' => $companyId,
            'customer_email' => strtolower(trim($email)), 'customer_first_name' => trim($firstName),
            'customer_last_name' => trim($lastName), 'cart_status' => 'converted_order',
            'last_activity_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $this->enqueueOutboxSync($cart, 'converted_order', immediate: true, debounceSeconds: 0);
    }

    /**
     * Merges a guest session cart into the authenticated customer's active cart on login/registration
     * and queues an immediate (`0s`) outbox sync.
     */
    public function mergeGuestCartOnLogin(
        CmsCartRepositoryInterface $cartRepo,
        string $guestToken,
        int $customerId
    ): ?Cart {
        if ($customerId <= 0) {
            return null;
        }

        $guestCart = $guestToken !== '' ? $cartRepo->findByToken($guestToken) : null;
        if ($guestCart !== null && $guestCart->userId !== null && $guestCart->userId !== $customerId) {
            $guestCart = null;
        }

        $userCart = $cartRepo->findByUserId($customerId);
        $targetCart = $this->resolveAndMergeCarts($cartRepo, $guestCart, $userCart, $customerId);
        if ($targetCart !== null) {
            $this->syncCartMutation($targetCart, $customerId, 'active', immediate: true, debounceSeconds: 0);
        }

        return $targetCart;
    }

    /**
     * Attaches `ammonly_cart_id` cookie when customer login merges/resumes a saved cart token.
     */
    public static function attachMergedCartCookie(
        ServerRequestInterface $request,
        ResponseInterface $response,
        ?Cart $cart
    ): ResponseInterface {
        $tok = $cart !== null ? $cart->sessionToken : '';
        if ($cart === null || !\App\Core\Commerce\Cart\Application\Support\CmsCartCookieToken::isValid($tok)) {
            return $response;
        }
        if ((string) ($request->getCookieParams()[self::COOKIE_NAME] ?? '') === $tok) {
            return $response;
        }

        return $response->withAddedHeader(
            'Set-Cookie',
            CmsCartCookieToken::buildSetCookieHeader($request, $tok, 0)
        );
    }

    private function resolveAndMergeCarts(
        CmsCartRepositoryInterface $cartRepo,
        ?Cart $guestCart,
        ?Cart $userCart,
        int $customerId
    ): ?Cart {
        if ($guestCart === null || $guestCart->isEmpty() || $guestCart->userId !== null) {
            return $userCart ?? ($guestCart !== null && $guestCart->userId === $customerId ? $guestCart : null);
        }

        if ($userCart === null) {
            $guestCart->userId = $customerId;
            $cartRepo->save($guestCart);
            return $guestCart;
        }

        if ($userCart->id !== $guestCart->id) {
            $this->mergeItemsIntoTargetCart($cartRepo, $guestCart, $userCart);
            $this->identitySyncRepository->updateCartMetadata($guestCart->id, ['cart_status' => 'archived']);
            $cartRepo->clear($guestCart->id);
        }

        return $userCart;
    }

    private function mergeItemsIntoTargetCart(
        CmsCartRepositoryInterface $cartRepo,
        Cart $sourceCart,
        Cart $targetCart
    ): void {
        foreach ($sourceCart->items as $srcItem) {
            $match = $targetCart->findMatchingItem(
                $srcItem->itemType,
                $srcItem->productId,
                $srcItem->variantId,
                $srcItem->serviceId,
                $srcItem->attributesSnapshot
            );
            if ($match !== null) {
                $match->quantity = min(999, $match->quantity + $srcItem->quantity);
                $lockedMax = (int) ($match->attributesSnapshot['locked_max_qty'] ?? 0);
                $isLocked = !empty($match->attributesSnapshot['price_locked']);
                if ($isLocked && $lockedMax > 0 && $match->quantity > $lockedMax) {
                    unset(
                        $match->attributesSnapshot['price_locked'],
                        $match->attributesSnapshot['locked_max_qty'],
                        $match->attributesSnapshot['locked_currency'],
                        $match->attributesSnapshot['locked_unit_price_net'],
                        $match->attributesSnapshot['locked_unit_price_gross'],
                        $match->attributesSnapshot['source_quote_id'],
                        $match->attributesSnapshot['shared_cart_selector'],
                    );
                }
                $match->recalculate();
                $cartRepo->updateItem($match);
                continue;
            }

            $cloned = new CartItem(
                0, $targetCart->id, $srcItem->itemType, $srcItem->productId, $srcItem->variantId,
                $srcItem->serviceId, $srcItem->itemName, $srcItem->sku, $srcItem->unitPriceNet,
                $srcItem->unitPriceGross, $srcItem->taxRate, $srcItem->quantity, $srcItem->totalGross,
                $srcItem->attributesSnapshot, $srcItem->thumbnailUrl, $srcItem->isDigitalOrCustom
            );
            $cartRepo->addItem($targetCart, $cloned);
        }
        $targetCart->recalculateTotals();
        $cartRepo->save($targetCart);
    }

    private function persistCartIdentityAndStatus(int $cartId, ?int $userId, string $status): void
    {
        $fields = ['last_activity_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s')];
        if ($status !== '' && $status !== 'preserve') {
            $fields['cart_status'] = $status;
        }
        if ($userId !== null && $userId > 0) {
            $fields = array_merge($fields, $this->identitySyncRepository->resolveCustomerIdentityMetadata($userId));
        }

        $this->identitySyncRepository->updateCartMetadata($cartId, $fields);
    }

    private function enqueueOutboxSync(Cart $cart, string $status, bool $immediate, int $debounceSeconds): void
    {
        if ($this->outboxService === null || !$this->identitySyncRepository->isSyncOutboxReady()) {
            return;
        }

        $payloadHash = $this->computeCartHash($cart, $status);
        if ($immediate || $debounceSeconds <= 0) {
            $this->outboxService->enqueueImmediateSync(self::ENTITY_CART, $cart->id, 'update', $payloadHash);
            return;
        }

        $this->outboxService->enqueueCartSync($cart->id, $payloadHash, $debounceSeconds);
    }

    private function computeCartHash(Cart $cart, string $status): string
    {
        $itemsFingerprint = array_map(
            static fn(CartItem $i): array => [
                $i->itemType, $i->productId, $i->variantId, $i->serviceId, $i->quantity, $i->totalGross,
            ],
            $cart->items
        );
        $encoded = json_encode([
            'id' => $cart->id, 'uid' => $cart->userId, 'status' => $status,
            'cur' => $cart->currency, 'gross' => $cart->totalGross, 'items' => $itemsFingerprint,
        ]);

        return hash('sha256', is_string($encoded) ? $encoded : (string) $cart->id);
    }
}
