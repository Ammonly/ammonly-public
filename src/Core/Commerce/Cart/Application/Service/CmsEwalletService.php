<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Settings\Application\Service\CmsCurrencyService;
use App\Core\Commerce\Cart\Infrastructure\Repository\SqlTierCartWalletAndSavedRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Manages customer eWallet balances, Gift Card redemptions, and 14-day Return/Loyalty Escrow.
 */
final readonly class CmsEwalletService
{
    private const string DT_FMT = 'Y-m-d H:i:s';
    private SqlTierCartWalletAndSavedRepository $repo;

    public function __construct(
        private PDO $pdo,
        ?SqlTierCartWalletAndSavedRepository $repo = null
    ) {
        $this->repo = $repo ?? new SqlTierCartWalletAndSavedRepository($pdo);
    }

    /** @return array{available_gross: float, escrow_gross: float, loyalty_points: int, currency: string} */
    public function getWalletSummary(int $userId): array
    {
        $fallbackCurrency = (new CmsCurrencyService($this->pdo))->resolveBaseCurrencyCode();
        if ($userId <= 0 || !$this->repo->hasWalletSchema()) {
            return [
                'available_gross' => 0.0,
                'escrow_gross'    => 0.0,
                'loyalty_points'  => 0,
                'currency'        => $fallbackCurrency,
            ];
        }
        $this->releaseDueEscrowEntries($userId);
        $row = $this->repo->fetchWalletAccountRow($userId);
        if ($row === null) {
            return [
                'available_gross' => 0.0,
                'escrow_gross'    => 0.0,
                'loyalty_points'  => 0,
                'currency'        => $fallbackCurrency,
            ];
        }

        return [
            'available_gross' => round((float) $row['available_balance_gross'], 2),
            'escrow_gross'    => round((float) $row['escrow_balance_gross'], 2),
            'loyalty_points'  => (int) $row['loyalty_points'],
            'currency'        => (string) $row['currency'],
        ];
    }

    public function creditReward(
        int $userId,
        float $amountGross,
        int $points = 0,
        string $entryType = 'loyalty_reward',
        ?int $orderId = null,
        int $escrowDays = 14
    ): void {
        if ($userId <= 0 || ($amountGross <= 0.0 && $points <= 0) || !$this->repo->hasWalletSchema()) {
            return;
        }
        $amt = round(max(0.0, $amountGross), 2);
        $isImmediate = $escrowDays <= 0;
        $unlocksAt = $isImmediate
            ? (new DateTimeImmutable())->format(self::DT_FMT)
            : (new DateTimeImmutable())->modify(sprintf('+%d days', $escrowDays))->format(self::DT_FMT);
        $safeType = in_array($entryType, ['loyalty_reward', 'return_bonus', 'gift_card'], true)
            ? $entryType
            : 'loyalty_reward';

        $this->repo->insertLedgerAndCreditBalance(
            $userId,
            $orderId,
            $safeType,
            $isImmediate,
            $amt,
            $points,
            $unlocksAt
        );
    }

    public function releaseDueEscrowEntries(int $userId): int
    {
        return $this->repo->releaseDueEscrowRows($userId, (new DateTimeImmutable())->format(self::DT_FMT));
    }

    public function releaseAllDueEscrowEntries(): int
    {
        return $this->repo->releaseAllDueEscrowRows((new DateTimeImmutable())->format(self::DT_FMT));
    }

    public function redeemGiftCard(int $userId, string $rawCode): float
    {
        $code = strtoupper(trim($rawCode));
        if ($userId <= 0 || $code === '') {
            throw new InvalidArgumentException('Invalid gift card code or unauthenticated customer.');
        }

        $ownTx = !$this->pdo->inTransaction();
        if ($ownTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $row = $this->repo->consumeGiftCardRow($code, (new DateTimeImmutable())->format(self::DT_FMT));
            $rawAmount = $row !== null ? round((float) $row['remaining_amount_gross'], 2) : 0.0;
            if ($row === null || $rawAmount <= 0.0) {
                throw new InvalidArgumentException('Gift card is invalid, expired, or has zero remaining balance.');
            }
            $amount = $this->resolveGiftCardAmountForWallet($userId, $rawAmount, (string) ($row['currency'] ?? ''));
            $this->creditReward($userId, $amount, 0, 'gift_card', null, 0);
            if ($ownTx) {
                $this->pdo->commit();
            }

            return $amount;
        } catch (InvalidArgumentException | \PDOException $e) {
            if ($ownTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function resolveGiftCardAmountForWallet(int $userId, float $rawAmount, string $rawCardCurrency): float
    {
        $cardCurrency = strtoupper(trim($rawCardCurrency));
        $walletCurrency = strtoupper(trim($this->getWalletSummary($userId)['currency']));
        if ($cardCurrency === '' || $walletCurrency === '' || $cardCurrency === $walletCurrency) {
            return $rawAmount;
        }
        $currencySvc = new CmsCurrencyService($this->pdo);
        if (!$currencySvc->isCurrencyActive($cardCurrency) || !$currencySvc->isCurrencyActive($walletCurrency)) {
            throw new InvalidArgumentException('Gift card currency cannot be redeemed into this eWallet currency.');
        }
        $baseAmount = $currencySvc->convertToBase($rawAmount, $cardCurrency);

        return max(0.01, $currencySvc->convertFromBase($baseAmount, $walletCurrency));
    }

    public function debitAvailableBalance(int $userId, float $maxGrossToApply, ?int $orderId = null): float
    {
        $summary = $this->getWalletSummary($userId);
        $debit = min($summary['available_gross'], max(0.0, round($maxGrossToApply, 2)));
        if ($debit <= 0.0) {
            return 0.0;
        }

        return $this->repo->debitWalletAndRecordRedemption($userId, $debit, $orderId) ? $debit : 0.0;
    }
}
