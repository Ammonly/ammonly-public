<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Core\Sync\Application\Service\ShopSyncOutboxService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Checkout\Domain\Exception\ShopCheckoutException;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopOrderPaymentLedgerRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Rule-based Checkout 2.0 logistics matrix (`parcel_size` `none`/`A`/`B`/`C` + DB `max_weight_kg` locker limit),
 * `cart_hash` concurrency guard, and HMAC-verified payment gateway webhook processor.
 */
final readonly class ShopShippingMatrixAndPaymentService
{
    private const array PARCEL_RANK = ['A' => 1, 'B' => 2, 'C' => 3];
    private SqlShopCheckoutLogisticsRepository $repository;
    private ShopSyncOutboxService $outbox;
    private SqlShopShippingAndPaymentMethodRepository $methodRepository;
    private StorefrontConfigService $configService;
    private SqlShopOrderPaymentLedgerRepository $paymentLedger;

    public function __construct(
        private PDO $pdo,
        private string $webhookSecret = '',
        ?SqlShopCheckoutLogisticsRepository $repository = null,
        ?ShopSyncOutboxService $outboxService = null,
        ?SqlShopShippingAndPaymentMethodRepository $methodRepository = null,
        ?StorefrontConfigService $configService = null
    ) {
        $this->repository = $repository ?? new SqlShopCheckoutLogisticsRepository($pdo);
        $this->outbox = $outboxService ?? new ShopSyncOutboxService(
            new \App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository($pdo)
        );
        $this->methodRepository = $methodRepository ?? new SqlShopShippingAndPaymentMethodRepository($pdo);
        $this->configService = $configService ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
        $this->paymentLedger = new SqlShopOrderPaymentLedgerRepository($pdo);
    }

    /**
     * Evaluates cart physical dimensions/weights from `s_mod_products_records` against
     * `s_mod_shipping_methods_records` to determine locker eligibility, cabinet rate, and ETA.
     *
     * @return array{
     *   locker_eligible: bool,
     *   max_parcel_size: string,
     *   total_weight_kg: float,
     *   locker_price_gross: float,
     *   estimated_delivery_date: string,
     *   cart_hash: string
     * }
     */
    public function evaluateCartLogistics(Cart $cart, ?DateTimeImmutable $now = null): array
    {
        [$totalWeight, $lockerEligible, $maxRank] = $this->summarizeCartProductLogistics($cart);
        $maxLockerWeight = $this->methodRepository->resolveLockerMaxWeightKg();
        if ($maxLockerWeight > 0.0 && $totalWeight > $maxLockerWeight) {
            $lockerEligible = false;
        }
        $sizeCode = match ($maxRank > 0 ? $maxRank : 2) {
            1       => 'A',
            3       => 'C',
            default => 'B',
        };
        $lockerCode = $this->resolvePrimaryLockerCode();
        $lockerPrice = $this->methodRepository->resolveCabinetPrice($lockerCode, $sizeCode);

        return [
            'locker_eligible'         => $lockerEligible,
            'max_parcel_size'         => $lockerEligible ? $sizeCode : 'none',
            'total_weight_kg'         => round($totalWeight, 3),
            'locker_price_gross'      => $lockerPrice,
            'estimated_delivery_date' => $this->resolveEstimatedDeliveryDate($now),
            'cart_hash'               => $this->computeCartHash($cart),
        ];
    }

    /** @return array{0: float, 1: bool, 2: int} */
    private function summarizeCartProductLogistics(Cart $cart): array
    {
        if (!$this->repository->hasProductParcelSizeColumn()) {
            return [0.0, true, 0];
        }
        $productIds = [];
        foreach ($cart->items as $item) {
            if ($item->itemType === 'product' && $item->productId !== null) {
                $productIds[] = (int) $item->productId;
            }
        }
        $map = $this->repository->fetchProductsWeightAndParcelSizes($productIds);
        $totalWeight = 0.0;
        $lockerEligible = true;
        $maxRank = 0;
        foreach ($cart->items as $item) {
            if ($item->itemType !== 'product' || $item->productId === null) {
                continue;
            }
            [$weight, $pSize] = $map[(int) $item->productId] ?? [0.0, 'b'];
            $totalWeight += $weight * $item->quantity;
            if ($pSize === 'none' || $pSize === 'oversize') {
                $lockerEligible = false;
            } else {
                $maxRank = max($maxRank, self::PARCEL_RANK[strtoupper($pSize)] ?? 2);
            }
        }

        return [$totalWeight, $lockerEligible, $maxRank];
    }

    private function resolvePrimaryLockerCode(): string
    {
        foreach ($this->methodRepository->findActiveShippingMethods(true) as $candidate) {
            if (($candidate['delivery_type'] ?? '') === 'locker') {
                return (string) ($candidate['code'] ?? '');
            }
        }

        return '';
    }

    public function computeCartHash(Cart $cart): string
    {
        $parts = [];
        foreach ($cart->items as $i) {
            $parts[] = sprintf(
                '%s:%d:%d:%d:%d:%.2f',
                $i->itemType,
                (int) ($i->productId ?? 0),
                (int) ($i->variantId ?? 0),
                (int) ($i->serviceId ?? 0),
                $i->quantity,
                $i->unitPriceGross
            );
        }
        sort($parts);

        return hash('sha256', $cart->currency . '|' . implode(';', $parts));
    }

    public function signPaymentWebhook(
        string $orderNumber,
        string $paymentStatus,
        string $transactionId,
        float $amountGross
    ): string {
        $payload = sprintf(
            '%s|%s|%s|%.2f',
            trim($orderNumber),
            strtolower(trim($paymentStatus)),
            trim($transactionId),
            round($amountGross, 2)
        );

        return hash_hmac('sha256', $payload, $this->resolveWebhookSecret());
    }

    /**
     * Verifies HMAC-SHA256 webhook signature and marks order as paid idempotently. A transaction id settles an
     * order once: a re-delivered notification never pays a later Grace Window surcharge.
     *
     * @return array{order_number: string, payment_status: string, idempotent: bool}
     */
    public function processPaymentWebhook(
        string $orderNumber,
        string $paymentStatus,
        string $transactionId,
        float $amountGross,
        string $signature
    ): array {
        $expected = $this->signPaymentWebhook($orderNumber, $paymentStatus, $transactionId, $amountGross);
        if ($signature === '' || !hash_equals($expected, trim($signature))) {
            throw new InvalidArgumentException('Invalid payment webhook HMAC signature.');
        }

        $normStatus = strtolower(trim($paymentStatus));
        [$row, $idempotent, $updatedToPaid] = $this->applyWebhookStateInTransaction(
            trim($orderNumber), $normStatus, $transactionId, $amountGross
        );
        if ($updatedToPaid) {
            $this->dispatchPaidOrderSideEffects((int) $row['id'], $orderNumber, $row);
        }
        $payStatus = $idempotent ? strtolower((string) ($row['payment_status'] ?? '')) : $normStatus;

        return ['order_number' => $orderNumber, 'payment_status' => $payStatus, 'idempotent' => $idempotent];
    }

    /** @return array{0: array<string, mixed>, 1: bool, 2: bool} */
    private function applyWebhookStateInTransaction(
        string $orderNumber, string $normStatus, string $transactionId, float $amountGross
    ): array {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = $this->repository->findOrderPaymentState($orderNumber, forUpdate: true);
            if ($row === null) {
                throw new InvalidArgumentException('Order not found for webhook notification.');
            }
            $orderStatus = strtolower((string) ($row['status'] ?? ''));
            $currentPayStatus = strtolower((string) ($row['payment_status'] ?? ''));
            if (in_array($orderStatus, ['cancelled', 'returned'], true) || $currentPayStatus === 'refunded') {
                throw new InvalidArgumentException('Cannot apply payment webhook to cancelled or refunded order.');
            }
            $updatedToPaid = false;
            $idempotent = $currentPayStatus === 'paid'
                || ($normStatus === 'paid' && $this->paymentLedger->isAlreadySettled($row, $transactionId));
            if (!$idempotent) {
                $updatedToPaid = $this->applyWebhookTransition($row, $normStatus, $transactionId, $amountGross);
            }
            if ($ownTx) {
                $this->pdo->commit();
            }

            return [$row, $idempotent, $updatedToPaid];
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $row */
    private function applyWebhookTransition(
        array $row, string $normStatus, string $transactionId, float $amountGross
    ): bool {
        $orderId = (int) $row['id'];
        if ($normStatus === 'paid') {
            $priorPaid = max(
                max(0.0, (float) ($row['ewallet_used_gross'] ?? 0.0)),
                max(0.0, (float) ($row['paid_amount_gross'] ?? 0.0))
            );
            $expectedDue = max(0.0, round((float) $row['total_gross'] - $priorPaid, 2));
            if ($expectedDue > round($amountGross, 2) + 0.01) {
                throw new InvalidArgumentException('Paid webhook amount is lower than order gross total.');
            }
            $newPaidGross = min((float) $row['total_gross'], round($priorPaid + $amountGross, 2));

            return $this->repository->markOrderPaid($orderId, $transactionId, $newPaidGross)
                && $this->paymentLedger->recordSettlement($orderId, $transactionId, $amountGross);
        }
        if ($normStatus === 'failed') {
            $this->repository->markOrderPaymentFailed($orderId);
        }

        return false;
    }

    /** @param array<string, mixed> $row */
    private function dispatchPaidOrderSideEffects(int $orderId, string $orderNumber, array $row): void
    {
        $this->outbox->enqueueImmediateSync('shop_order', $orderId, 'update');
        (new \App\Modules\Shop\Customer\Application\Service\ShopPortalErpBridgeService($this->pdo))
            ->provisionPaidOrderDigitalDeliveries($orderId, $this->pdo);
        $billing = \App\Shared\Utils\JsonArrayHelper::decode((string) ($row['billing_address'] ?? '{}'));
        $buyerEmail = trim((string) ($billing['email'] ?? ''));
        if ($buyerEmail !== '') {
            (new \App\Modules\Shop\Application\Service\ShopTransactionalMailerService($this->pdo))
                ->sendTemplate('SHOP_ORDER_PAID', $buyerEmail, '', ['order_number' => $orderNumber]);
        }
    }

    public function resolveEstimatedDeliveryDate(
        ?DateTimeImmutable $now = null,
        string $shippingMethod = ''
    ): string {
        $base = $now ?? new DateTimeImmutable('now');
        $cutoff = $this->configService->shippingCutoffInfo($base);
        $method = $shippingMethod !== ''
            ? $this->methodRepository->findShippingMethodByCode($shippingMethod)
            : ($this->methodRepository->findActiveShippingMethods(true)[0] ?? null);
        $leadTimeDays = is_array($method)
            ? (int) ($method['estimated_days'] ?? $method['lead_time_days'] ?? 2)
            : 2;
        if ($leadTimeDays <= 0) {
            return $base->format('Y-m-d');
        }
        $daysToAdd = !empty($cutoff['same_day_eligible']) ? max(1, $leadTimeDays - 1) : $leadTimeDays;
        $cursor = $base;
        $added = 0;
        while ($added < $daysToAdd) {
            $cursor = $cursor->modify('+1 day');
            if ((int) $cursor->format('N') <= 5) {
                $added++;
            }
        }

        return $cursor->format('Y-m-d');
    }

    /** @param array<string, mixed> $formData */
    public function resolveEffectiveShippingMethod(bool $hasPhysical, array $formData): string
    {
        if (!$hasPhysical) {
            return 'electronic';
        }
        $defaultPhysical = (string) ($this->methodRepository->findActiveShippingMethods(true)[0]['code'] ?? '');
        $rawShip = strtolower(trim((string) ($formData['shipping_method'] ?? '')));

        return ($rawShip === '' || $rawShip === 'electronic') ? $defaultPhysical : $rawShip;
    }

    /**
     * @param array<string, mixed> $cust
     * @param array<string, mixed> $logistics
     * @return array<string, mixed>
     */
    public function assertValidShippingSelection(
        bool $hasPhysical,
        string $shippingMethod,
        array $cust,
        array $logistics
    ): array {
        $meta = $this->methodRepository->findShippingMethodByCode($shippingMethod);
        if ($meta === null) {
            throw new InvalidArgumentException('Selected shipping method is currently unavailable.');
        }
        if (!$hasPhysical) {
            return $meta;
        }
        $destCountry = trim((string) ($cust['country'] ?? ''));
        if ($destCountry !== '' && !$this->methodRepository->isShippingMethodAllowedForCountry(
            $meta, $destCountry, $this->configService->shippableCountries()
        )) {
            throw new InvalidArgumentException(
                'Selected shipping method is not available for the destination country.'
            );
        }
        if (($meta['delivery_type'] ?? '') === 'locker') {
            if (empty($cust['cleanData']['locker_code'])) {
                throw new InvalidArgumentException('Parcel Locker code is required for locker delivery.');
            }
            if (empty($logistics['locker_eligible'])) {
                throw new InvalidArgumentException('Cart items exceed parcel locker size or weight limits.');
            }
        }

        return $meta;
    }

    /** @return array<string, mixed> */
    public function assertAndResolvePaymentMethod(string $code, string $orderType, float $cartGross): array
    {
        $meta = $this->methodRepository->findPaymentMethodByCode($code);
        if ($meta === null) {
            throw new InvalidArgumentException('Selected payment method is currently unavailable.');
        }
        $allowedType = (string) ($meta['allowed_order_types'] ?? 'all');
        if ($allowedType !== 'all' && $allowedType !== $orderType) {
            throw new ShopCheckoutException('Selected payment method is not permitted for this customer type.');
        }
        $this->assertPaymentOrderBounds($meta, $cartGross);

        return $meta;
    }

    /** @param array<string, mixed> $meta */
    public function assertPaymentOrderBounds(array $meta, float $orderGross): void
    {
        $min = (float) ($meta['min_order_gross'] ?? 0.0);
        $max = $meta['max_order_gross'] ?? null;
        if ($orderGross < $min || ($max !== null && $orderGross > (float) $max)) {
            throw new ShopCheckoutException('Selected payment method is not available for this order total.');
        }
    }

    private function resolveWebhookSecret(): string
    {
        if ($this->webhookSecret !== '') {
            return $this->webhookSecret;
        }

        return AppSecretKeyResolver::resolveDomainSigningKey(
            'ammonly-shop-payment-webhook-v1',
            ['AMMONLY_SHOP_WEBHOOK_SECRET'],
            null,
            'Shop payment webhook signing key is missing.',
            ['GATEKEEPER_SECRET']
        );
    }
}
