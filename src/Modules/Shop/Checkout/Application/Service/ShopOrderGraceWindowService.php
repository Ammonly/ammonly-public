<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Security\Tier\Policy\StorefrontViewAccessPolicy;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Post-Purchase 2.0 service:
 * - Cookie-independent `/shop/order-tracking` verification (`order_number` + HMAC token or buyer email)
 * - Configurable Grace Window (`shop.order_grace_window_minutes`): self-service shipping address / locker / NIP
 *   correction + 1-click add forgotten accessory with `0.00` extra shipping before fulfillment begins.
 */
final readonly class ShopOrderGraceWindowService
{
    public const int GRACE_MINUTES = 20;
    private SqlShopCheckoutLogisticsRepository $repository;
    private SqlShopShippingAndPaymentMethodRepository $methodRepository;
    private StorefrontConfigService $configService;

    public function __construct(
        private PDO $pdo,
        private string $signingSecret = '',
        ?SqlShopCheckoutLogisticsRepository $repository = null,
        private ?ShopSyncOutboxService $outboxService = null,
        ?SqlShopShippingAndPaymentMethodRepository $methodRepository = null,
        ?StorefrontConfigService $configService = null
    ) {
        $this->repository = $repository ?? new SqlShopCheckoutLogisticsRepository($pdo);
        $this->methodRepository = $methodRepository ?? new SqlShopShippingAndPaymentMethodRepository($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
    }

    public function generateTrackingToken(string $orderNumber, string $buyerEmail): string
    {
        $payload = strtoupper(trim($orderNumber)) . '|' . strtolower(trim($buyerEmail));

        return hash_hmac('sha256', $payload, $this->resolveSecret());
    }

    /**
     * Resolves order for cookie-independent tracking by `(order_number + token)` OR `(order_number + email)`.
     *
     * @return ?array<string, mixed>
     */
    public function findTrackedOrder(string $orderNumber, string $token = '', string $email = ''): ?array
    {
        $cleanNo = strtoupper(trim($orderNumber));
        $row = $this->repository->findTrackedOrderByNumber($cleanNo);
        if ($row === null) {
            return null;
        }

        $shipAddr = JsonArrayHelper::decode((string) ($row['shipping_address'] ?? '{}'));
        $ownerEmail = strtolower(trim((string) ($row['contact_email'] ?? ($shipAddr['email'] ?? ''))));
        $expectedToken = $this->generateTrackingToken($cleanNo, $ownerEmail);
        $tokenOk = $token !== '' && hash_equals($expectedToken, trim($token));
        $emailOk = $email !== '' && $ownerEmail !== '' && hash_equals($ownerEmail, strtolower(trim($email)));
        if (!$tokenOk && !$emailOk) {
            return null;
        }

        $totalGross = round((float) ($row['total_gross'] ?? 0.0), 2);
        $paidCol = isset($row['paid_amount_gross']) ? round((float) $row['paid_amount_gross'], 2) : 0.0;
        $effectivePaid = (string) ($row['payment_status'] ?? '') === 'paid' && $paidCol <= 0.0
            ? $totalGross
            : $paidCol;
        $row['paid_amount_gross'] = $effectivePaid;
        $row['surcharge_due_gross'] = (string) ($row['payment_status'] ?? '') === 'paid'
            ? 0.0
            : max(0.0, round($totalGross - $effectivePaid, 2));
        $row['grace_eligible'] = $tokenOk && $this->isRowWithinGraceWindow($row);
        $row['grace_window_minutes'] = $this->configService->orderGraceWindowMinutes();
        $row['tracking_token'] = $tokenOk ? $expectedToken : null;
        $row['carrier_url'] = $this->methodRepository->resolveTrackingUrl(
            isset($row['carrier_url']) ? (string) $row['carrier_url'] : null,
            isset($row['shipping_method']) ? (string) $row['shipping_method'] : null,
            isset($row['tracking_number']) ? (string) $row['tracking_number'] : null
        );
        $row['items'] = $this->repository->fetchTrackedOrderItems((int) $row['id']);

        return $tokenOk ? $row : $this->maskTrackedOrderPii($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function maskTrackedOrderPii(array $row): array
    {
        $row['billing_address'] = '{}';
        $row['shipping_address'] = '{}';
        $row['contact_email'] = null;
        $row['customer_note'] = null;
        $row['payment_transaction_id'] = null;

        return $row;
    }

    /** @param array<string, mixed> $orderRow */
    public function isRowWithinGraceWindow(array $orderRow, ?DateTimeImmutable $now = null): bool
    {
        $status = (string) ($orderRow['status'] ?? '');
        if (!in_array($status, ['new', 'confirmed', 'paid'], true)) {
            return false;
        }
        $createdRaw = (string) ($orderRow['created_at'] ?? '');
        if ($createdRaw === '') {
            return false;
        }
        $createdAt = new DateTimeImmutable($createdRaw);
        $refNow = $now ?? new DateTimeImmutable();
        $graceSeconds = $this->configService->orderGraceWindowMinutes() * 60;

        return ($refNow->getTimestamp() - $createdAt->getTimestamp()) <= $graceSeconds;
    }

    /**
     * Self-service correction of shipping address / locker / B2B NIP within the configured Grace Window.
     *
     * @param array<string, string> $patch
     */
    public function updateAddressInGraceWindow(string $orderNumber, string $trackingToken, array $patch): void
    {
        $order = trim($trackingToken) !== '' ? $this->findTrackedOrder($orderNumber, $trackingToken, '') : null;
        if ($order === null || empty($order['grace_eligible'])) {
            throw new InvalidArgumentException('The self-service order modification window has closed.');
        }

        $shipping = JsonArrayHelper::decode((string) $order['shipping_address']);
        $billing = JsonArrayHelper::decode((string) $order['billing_address']);
        foreach (['street', 'postal_code', 'city', 'paczkomat_code'] as $field) {
            if (isset($patch[$field]) && trim($patch[$field]) !== '') {
                $shipping[$field] = ShopInputSanitizer::sanitizeText($patch[$field], 128);
            }
        }
        if (isset($patch['vat_id']) && trim($patch['vat_id']) !== '') {
            $cleanVat = strtoupper((string) preg_replace('/[^a-zA-Z0-9]/', '', $patch['vat_id']));
            $this->assertValidPolishNipIfApplicable($cleanVat);
            $billing['vat_id'] = $cleanVat;
        }
        if (isset($patch['company_name']) && trim($patch['company_name']) !== '') {
            $billing['company_name'] = ShopInputSanitizer::sanitizeText($patch['company_name'], 255);
        }

        $orderId = (int) $order['id'];
        $this->repository->updateOrderAddresses(
            $orderId,
            (string) json_encode($shipping, JSON_UNESCAPED_UNICODE),
            (string) json_encode($billing, JSON_UNESCAPED_UNICODE)
        );
        $this->outboxService?->enqueueImmediateSync('shop_orders', $orderId, 'update');
    }

    /**
     * Appends a forgotten accessory item to the same order with `0.00` extra shipping within the Grace Window.
     */
    public function appendAccessoryInGraceWindow(
        string $orderNumber,
        string $trackingToken,
        int $productId,
        int $quantity = 1
    ): void {
        $order = trim($trackingToken) !== '' ? $this->findTrackedOrder($orderNumber, $trackingToken, '') : null;
        if ($order === null || empty($order['grace_eligible'])) {
            throw new InvalidArgumentException('The self-service order add-on window has closed.');
        }

        $orderId = (int) $order['id'];
        $qty = max(1, min(20, $quantity));
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->executeLockedAccessoryAppend($order, $orderId, $productId, $qty);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->outboxService?->enqueueImmediateSync('shop_orders', $orderId, 'update');
    }

    /** @param array<string, mixed> $order */
    private function executeLockedAccessoryAppend(array $order, int $orderId, int $productId, int $qty): void
    {
        $locked = $this->repository->lockOrderForGraceUpdate($orderId);
        if ($locked === null) {
            throw new InvalidArgumentException('The self-service order add-on window has closed.');
        }
        $order = array_merge($order, $locked);
        $prod = $this->repository->findAvailableAccessoryProduct($productId);
        if ($prod === null || !$this->isAccessoryPermittedForOrder($prod, $order, $qty)) {
            throw new InvalidArgumentException('Selected accessory product is unavailable.');
        }
        $this->assertLockerCapacityNotExceeded($order, $prod, $qty);
        $unitNet = round((float) $prod['sales_price_net'], 2);
        $effTax = $this->resolveEffectiveOrderTaxRate($order, (float) $prod['tax_rate']);
        $unitGross = abs($effTax - (float) $prod['tax_rate']) < 0.01
            ? round((float) $prod['sales_price_gross'], 2)
            : round($unitNet * (1.0 + ($effTax / 100.0)), 2);
        $lineGross = round($unitGross * $qty, 2);
        $lineNet = round($unitNet * $qty, 2);
        $b2bCompId = $this->assertAndResolveB2bGraceAddonPolicy($order, $lineGross);
        $wasPaid = (string) ($order['payment_status'] ?? '') === 'paid';
        $priorPaid = (float) ($order['paid_amount_gross'] ?? 0.0);
        if ($wasPaid && $priorPaid <= 0.0) {
            $priorPaid = round((float) ($order['total_gross'] ?? 0.0), 2);
        }
        $this->repository->appendOrderItemAndAdjustTotals(
            $orderId,
            [
                ':oid' => $orderId, ':pid' => (int) $prod['id'], ':sku' => $prod['sku'],
                ':nm' => (string) $prod['product_name'], ':net' => $unitNet, ':gr' => $unitGross,
                ':tax' => $effTax, ':qty' => $qty, ':tot' => $lineGross,
            ],
            ['net' => $lineNet, 'tax' => round($lineGross - $lineNet, 2), 'gross' => $lineGross],
            $wasPaid && $lineGross > 0.0, $priorPaid, $b2bCompId
        );
    }

    /** @param array<string, mixed> $order */
    private function assertAndResolveB2bGraceAddonPolicy(array $order, float $lineGross): ?int
    {
        if ((string) ($order['order_type'] ?? 'b2c') !== 'b2b' || $lineGross <= 0.0) {
            return null;
        }
        $userId = (int) ($order['user_id'] ?? 0);
        $isDeferred = in_array(
            (string) ($order['payment_method'] ?? ''), ['deferred_invoice', 'b2b_deferred', 'trade_credit'], true
        );
        if ($userId <= 0) {
            $compId = (int) ($order['company_id'] ?? 0);
            if ($isDeferred && $compId <= 0) {
                throw new InvalidArgumentException('Deferred B2B add-on requires a verified company account.');
            }
            return $isDeferred ? $compId : null;
        }
        $newTotalGross = round((float) ($order['total_gross'] ?? 0.0) + $lineGross, 2);
        $corpPolicy = new \App\Modules\Shop\Cart\Application\Service\ShopB2bCorporatePolicyService($this->pdo);
        $status = $corpPolicy->evaluateCorporateStatus($userId, $newTotalGross);
        if ($status['requires_approval']) {
            throw new InvalidArgumentException('Order total exceeds your B2B spend limit and requires approval.');
        }
        $fallbackCompId = (int) ($order['company_id'] ?? 0);
        $resolvedCompId = $status['company_id'] ?? ($fallbackCompId > 0 ? $fallbackCompId : null);
        if ($isDeferred && ($resolvedCompId === null || $resolvedCompId <= 0)) {
            throw new InvalidArgumentException('Deferred B2B add-on requires a verified company account.');
        }

        return $isDeferred ? $resolvedCompId : null;
    }

    /**
     * @param array<string, mixed> $prod
     * @param array<string, mixed> $order
     */
    private function isAccessoryPermittedForOrder(array $prod, array $order, int $qty): bool
    {
        $hasStock = empty($prod['is_digital_or_custom'])
            && (!array_key_exists('stock_quantity', $prod)
                || $prod['stock_quantity'] === null
                || (int) $prod['stock_quantity'] >= $qty);
        $today = (new DateTimeImmutable())->format('Y-m-d');
        $start = trim((string) ($prod['sale_start_date'] ?? ''));
        $end = trim((string) ($prod['sale_end_date'] ?? ''));
        if (!$hasStock || ($start !== '' && $start > $today) || ($end !== '' && $end < $today)) {
            return false;
        }
        $access = strtolower(trim((string) ($prod['view_access'] ?? 'guest')));
        $isB2b = (string) ($order['order_type'] ?? 'b2c') === 'b2b';
        $isAuth = !empty($order['user_id']);
        if (($access === 'b2b_only' && !$isB2b) || ($access === 'registered' && !$isAuth)) {
            return false;
        }

        return $this->isAccessoryCategoryAccessible(isset($prod['category_id']) ? (int) $prod['category_id'] : 0, [
            'is_authenticated' => $isAuth,
            'user_id'          => $isAuth ? (int) $order['user_id'] : null,
            'is_b2b'           => $isB2b,
            'account_type'     => $isB2b ? 'b2b' : 'b2c',
        ]);
    }

    /** @param array<string, mixed> $visitorCtx */
    private function isAccessoryCategoryAccessible(int $categoryId, array $visitorCtx): bool
    {
        $catCols = SqlTableSchemaHelper::getTableColumns($this->pdo, 's_mod_categories_records');
        if ($categoryId <= 0 || $catCols === []) {
            return true;
        }
        $policy = new StorefrontViewAccessPolicy();
        $cursorId = $categoryId;
        $visited = [];
        while ($cursorId > 0 && !isset($visited[$cursorId])) {
            $visited[$cursorId] = true;
            $stmt = $this->pdo->prepare(
                'SELECT `parent_id`, `is_active`, `special_access`, `view_access`, `owner`, `co_owners` '
                . 'FROM `s_mod_categories_records` WHERE `id` = :id LIMIT 1'
            );
            $stmt->execute([':id' => $cursorId]);
            $cat = $stmt->fetch(PDO::FETCH_ASSOC);
            $allowed = is_array($cat)
                && (int) ($cat['is_active'] ?? 1) === 1
                && (int) ($cat['special_access'] ?? 1) === 1
                && $policy->canAccess((string) ($cat['view_access'] ?? 'guest'), $visitorCtx, $cat);
            if (!$allowed) {
                return false;
            }
            $cursorId = !empty($cat['parent_id']) ? (int) $cat['parent_id'] : 0;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $prod
     */
    private function assertLockerCapacityNotExceeded(array $order, array $prod, int $qty): void
    {
        $methodCode = strtolower((string) ($order['shipping_method'] ?? ''));
        $methodMeta = $this->methodRepository->findShippingMethodByCode($methodCode);
        $isLocker = (is_array($methodMeta) && ($methodMeta['delivery_type'] ?? '') === 'locker')
            || str_contains($methodCode, 'paczkomat')
            || str_contains($methodCode, 'inpost');
        if (!$isLocker) {
            return;
        }
        $maxWeight = $this->methodRepository->resolveLockerMaxWeightKg($methodCode ?: 'paczkomat');
        $pSize = strtolower(trim((string) ($prod['parcel_size'] ?? 'B')));
        $existingWeight = $this->repository->sumOrderItemsWeightKg((int) ($order['id'] ?? 0));
        $addedWeight = ((float) ($prod['weight_kg'] ?? 0.0)) * $qty;
        if ($pSize === 'none' || $pSize === 'oversize' || ($existingWeight + $addedWeight) > $maxWeight) {
            throw new InvalidArgumentException('Selected item exceeds parcel locker dimensions or weight limit.');
        }
    }

    /** @param array<string, mixed> $order */
    private function resolveEffectiveOrderTaxRate(array $order, float $productTaxRate): float
    {
        $orderNet = (float) ($order['total_net'] ?? 0.0);
        $orderTax = (float) ($order['total_tax'] ?? 0.0);
        if ($orderNet > 0.0 && $orderTax <= 0.001) {
            return 0.0;
        }

        return $productTaxRate;
    }

    private function assertValidPolishNipIfApplicable(string $cleanVat): void
    {
        $digits = str_starts_with($cleanVat, 'PL') ? substr($cleanVat, 2) : $cleanVat;
        if (preg_match('/^\d{10}$/', $digits) !== 1) {
            return;
        }
        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int) $digits[$i]) * $weights[$i];
        }
        if (($sum % 11) === 10 || ($sum % 11) !== (int) $digits[9]) {
            throw new InvalidArgumentException('Invalid Polish NIP checksum.');
        }
    }

    private function resolveSecret(): string
    {
        return $this->signingSecret !== '' ? $this->signingSecret : AppSecretKeyResolver::resolveDomainSigningKey(
            'ammonly-shop-order-tracking-v1', ['AMMONLY_SHOP_ORDER_ACCESS_KEY'], null,
            'Order tracking signing key is missing.', ['GATEKEEPER_SECRET']
        );
    }
}
