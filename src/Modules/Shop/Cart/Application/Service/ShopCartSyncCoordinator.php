<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Cart\Domain\Repository\ShopCartRepositoryInterface;
use App\Modules\User\Infrastructure\Repository\SqlUserColumnCapabilityInspector;
use DateTimeImmutable;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Binds customer/contact/company identity to storefront carts, merges guest carts on login,
 * and schedules debounced or immediate outbox synchronization to Panel/CRM.
 */
final readonly class ShopCartSyncCoordinator
{
    public const string ENTITY_CART = 'shop_cart';
    public const int DEFAULT_DEBOUNCE_SECONDS = 45;
    private const string COOKIE_NAME = 'ammonly_cart_id';

    public function __construct(
        private ?PDO $pdo = null,
        private ?ShopSyncOutboxService $outboxService = null
    ) {
    }

    /**
     * Persists customer identity metadata on cart header and queues debounced or immediate outbox sync.
     */
    public function syncCartMutation(
        Cart $cart,
        ?int $userId = null,
        string $cartStatus = 'active',
        bool $immediate = false,
        ?int $debounceSeconds = null
    ): void {
        if ($cart->id <= 0) {
            return;
        }

        $effectiveUserId = ($userId !== null && $userId > 0) ? $userId : $cart->userId;
        $this->persistCartIdentityAndStatus($cart->id, $effectiveUserId, $cartStatus);
        $resolvedDebounce = $debounceSeconds
            ?? RuntimeSettingResolver::getInt('sync.cart_debounce_seconds', $this->pdo, AppTier::shop()->prefix());

        if (
            $cart->itemsCount > 0
            || $effectiveUserId !== null
            || $cartStatus === 'converted_order'
            || $this->hasSyncedCrmLinkOrEmail($cart->id)
        ) {
            $this->enqueueOutboxSync($cart, $cartStatus, $immediate, $resolvedDebounce);
        }
    }

    /**
     * Marks cart as `converted_order` with resolved customer/contact/company links and queues immediate sync (`0s`).
     */
    public function markCartConverted(
        Cart $cart,
        ?int $userId,
        ?int $contactId,
        ?int $companyId,
        string $email,
        string $firstName,
        string $lastName
    ): void {
        if ($cart->id <= 0) {
            return;
        }

        $this->writeCartMetadata($cart->id, [
            'user_id'             => $userId,
            'contact_id'          => $contactId,
            'company_id'          => $companyId,
            'customer_email'      => strtolower(trim($email)),
            'customer_first_name' => trim($firstName),
            'customer_last_name'  => trim($lastName),
            'cart_status'         => 'converted_order',
            'last_activity_at'    => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        $this->enqueueOutboxSync($cart, 'converted_order', immediate: true, debounceSeconds: 0);
    }

    /**
     * Merges a guest session cart into the authenticated customer's active cart on login/registration
     * and queues an immediate (`0s`) outbox sync.
     */
    public function mergeGuestCartOnLogin(
        ShopCartRepositoryInterface $cartRepo,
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
        if ($cart === null || !\App\Modules\Shop\Cart\Application\Support\ShopCartCookieToken::isValid($tok)) {
            return $response;
        }
        if ((string) ($request->getCookieParams()[self::COOKIE_NAME] ?? '') === $tok) {
            return $response;
        }

        return $response->withAddedHeader(
            'Set-Cookie',
            \App\Modules\Shop\Cart\Application\Support\ShopCartCookieToken::buildSetCookieHeader($request, $tok, 0)
        );
    }

    private function resolveAndMergeCarts(
        ShopCartRepositoryInterface $cartRepo,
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
            $this->writeCartMetadata($guestCart->id, ['cart_status' => 'archived']);
            $cartRepo->clear($guestCart->id);
        }

        return $userCart;
    }

    private function mergeItemsIntoTargetCart(
        ShopCartRepositoryInterface $cartRepo,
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
                $srcItem->attributesSnapshot, $srcItem->thumbnailUrl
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
            $fields = array_merge($fields, $this->resolveCustomerIdentity($userId));
        }

        $this->writeCartMetadata($cartId, $fields);
    }

    /** @return array<string, mixed> */
    private function resolveCustomerIdentity(int $userId): array
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($this->pdo === null || !$this->tableExists(AppTier::shop()->moduleTable('users'))) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT `email`, `first_name`, `last_name` FROM `{$shopPrefix}mod_users_records` WHERE `id` = :id LIMIT 1"
        );
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($user)) {
            return [];
        }
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        $meta = [
            'user_id'             => $userId,
            'customer_email'      => $email !== '' ? mb_substr($email, 0, 191) : null,
            'customer_first_name' => $this->nullableTrimmed($user['first_name'] ?? null, 100),
            'customer_last_name'  => $this->nullableTrimmed($user['last_name'] ?? null, 100),
        ];
        if ($email !== '' && $this->tableExists(AppTier::shop()->moduleTable('contacts'))) {
            $this->hydrateVerifiedContactMeta($email, $meta);
        }

        return $meta;
    }

    /** @param array<string, mixed> $meta */
    private function hydrateVerifiedContactMeta(string $email, array &$meta): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($this->pdo === null) {
            return;
        }
        $ctCols = \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::getTableColumns(
            $this->pdo,
            AppTier::shop()->moduleTable('contacts')
        );
        $verCol = isset($ctCols['is_b2b_verified']) ? ', `is_b2b_verified`' : ', 1 AS `is_b2b_verified`';
        $cStmt = $this->pdo->prepare(
            "SELECT `id`, `company_id`{$verCol} FROM `{$shopPrefix}mod_contacts_records` "
                . "WHERE LOWER(`email`) = :email LIMIT 1"
        );
        $cStmt->execute([':email' => $email]);
        $contact = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($contact)) {
            return;
        }
        $meta['contact_id'] = isset($contact['id']) ? (int) $contact['id'] : null;
        $meta['company_id'] = (!empty($contact['is_b2b_verified']) && isset($contact['company_id']))
            ? (int) $contact['company_id']
            : null;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function writeCartMetadata(int $cartId, array $fields): void
    {
        $shopPrefix = AppTier::shop()->prefix();
        $shopCartTable = AppTier::shop()->moduleTable('cart');
        if ($this->pdo === null || $cartId <= 0 || $fields === []) {
            return;
        }

        $assignments = [];
        $params = [':id' => $cartId];
        foreach ($fields as $col => $value) {
            $safeCol = SqlIdentifierValidator::assertIdentifier($col);
            if (!SqlUserColumnCapabilityInspector::hasColumn($this->pdo, $shopCartTable, $safeCol)) {
                continue;
            }
            $param = ':' . $safeCol;
            $assignments[] = "`{$safeCol}` = {$param}";
            $params[$param] = $value;
        }

        if ($assignments === []) {
            return;
        }

        $sql = "UPDATE `{$shopPrefix}mod_cart_records` SET " . implode(', ', $assignments) . ' WHERE `id` = :id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function enqueueOutboxSync(Cart $cart, string $status, bool $immediate, int $debounceSeconds): void
    {
        if ($this->outboxService === null || !$this->tableExists(AppTier::shop()->coreTable('sync_outbox'))) {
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
            static fn(CartItem $item): array => [
                $item->itemType,
                $item->productId,
                $item->variantId,
                $item->serviceId,
                $item->quantity,
                $item->totalGross,
            ],
            $cart->items
        );

        $encoded = json_encode([
            'id'     => $cart->id,
            'uid'    => $cart->userId,
            'status' => $status,
            'cur'    => $cart->currency,
            'gross'  => $cart->totalGross,
            'items'  => $itemsFingerprint,
        ]);

        return hash('sha256', is_string($encoded) ? $encoded : (string) $cart->id);
    }

    private function tableExists(string $table): bool
    {
        if ($this->pdo === null) {
            return false;
        }
        if ((string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            return true;
        }

        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name LIMIT 1"
        );
        $stmt->execute([':name' => $table]);

        return $stmt->fetchColumn() !== false;
    }

    private function hasSyncedCrmLinkOrEmail(int $cartId): bool
    {
        $shopPrefix = AppTier::shop()->prefix();
        if ($this->pdo === null || !$this->tableExists(AppTier::shop()->moduleTable('cart'))) {
            return false;
        }
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM `{$shopPrefix}mod_cart_records` WHERE `id` = :id "
            . "AND (`crm_cart_id` > 0 OR (`customer_email` IS NOT NULL AND `customer_email` <> '')) LIMIT 1"
        );
        $stmt->execute([':id' => $cartId]);

        return $stmt->fetchColumn() !== false;
    }

    private function nullableTrimmed(mixed $value, int $maxLength): ?string
    {
        $str = trim((string) ($value ?? ''));

        return $str !== '' ? mb_substr($str, 0, $maxLength) : null;
    }
}
