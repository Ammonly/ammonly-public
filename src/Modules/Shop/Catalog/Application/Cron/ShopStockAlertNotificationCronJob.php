<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Mail\Application\Service\SystemMailSenderService;
use App\Modules\Mail\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Shop\Application\Service\ShopTransactionalMailerService;
use App\Modules\Shop\Application\Service\StorefrontConfigService;
use App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopStockAlertCronRepository;
use App\Modules\Shop\Infrastructure\Repository\SqlStorefrontLayoutRepository;
use DateTimeImmutable;
use PDO;

/**
 * Standalone Shop CRON job (`shop_stock_alert_notifications`) dispatching `SHOP_STOCK_ALERT`
 * emails when out-of-stock products are restocked (`stock_quantity > 0` and `notified_at IS NULL`).
 */
final readonly class ShopStockAlertNotificationCronJob implements CronTaskInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private ?PDO $pdo = null,
        private ?SystemMailSenderServiceInterface $mailSender = null,
        private string $storeBaseUrl = '',
        private ?ShopTransactionalMailerService $transactionalMailer = null,
        private ?SqlShopStockAlertCronRepository $repository = null,
        private int $batchLimit = 100,
    ) {
    }

    public function run(): string
    {
        $pdo = $this->resolveShopPdo();
        $repo = $this->repository ?? ($pdo instanceof PDO ? new SqlShopStockAlertCronRepository($pdo) : null);
        if (!$pdo instanceof PDO || $repo === null || !$repo->hasRequiredSchema()) {
            return 'ShopStockAlertNotification: skipped (no Shop stock alert schema).';
        }

        $alerts = $repo->fetchRestockedPendingAlerts($this->batchLimit);
        if ($alerts === []) {
            return 'ShopStockAlertNotification: dispatched 0 alert(s).';
        }

        $config = new StorefrontConfigService(new SqlStorefrontLayoutRepository($pdo));
        $sender = $this->mailSender ?? new SystemMailSenderService($pdo, tablePrefix: AppTier::shop()->prefix());
        $mailer = $this->transactionalMailer ?? new ShopTransactionalMailerService($pdo, $sender, null, $config);
        $basePrefix = $this->resolveStoreBasePrefix();
        $sent = 0;

        foreach ($alerts as $alert) {
            if (!filter_var($alert['email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $url = $this->buildAlertProductUrl($basePrefix, $alert);
            $dispatched = $mailer->sendTemplate(
                'SHOP_STOCK_ALERT',
                $alert['email'],
                '',
                [
                    'product_name' => $alert['product_name'],
                    'product_url'  => $url,
                ],
                $alert['language_code'] !== '' ? $alert['language_code'] : $config->defaultLocale()
            );
            if ($dispatched) {
                $repo->markAlertNotified(
                    $alert['id'],
                    (new DateTimeImmutable())->format(self::DATETIME_FORMAT)
                );
                $sent++;
            }
        }

        return sprintf('ShopStockAlertNotification: dispatched %d alert(s).', $sent);
    }

    private function resolveStoreBasePrefix(): string
    {
        $rawBase = $this->storeBaseUrl;
        if ($rawBase === '') {
            $envUrl = getenv('APP_URL');
            $rawBase = is_string($envUrl) && $envUrl !== '' ? $envUrl : (string) ($_ENV['APP_URL'] ?? '');
        }

        return $rawBase !== '' ? rtrim(trim($rawBase), '/') : '';
    }

    /** @param array<string, mixed> $alert */
    private function buildAlertProductUrl(string $basePrefix, array $alert): string
    {
        $url = $basePrefix . '/shop/p/' . rawurlencode((string) $alert['slug']);

        return $alert['variant_id'] !== null ? ($url . '?variant=' . $alert['variant_id']) : $url;
    }

    private function resolveShopPdo(): ?PDO
    {
        $basePdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (
            !$basePdo instanceof PDO
            || ($this->pdo === null
                && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    AppTier::from('shop'), $basePdo, 'mod_products_records'
                ))
        ) {
            return null;
        }

        return $basePdo;
    }
}
