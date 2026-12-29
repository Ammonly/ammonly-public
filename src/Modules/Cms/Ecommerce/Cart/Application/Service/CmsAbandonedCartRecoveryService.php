<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Security\Cryptography\AppSecretKeyResolver;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTransactionalMailerService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Cart\Domain\Model\Cart;
use App\Modules\Cms\Ecommerce\Cart\Domain\Repository\CmsCartRepositoryInterface;
use App\Modules\Cms\Ecommerce\Cart\Infrastructure\Repository\SqlCmsAbandonedCartRepository;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsWorkflowConfigReader;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use DateTimeImmutable;
use PDO;

/**
 * Orchestrates abandoned cart detection (`#8 s_core_settings_records`), HMAC recovery links,
 * and localized transactional email dispatch (`#22 CMS_ABANDONED_CART`).
 *
 * @package App\Modules\Cms\Ecommerce\Cart\Application\Service
 */
final readonly class CmsAbandonedCartRecoveryService
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    private SqlCmsAbandonedCartRepository $recoveryRepo;
    private CmsConfigService $configService;
    private CmsTransactionalMailerService $mailer;

    public function __construct(
        private PDO $pdo,
        private CmsCartRepositoryInterface $cartRepo,
        private ?SystemMailSenderServiceInterface $mailSender = null,
        private string $hmacSecret = '',
        ?CmsTransactionalMailerService $transactionalMailer = null,
        ?SqlCmsAbandonedCartRepository $recoveryRepo = null,
        ?CmsConfigService $configService = null,
    ) {
        $this->recoveryRepo = $recoveryRepo ?? new SqlCmsAbandonedCartRepository($this->pdo);
        $this->configService = $configService
            ?? new CmsConfigService(new SqlCmsLayoutRepository($this->pdo));
        $this->mailer = $transactionalMailer
            ?? new CmsTransactionalMailerService($this->pdo, $this->mailSender, null, $this->configService);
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
     * Scans eligible abandoned carts, dispatches localized `CMS_ABANDONED_CART` emails (`#22`),
     * and stamps recovery tokens.
     */
    public function processAbandonedCarts(string $storeBaseUrl = ''): int
    {
        $wf = SqlCmsWorkflowConfigReader::resolve($this->pdo, 402, 'CMS_ABANDONED_CART');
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
            $recoveryUrl = $urlPrefix . '/cms/cart/restore?token=' . urlencode($token);

            $sent = $this->mailer->sendTemplate(
                $wf['template_code'],
                $email,
                $name,
                [
                    'recovery_url'   => $recoveryUrl,
                    'total_gross'    => $totalGross,
                    'currency'       => $currency,
                    'coupon_code'    => '',
                    'coupon_percent' => '',
                ],
                $locale
            );

            if ($sent) {
                $nowStr = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
                $this->recoveryRepo->stampCartRecoverySent($cartId, $token, $nowStr, null);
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
