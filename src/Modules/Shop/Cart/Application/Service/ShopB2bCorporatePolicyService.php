<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bCommercialRepository;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bMembershipRepository;
use App\Modules\Shop\Checkout\Application\Service\ShopInputSanitizer;
use App\Shared\Utils\JsonArrayHelper;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Corporate B2B Governance, Pricing & NBP Multi-Currency Service.
 */
final readonly class ShopB2bCorporatePolicyService
{
    private SqlShopB2bCommercialRepository $repo;
    private SqlShopB2bMembershipRepository $membershipRepo;

    public function __construct(
        private PDO $pdo,
        ?SqlShopB2bCommercialRepository $repo = null,
        ?SqlShopB2bMembershipRepository $membershipRepo = null
    ) {
        $this->repo = $repo ?? new SqlShopB2bCommercialRepository($pdo);
        $this->membershipRepo = $membershipRepo ?? new SqlShopB2bMembershipRepository($pdo);
    }

    /** @return list<int> */
    public function resolveCompanyVisibilityIds(int $userId): array
    {
        $company = $this->repo->fetchBuyerCompanyRow($userId);
        if ($company === null) {
            return [];
        }
        $rootId = (int) $company['id'];
        $ids = array_merge([$rootId], $this->repo->fetchChildBranchCompanyIds($rootId));

        return array_values(array_unique($ids));
    }

    public function resolveContractUnitPriceNet(
        int $productId,
        ?int $categoryId,
        int $companyId,
        float $catalogNet
    ): float {
        $matchedRow = $this->repo->fetchContractPriceRow($companyId, $productId, $categoryId);

        return $matchedRow !== null ? $this->applyPriceRow($matchedRow, $catalogNet) : $catalogNet;
    }

    /**
     * @return array{
     *   has_company: bool,
     *   company_id: ?int,
     *   requires_approval: bool,
     *   trade_credit_eligible: bool,
     *   available_credit_gross: float,
     *   payment_term_days: int
     * }
     */
    public function evaluateCorporateStatus(int $userId, float $cartGross): array
    {
        $comp = $this->repo->fetchBuyerCompanyRow($userId);
        if ($comp === null) {
            return [
                'has_company'            => false,
                'company_id'             => null,
                'requires_approval'      => false,
                'trade_credit_eligible'  => false,
                'available_credit_gross' => 0.0,
                'payment_term_days'      => 0,
            ];
        }

        $creditLim = (float) ($comp['credit_limit_gross'] ?? 0.0);
        $creditUsed = (float) ($comp['credit_used_gross'] ?? 0.0);
        $availCredit = max(0.0, round($creditLim - $creditUsed, 2));
        $spendLim = $comp['buyer_spend_limit_gross'] !== null ? (float) $comp['buyer_spend_limit_gross'] : null;
        $termDays = (int) ($comp['payment_term_days'] ?? 0);

        return [
            'has_company'            => true,
            'company_id'             => (int) $comp['id'],
            'requires_approval'      => $spendLim !== null && $cartGross > $spendLim,
            'trade_credit_eligible'  => $termDays > 0 && $availCredit >= $cartGross,
            'available_credit_gross' => $availCredit,
            'payment_term_days'      => $termDays,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function listCompanyOrders(int $userId): array
    {
        return $this->repo->fetchOrdersByCompanyIds($this->resolveCompanyVisibilityIds($userId));
    }

    /** @return list<array<string, mixed>> */
    public function listBlanketContracts(int $userId): array
    {
        $comp = $this->repo->fetchBuyerCompanyRow($userId);
        if ($comp === null) {
            return [];
        }
        $shopCompId = (int) $comp['id'];
        $crmCompanyId = $comp['crm_company_id'] !== null ? (int) $comp['crm_company_id'] : 0;

        return $this->repo->fetchBlanketContractsByCrmCompanyId($crmCompanyId, $shopCompId);
    }

    public function submitCartForApproval(Cart $cart, int $userId, string $note = ''): int
    {
        $comp = $this->repo->fetchBuyerCompanyRow($userId);
        if ($comp === null || $cart->isEmpty()) {
            throw new InvalidArgumentException('Cart approval requires a B2B company account and non-empty cart.');
        }
        $items = array_map(static fn(CartItem $i): array => [
            'item_type'   => $i->itemType,
            'product_id'  => $i->productId,
            'variant_id'  => $i->variantId,
            'service_id'  => $i->serviceId,
            'name'        => $i->itemName,
            'sku'         => $i->sku,
            'quantity'    => $i->quantity,
            'total_gross' => $i->totalGross,
            'cpq'         => is_array($i->attributesSnapshot['cpq'] ?? null) ? $i->attributesSnapshot['cpq'] : [],
        ], $cart->items);

        return $this->repo->insertCartApprovalRow([
            ':uid'   => $userId,
            ':cid'   => (int) $comp['id'],
            ':tot'   => $cart->totalGross,
            ':cur'   => $cart->currency,
            ':items' => (string) json_encode($items, JSON_UNESCAPED_UNICODE),
            ':note'  => ShopInputSanitizer::sanitizeText($note, 500) ?: null,
        ]);
    }

    public function approveCartRequest(int $approvalId, int $managerUserId): bool
    {
        return $this->decideCartApproval($approvalId, $managerUserId, true);
    }

    public function decideCartApproval(int $approvalId, int $managerUserId, bool $approve): bool
    {
        $companyIds = $this->resolveCompanyVisibilityIds($managerUserId);
        $row = $approvalId > 0 ? $this->repo->fetchApprovalRowById($approvalId) : null;
        $isPending = $row !== null && (string) ($row['status'] ?? '') === 'pending';
        if (!$isPending || $companyIds === [] || (int) ($row['requester_user_id'] ?? 0) === $managerUserId) {
            return false;
        }
        $compId = (int) ($row['company_id'] ?? 0);
        $isApprover = in_array($compId, $companyIds, true)
            && $this->membershipRepo->isCompanyApprover($managerUserId, [$compId]);
        if (!$isApprover) {
            return false;
        }

        return $this->repo->updateCartApprovalDecision(
            $approvalId,
            $managerUserId,
            $approve ? 'approved' : 'rejected',
            (new DateTimeImmutable())->format('Y-m-d H:i:s')
        );
    }

    /** @param ?list<CartItem> $cartItems */
    public function isCartApprovalValidForCheckout(
        int $approvalId,
        int $userId,
        float $cartGross,
        ?array $cartItems = null
    ): bool {
        $row = $this->getApprovedCartRowForUser($approvalId, $userId);
        if ($row === null || round($cartGross, 2) > round((float) ($row['total_gross'] ?? 0.0) + 0.05, 2)) {
            return false;
        }

        return $cartItems === null || $this->matchesApprovedItems($cartItems, (string) ($row['items_json'] ?? '[]'));
    }

    /** @return ?array<string, mixed> */
    public function getApprovedCartRowForUser(int $approvalId, int $userId): ?array
    {
        $row = ($approvalId > 0 && $userId > 0) ? $this->repo->fetchApprovalRowById($approvalId) : null;
        if (
            $row === null
            || (string) ($row['status'] ?? '') !== 'approved'
            || (int) ($row['requester_user_id'] ?? 0) !== $userId
        ) {
            return null;
        }
        $companyIds = $this->resolveCompanyVisibilityIds($userId);

        return in_array((int) ($row['company_id'] ?? 0), $companyIds, true) ? $row : null;
    }

    public function consumeApprovedCart(int $approvalId, int $userId): bool
    {
        return $this->membershipRepo->consumeApprovedCartForCheckout($approvalId, $userId);
    }

    /** @param list<CartItem> $cartItems */
    private function matchesApprovedItems(array $cartItems, string $itemsJson): bool
    {
        $decoded = JsonArrayHelper::decode($itemsJson);
        if ($decoded === []) {
            return $cartItems === [];
        }
        $approvedSig = [];
        foreach ($decoded as $it) {
            if (!is_array($it)) {
                continue;
            }
            $approvedSig[] = sprintf(
                '%s|%d|%d|%d|%s|%d',
                (string) ($it['item_type'] ?? 'product'),
                (int) ($it['product_id'] ?? 0),
                (int) ($it['variant_id'] ?? 0),
                (int) ($it['service_id'] ?? 0),
                (string) ($it['sku'] ?? ''),
                (int) ($it['quantity'] ?? 0)
            );
        }
        $cartSig = array_map(static fn(CartItem $i): string => sprintf(
            '%s|%d|%d|%d|%s|%d',
            $i->itemType,
            $i->productId ?? 0,
            $i->variantId ?? 0,
            $i->serviceId ?? 0,
            $i->sku ?? '',
            $i->quantity
        ), $cartItems);
        sort($approvedSig);
        sort($cartSig);

        return $approvedSig === $cartSig;
    }

    public function consumeTradeCredit(int $companyId, float $amountGross): bool
    {
        return $this->repo->consumeCompanyTradeCredit($companyId, $amountGross);
    }

    /** @return list<array<string, mixed>> */
    public function listCompanyApprovals(int $userId): array
    {
        return $this->repo->fetchCompanyApprovals($this->resolveCompanyVisibilityIds($userId));
    }

    /** @return list<array{code: string, symbol: string, exchange_rate: float, rate_table_no: ?string}> */
    public function listActiveCurrencies(): array
    {
        $rows = $this->repo->fetchActiveCurrencyRows();
        if ($rows === []) {
            $defaults = (new \App\Modules\Shop\Application\Service\StorefrontCurrencyService())->listActiveCurrencies();
            return array_map(static fn(array $c): array => [
                'code'          => $c['code'],
                'symbol'        => $c['symbol'],
                'exchange_rate' => $c['rate'],
                'rate_table_no' => null,
            ], $defaults);
        }

        return array_map(static fn(array $r): array => [
            'code'          => strtoupper((string) $r['code']),
            'symbol'        => (string) ($r['symbol'] ?? $r['code']),
            'exchange_rate' => max(0.000001, (float) ($r['exchange_rate'] ?? 1.0)),
            'rate_table_no' => isset($r['rate_table_no']) ? (string) $r['rate_table_no'] : null,
        ], $rows);
    }

    public function convertPlnAmount(float $amountPln, string $targetCode): float
    {
        $upper = strtoupper(trim($targetCode));
        $baseCode = (new StorefrontCurrencyService($this->pdo))->resolveBaseCurrencyCode();
        foreach ($this->repo->fetchActiveCurrencyRows() as $row) {
            if (!empty($row['is_base']) && !empty($row['code'])) {
                $baseCode = strtoupper(trim((string) $row['code']));
                break;
            }
        }
        $rate = 1.0;
        if ($upper !== '' && $upper !== $baseCode) {
            foreach ($this->listActiveCurrencies() as $cur) {
                if ($cur['code'] === $upper && $cur['exchange_rate'] > 0.0) {
                    $rate = $cur['exchange_rate'];
                    break;
                }
            }
        }

        return round($amountPln / $rate, 2);
    }

    /** @param array<string, mixed> $row */
    private function applyPriceRow(array $row, float $catalogNet): float
    {
        if ($row['unit_price_net'] !== null && (float) $row['unit_price_net'] > 0.0) {
            return round((float) $row['unit_price_net'], 2);
        }
        $pct = (float) ($row['discount_percent'] ?? 0.0);

        return $pct > 0.0 ? max(0.01, round($catalogNet * (1.0 - ($pct / 100.0)), 2)) : $catalogNet;
    }
}
