<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Customer\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopCheckoutLogisticsRepository;
use App\Modules\Shop\Customer\Infrastructure\Repository\SqlShopAftersalesExtendedRepository;
use App\Shared\Utils\JsonArrayHelper;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Implements the EU Directive 2023/2673 (Art. 11a) mandatory 2-Step Electronic Contract Withdrawal
 * ("Withdraw from contract here" -> "Confirm contract withdrawal") for guests and logged-in consumers,
 * producing an immutable durable-medium record, cumulative quantity guard, and signed PDF statement token.
 */
final readonly class ShopElectronicWithdrawalService
{
    private const int STATUTORY_WITHDRAWAL_DAYS = 14;
    private SqlShopAftersalesExtendedRepository $repository;

    /**
     * @param ?Closure(array<string, mixed>): void $confirmationNotifier
     */
    public function __construct(
        private PDO $pdo,
        ?SqlShopAftersalesExtendedRepository $repository = null,
        private ?Closure $confirmationNotifier = null
    ) {
        $this->repository = $repository ?? new SqlShopAftersalesExtendedRepository($pdo);
    }

    /**
     * Step 1: Validates consumer order eligibility and generates a signed Step-2 review context.
     *
     * @param list<int> $selectedOrderItemIds
     * @return array<string, mixed>
     */
    public function prepareWithdrawalReview(
        string $orderNumber,
        string $buyerEmail,
        array $selectedOrderItemIds = [],
        ?int $customerId = null
    ): array {
        $order = $this->findAndAuthorizeConsumerOrder($orderNumber, $buyerEmail, $customerId);
        $orderId = (int) $order['id'];
        $items = $this->repository->fetchOrderItemsForWithdrawal($orderId);
        if ($items === []) {
            throw new InvalidArgumentException('No eligible items found on this order.');
        }

        $returnedMap = $this->repository->sumActiveReturnedQuantitiesByOrder($orderId);
        $selectedSet = array_values(array_filter(
            array_map('intval', $selectedOrderItemIds),
            static fn(int $id): bool => $id > 0
        ));

        [$chosenItems, $totalRefundGross, $anyRemaining] = $this->selectRemainingWithdrawalItems(
            $items,
            $returnedMap,
            $selectedSet,
            $order
        );
        if (!$anyRemaining) {
            throw new InvalidArgumentException('All items on this order have already been withdrawn or returned.');
        }
        if ($chosenItems === []) {
            throw new InvalidArgumentException('Select at least one item to withdraw from contract.');
        }

        $normEmail = strtolower(trim($buyerEmail));
        $stepToken = $this->signToken('step2|' . $order['order_number'] . '|' . $normEmail);

        $baseCurrency = (new StorefrontCurrencyService($this->pdo))->resolveBaseCurrencyCode();

        return [
            'order_id'           => $orderId,
            'order_number'       => (string) $order['order_number'],
            'currency'           => (string) ($order['currency'] ?? $baseCurrency),
            'buyer_email'        => $normEmail,
            'buyer_name'         => $this->extractBuyerName($order),
            'items'              => $chosenItems,
            'total_refund_gross' => round($totalRefundGross, 2),
            'step_token'         => $stepToken,
        ];
    }

    /**
     * Step 2: Confirms the electronic contract withdrawal after explicit consumer review,
     * persists the durable-medium timestamp (`confirmed_at`), and issues a signed PDF token.
     *
     * @param list<int> $selectedOrderItemIds
     * @return array<string, mixed>
     */
    public function confirmWithdrawal(
        string $orderNumber,
        string $buyerEmail,
        string $stepToken,
        array $selectedOrderItemIds = [],
        ?string $iban = null,
        ?string $reason = null,
        ?int $customerId = null
    ): array {
        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $preOrder = $this->repository->findOrderByNumber(trim($orderNumber));
            if (is_array($preOrder) && !empty($preOrder['id'])) {
                $this->repository->lockOrderRow((int) $preOrder['id']);
            }
            $review = $this->prepareWithdrawalReview($orderNumber, $buyerEmail, $selectedOrderItemIds, $customerId);
            if (!hash_equals((string) $review['step_token'], trim($stepToken))) {
                throw new InvalidArgumentException('Invalid or expired withdrawal confirmation token.');
            }

            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            $returnNumber = SqlShopCheckoutLogisticsRepository::allocateDocumentNumber($this->pdo, 'returns');
            $pdfToken = $this->signToken('pdf|' . $returnNumber . '|' . $review['buyer_email']);
            $cleanIban = $iban !== null && trim($iban) !== ''
                ? substr((string) preg_replace('/[^A-Z0-9 ]/', '', strtoupper(trim($iban))), 0, 34)
                : null;
            $cleanReason = $reason !== null && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : null;

            $returnId = $this->repository->persistConfirmedWithdrawal([
                'return_number'      => $returnNumber,
                'order_id'           => (int) $review['order_id'],
                'customer_id'        => $customerId,
                'guest_email'        => (string) $review['buyer_email'],
                'access_token_hash'  => hash('sha256', $pdfToken),
                'iban'               => $cleanIban,
                'return_reason'      => $cleanReason,
                'total_refund_gross' => (float) $review['total_refund_gross'],
                'confirmed_at'       => $now,
            ], $review['items']);
            if ($ownTx) {
                $this->pdo->commit();
            }
        } catch (\Exception $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $receipt = [
            'return_id'          => $returnId,
            'return_number'      => $returnNumber,
            'order_number'       => $review['order_number'],
            'currency'           => $review['currency'],
            'buyer_email'        => $review['buyer_email'],
            'buyer_name'         => $review['buyer_name'],
            'items'              => $review['items'],
            'total_refund_gross' => $review['total_refund_gross'],
            'confirmed_at'       => $now,
            'pdf_token'          => $pdfToken,
            'pdf_url'            => sprintf(
                '/shop/withdrawal/%s/pdf?token=%s',
                rawurlencode($returnNumber),
                rawurlencode($pdfToken)
            ),
        ];

        if ($this->confirmationNotifier !== null) {
            ($this->confirmationNotifier)($receipt);
        }
        (new \App\Core\Sync\Application\Service\ShopSyncOutboxService(
            new \App\Core\Sync\Infrastructure\Repository\SqlShopSyncOutboxRepository($this->pdo),
            null,
            $this->pdo
        ))->enqueueImmediateSync('shop_return', $returnId, 'create');

        return $receipt;
    }

    /**
     * Resolves a confirmed withdrawal record by return number and signed durable-medium PDF token.
     *
     * @return array<string, mixed>|null
     */
    public function getWithdrawalForPdfToken(string $returnNumber, string $pdfToken): ?array
    {
        $bundle = trim($pdfToken) !== ''
            ? $this->repository->fetchReturnWithItemsByNumber(trim($returnNumber))
            : null;
        if ($bundle === null) {
            return null;
        }
        $row = $bundle['header'];
        $expectedHash = hash('sha256', trim($pdfToken));
        if (!hash_equals((string) ($row['access_token_hash'] ?? ''), $expectedHash)) {
            return null;
        }
        $billing = JsonArrayHelper::decode((string) ($row['billing_address'] ?? '{}'));
        $row['first_name'] = (string) ($billing['first_name'] ?? 'Consumer');
        $row['last_name'] = (string) ($billing['last_name'] ?? '');
        $row['email'] = (string) ($row['guest_email'] ?? ($billing['email'] ?? ''));
        $row['items'] = $bundle['items'];

        return $row;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<int, int>            $returnedMap
     * @param list<int>                  $selectedSet
     * @param array<string, mixed>       $order
     * @return array{0: list<array<string, mixed>>, 1: float, 2: bool}
     */
    private function selectRemainingWithdrawalItems(
        array $items,
        array $returnedMap,
        array $selectedSet,
        array $order
    ): array {
        $orderId = (int) ($order['id'] ?? 0);
        $itemsSubtotal = ShopOrderRefundCapCalculator::fetchOrderItemsSubtotalGross($this->pdo, $orderId);
        $remainingCap = ShopOrderRefundCapCalculator::resolveRemainingOrderRefundCap($this->pdo, $orderId, $order);
        $chosenItems = [];
        $totalRefundGross = 0.0;
        $anyRemaining = false;

        foreach ($items as $it) {
            $itemId = (int) $it['id'];
            $orderedQty = max(1, (int) ($it['quantity'] ?? 1));
            $remainingQty = $orderedQty - ($returnedMap[$itemId] ?? 0);
            if ($remainingQty <= 0) {
                continue;
            }
            $anyRemaining = true;
            if ($selectedSet !== [] && !in_array($itemId, $selectedSet, true)) {
                continue;
            }
            $unitGross = (float) ($it['unit_price_gross'] ?? 0.0);
            $prorated = ShopOrderRefundCapCalculator::computeProratedLineRefund(
                round($unitGross * $remainingQty, 2),
                $itemsSubtotal,
                $order
            );
            $lineRefund = ShopOrderRefundCapCalculator::clampLineRefundToCap($prorated, $remainingCap);
            $totalRefundGross += $lineRefund;
            $chosenItems[] = [
                'order_item_id'    => $itemId,
                'product_id'       => isset($it['product_id']) ? (int) $it['product_id'] : null,
                'variant_id'       => isset($it['variant_id']) ? (int) $it['variant_id'] : null,
                'product_name'     => (string) ($it['name'] ?? ''),
                'sku'              => (string) ($it['sku'] ?? ''),
                'quantity'         => $remainingQty,
                'unit_price_gross' => $unitGross,
                'refund_gross'     => $lineRefund,
            ];
        }

        return [$chosenItems, $totalRefundGross, $anyRemaining];
    }

    /** @return array<string, mixed> */
    private function findAndAuthorizeConsumerOrder(string $orderNumber, string $buyerEmail, ?int $customerId): array
    {
        $cleanNo = trim($orderNumber);
        $cleanEmail = strtolower(trim($buyerEmail));
        if ($cleanNo === '' || $cleanEmail === '') {
            throw new InvalidArgumentException('Order number and buyer email address are required.');
        }
        $order = $this->repository->findOrderByNumber($cleanNo);
        $billing = is_array($order) ? JsonArrayHelper::decode((string) ($order['billing_address'] ?? '{}')) : [];
        $orderEmail = strtolower(trim((string) ($billing['email'] ?? '')));
        $ownerMatch = is_array($order) && $customerId !== null && (int) ($order['user_id'] ?? 0) === $customerId;
        if (!is_array($order) || (!$ownerMatch && ($orderEmail === '' || !hash_equals($orderEmail, $cleanEmail)))) {
            throw new InvalidArgumentException('Order could not be verified with the provided details.');
        }
        if (($order['order_type'] ?? 'b2c') === 'b2b' && !empty($billing['vat_id'])) {
            throw new InvalidArgumentException('Statutory consumer withdrawal applies to consumer purchases.');
        }
        $status = strtolower(trim((string) ($order['status'] ?? '')));
        if ($status === 'cancelled') {
            throw new InvalidArgumentException('This order has already been cancelled.');
        }
        $payStatus = strtolower(trim((string) ($order['payment_status'] ?? '')));
        if (array_key_exists('payment_status', $order) && $payStatus !== 'paid') {
            throw new InvalidArgumentException('Only paid orders are eligible for electronic contract withdrawal.');
        }
        $this->assertWithinStatutoryWithdrawalWindow($order, $status);

        return $order;
    }

    /** @param array<string, mixed> $order */
    private function assertWithinStatutoryWithdrawalWindow(array $order, string $status): void
    {
        $deliveredAt = trim((string) ($order['delivered_at'] ?? ''));
        if ($deliveredAt === '' && !in_array($status, ['delivered', 'completed'], true)) {
            return;
        }
        $refStr = $deliveredAt !== ''
            ? $deliveredAt
            : (string) ($order['updated_at'] ?? $order['created_at'] ?? 'now');
        $refTs = strtotime($refStr) ?: time();
        if ((time() - $refTs) > (self::STATUTORY_WITHDRAWAL_DAYS * 86400)) {
            throw new InvalidArgumentException('The statutory 14-day withdrawal period has expired.');
        }
    }

    /** @param array<string, mixed> $order */
    private function extractBuyerName(array $order): string
    {
        $b = JsonArrayHelper::decode((string) ($order['billing_address'] ?? '{}'));
        $full = trim(((string) ($b['first_name'] ?? '')) . ' ' . ((string) ($b['last_name'] ?? '')));

        return $full !== '' ? $full : 'Consumer';
    }

    private function signToken(string $message): string
    {
        $secret = AppSecretKeyResolver::resolveDomainSigningKey('shop_withdrawal_step');

        return hash_hmac('sha256', $message, $secret);
    }
}
