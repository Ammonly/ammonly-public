<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Cart\Infrastructure\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Application\Service\SystemMailSenderService;
use App\Modules\Shop\Application\Service\ShopTransactionalMailerService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Cart\Application\Service\ShopAbandonedCartRecoveryService;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopAbandonedCartRepository;
use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopCartRepository;
use App\Modules\Shop\Coupons\Infrastructure\Repository\SqlShopCouponRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use PDO;

/**
 * Scheduled CRON task (`shop_abandoned_cart_recovery`) scanning eligible abandoned carts
 * across registered customers and marketing-consented guests and dispatching recovery links.
 */
final readonly class ShopAbandonedCartRecoveryCronJob implements CronTaskInterface
{
    public function __construct(
        private ShopAbandonedCartRecoveryService|PDO|null $source = null,
        private string $storeBaseUrl = ''
    ) {
    }

    public function run(): string
    {
        [$service, $baseUrl] = $this->resolveServiceAndUrl();
        if ($service === null) {
            return 'ShopAbandonedCartRecovery: skipped (no database connection available).';
        }

        $dispatched = $service->processAbandonedCarts($baseUrl);

        return sprintf('ShopAbandonedCartRecovery: dispatched %d recovery notification(s).', $dispatched);
    }

    /**
     * @return array{0: ?ShopAbandonedCartRecoveryService, 1: string}
     */
    private function resolveServiceAndUrl(): array
    {
        if ($this->source instanceof ShopAbandonedCartRecoveryService) {
            return [$this->source, $this->storeBaseUrl];
        }

        $basePdo = $this->source ?? FallbackPdoResolver::resolveDefaultConnection();
        if (
            !$basePdo instanceof PDO
            || ($this->source === null
                && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    AppTier::from('shop'), $basePdo, 'mod_carts_records'
                ))
        ) {
            return [null, $this->storeBaseUrl];
        }
        $pdo = $basePdo;

        $envAppUrl = getenv('APP_URL');
        $fallbackUrl = is_string($envAppUrl) && $envAppUrl !== ''
            ? $envAppUrl
            : (string) ($_ENV['APP_URL'] ?? '');
        $baseUrl = $this->storeBaseUrl !== '' ? $this->storeBaseUrl : $fallbackUrl;
        $configService = new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
        $mailSender = new SystemMailSenderService($pdo, tablePrefix: AppTier::shop()->prefix());
        $transactionalMailer = new ShopTransactionalMailerService($pdo, $mailSender, null, $configService);
        $service = new ShopAbandonedCartRecoveryService(
            $pdo,
            new SqlShopCartRepository($pdo),
            $mailSender,
            '',
            $transactionalMailer,
            new SqlShopAbandonedCartRepository($pdo),
            $configService,
            new SqlShopCouponRepository($pdo)
        );

        return [$service, $baseUrl];
    }
}
