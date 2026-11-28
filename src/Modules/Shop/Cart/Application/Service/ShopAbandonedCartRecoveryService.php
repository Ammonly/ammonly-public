<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Modules\Mail\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Shop\Application\Service\ShopTransactionalMailerService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Repository\ShopCartRepositoryInterface;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopAbandonedCartRepository;
use App\Modules\Shop\Coupons\Domain\Repository\ShopCouponRepositoryInterface;
use App\Modules\Shop\Coupons\Infrastructure\Repository\SqlShopCouponRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlShopWorkflowConfigReader;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use DateTimeImmutable;
use PDO;

/**
 * Orchestrates abandoned cart detection (`#8 s_core_settings_records`), HMAC recovery links,
 * optional single-use recovery coupon generation (`#89 s_mod_coupons_records`), and
 * localized transactional email dispatch (`#22 SHOP_ABANDONED_CART`).
 *
 * @package App\Modules\Shop\Cart\Application\Service
 */
final readonly class ShopAbandonedCartRecoveryService
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private SqlShopAbandonedCartRepository $recoveryRepo;
    private StorefrontConfigService $configService;
    private ShopCouponRepositoryInterface $couponRepo;
    private ShopTransactionalMailerService $mailer;

    public function __construct(
        private PDO $pdo,
        private ShopCartRepositoryInterface $cartRepo,
        private ?SystemMailSenderServiceInterface $mailSender = null,
        private string $hmacSecret = '',
        ?ShopTransactionalMailerService $transactionalMailer = null,
        ?SqlShopAbandonedCartRepository $recoveryRepo = null,
        ?StorefrontConfigService $configService = null,
        ?ShopCouponRepositoryInterface $couponRepo = null,
    ) {
        $this->recoveryRepo = $recoveryRepo ?? new SqlShopAbandonedCartRepository($this->pdo);
        $this->configService = $configService
            ?? new StorefrontConfigService(new SqlStorefrontLayoutRepository($this->pdo));
        $this->couponRepo = $couponRepo ?? new SqlShopCouponRepository($this->pdo);
        $this->mailer = $transactionalMailer
            ?? new ShopTransactionalMailerService($this->pdo, $this->mailSender, null, $this->configService);
    }

    /**
     * Finds shopping carts abandoned within the configured `[min_hours..max_hours]` window.
     *
     * @return list<array<string, mixed>>
     */
    public function findEligibleAbandonedCarts(
        ?int $minHours = null,
        ?int $maxHours = null,
        ?int $limit = null
    ): array {
        $effMin = $minHours ?? $this->configService->abandonedCartMinHours();
        $effMax = max($effMin, $maxHours ?? $this->configService->abandonedCartMaxHours());
        $effLimit = $limit ?? $this->configService->abandonedCartBatchLimit();

        $now = new DateTimeImmutable();
        $minCutoff = $now->modify(sprintf('-%d hours', $effMin))->format(self::DATETIME_FORMAT);
        $maxCutoff = $now->modify(sprintf('-%d hours', $effMax))->format(self::DATETIME_FORMAT);

        return $this->recoveryRepo->findEligibleAbandonedCarts($minCutoff, $maxCutoff, $effLimit);
    }

    /**
     * Generates a tamper-proof HMAC recovery token for a shopping cart.
     */
    public function generateRecoveryToken(int $cartId, string $sessionToken): string
    {
        $secret = $this->hmacSecret !== '' ? $this->hmacSecret : $this->resolveSecret();
        $payload = sprintf('cart_%d_%s', $cartId, $sessionToken);

        return hash_hmac('sha256', $payload, $secret);
    }

    /**
     * Scans eligible abandoned carts, optionally issues a single-use recovery coupon (`#89`),
     * dispatches localized `SHOP_ABANDONED_CART` emails (`#22`), and stamps recovery tokens.
     */
    public function processAbandonedCarts(string $storeBaseUrl = ''): int
    {
        $wf = SqlShopWorkflowConfigReader::resolve($this->pdo, 402, 'SHOP_ABANDONED_CART');
        if (!$wf['enabled']) {
            return 0;
        }
        $eligibleCarts = $this->findEligibleAbandonedCarts($wf['delay_hours']);
        $processedCount = 0;

        foreach ($eligibleCarts as $cartRow) {
            $cartId = (int) $cartRow['id'];
            $sessionToken = (string) $cartRow['session_token'];
            $email = trim((string) ($cartRow['customer_email'] ?? ''));
            $name = trim((string) ($cartRow['customer_name'] ?? ''));
            $locale = trim((string) ($cartRow['locale'] ?? $this->configService->defaultLocale()));
            $totalGross = number_format((float) ($cartRow['total_gross'] ?? 0.0), 2, '.', '');
            $currency = (string) ($cartRow['currency'] ?? $this->configService->defaultCurrency());

            if ($email === '') {
                continue;
            }

            $token = $this->generateRecoveryToken($cartId, $sessionToken);
            $urlPrefix = $storeBaseUrl !== '' ? rtrim($storeBaseUrl, '/') : '';
            $recoveryUrl = $urlPrefix . '/shop/cart/restore?token=' . urlencode($token);
            $couponCode = $this->configService->abandonedCartCouponEnabled()
                ? sprintf('RECOVER-%d-%s', $cartId, strtoupper(bin2hex(random_bytes(3))))
                : null;

            $sent = $this->mailer->sendTemplate(
                $wf['template_code'],
                $email,
                $name,
                [
                    'recovery_url'   => $recoveryUrl,
                    'total_gross'    => $totalGross,
                    'currency'       => $currency,
                    'coupon_code'    => $couponCode ?? '',
                    'coupon_percent' => $couponCode !== null
                        ? number_format($this->configService->abandonedCartCouponPercent(), 2, '.', '')
                        : '',
                ],
                $locale
            );

            if ($sent) {
                if ($couponCode !== null) {
                    $this->persistRecoveryCoupon($couponCode);
                }
                $nowStr = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
                $this->recoveryRepo->stampCartRecoverySent($cartId, $token, $nowStr, $couponCode);
                $processedCount++;
            }
        }

        return $processedCount;
    }

    /**
     * Restores customer cart state by HMAC recovery token.
     */
    public function restoreCartByToken(string $token): ?Cart
    {
        $cleanToken = trim($token);
        if ($cleanToken === '' || strlen($cleanToken) < 32) {
            return null;
        }

        $row = $this->recoveryRepo->findCartTokenRowByRecoveryToken($cleanToken);
        $expected = $row !== null ? $this->generateRecoveryToken($row['id'], $row['session_token']) : '';
        if ($row === null || !hash_equals($expected, $cleanToken)) {
            return null;
        }

        $this->recoveryRepo->markCartRecovered($row['id'], (new DateTimeImmutable())->format(self::DATETIME_FORMAT));

        return $this->cartRepo->findByToken($row['session_token']);
    }

    private function persistRecoveryCoupon(string $code): void
    {
        $percent = $this->configService->abandonedCartCouponPercent();
        $ttlHours = $this->configService->abandonedCartCouponTtlHours();
        $now = new DateTimeImmutable();

        $this->couponRepo->save([
            'code'                 => $code,
            'name'                 => sprintf('Abandoned Cart Recovery (%0.1f%%)', $percent),
            'discount_type'        => 'percentage',
            'discount_value'       => $percent,
            'min_order_gross'      => 0.00,
            'usage_limit_total'    => 1,
            'usage_limit_per_user' => 1,
            'exclude_discounted'   => 1,
            'is_public'            => 0,
            'is_active'            => 1,
            'valid_from'           => $now->format(self::DATETIME_FORMAT),
            'valid_to'             => $now->modify(sprintf('+%d hours', $ttlHours))->format(self::DATETIME_FORMAT),
        ]);
    }

    private function resolveSecret(): string
    {
        return AppSecretKeyResolver::resolveDomainSigningKey(
            domainInfo: 'ammonly-shop-cart-recovery-v1',
            dedicatedEnvKeys: ['AMMONLY_SHOP_CART_RECOVERY_KEY'],
            explicitKey: $this->hmacSecret,
            missingErrorMessage:
                'Cart recovery secret key is not configured and config/settings/security.php is missing.',
            fallbackMasterKeys: ['GATEKEEPER_SECRET']
        );
    }
}
