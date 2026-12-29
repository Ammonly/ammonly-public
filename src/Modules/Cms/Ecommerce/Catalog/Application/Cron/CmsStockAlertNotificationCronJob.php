<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Catalog\Application\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderServiceInterface;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTransactionalMailerService;
use App\Modules\Cms\Start\Settings\Application\Service\CmsConfigService;
use App\Modules\Cms\Ecommerce\Catalog\Infrastructure\Repository\SqlCmsStockAlertCronRepository;
use App\Modules\Cms\Start\Settings\Infrastructure\Repository\SqlCmsLayoutRepository;
use DateTimeImmutable;
use PDO;

/**
 * Standalone Shop CRON job (`shop_stock_alert_notifications`) dispatching `CMS_STOCK_ALERT`
 * emails when out-of-stock products are restocked (`stock_quantity > 0` and `notified_at IS NULL`).
 */
final readonly class CmsStockAlertNotificationCronJob implements CronTaskInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private ?PDO $pdo = null,
        private ?SystemMailSenderServiceInterface $mailSender = null,
        private string $storeBaseUrl = '',
        private ?CmsTransactionalMailerService $transactionalMailer = null,
        private ?SqlCmsStockAlertCronRepository $repository = null,
        private int $batchLimit = 100,
    ) {
    }

    public function run(): string
    {
        $pdo = $this->resolveShopPdo();
        $repo = $this->repository ?? ($pdo instanceof PDO ? new SqlCmsStockAlertCronRepository($pdo) : null);
        if (!$pdo instanceof PDO || $repo === null || !$repo->hasRequiredSchema()) {
            return 'ShopStockAlertNotification: skipped (no Shop stock alert schema).';
        }

        $alerts = $repo->fetchRestockedPendingAlerts($this->batchLimit);
        if ($alerts === []) {
            return 'ShopStockAlertNotification: dispatched 0 alert(s).';
        }

        $config = new CmsConfigService(new SqlCmsLayoutRepository($pdo));
        $sender = $this->mailSender ?? new SystemMailSenderService($pdo, tablePrefix: CmsTierContext::prefix());
        $mailer = $this->transactionalMailer ?? new CmsTransactionalMailerService($pdo, $sender, null, $config);
        $basePrefix = $this->resolveStoreBasePrefix();
        $sent = 0;

        foreach ($alerts as $alert) {
            if (!filter_var($alert['email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $url = $this->buildAlertProductUrl($basePrefix, $alert);
            $dispatched = $mailer->sendTemplate(
                'CMS_STOCK_ALERT',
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
        $url = $basePrefix . '/cms/p/' . rawurlencode((string) $alert['slug']);

        return $alert['variant_id'] !== null ? ($url . '?variant=' . $alert['variant_id']) : $url;
    }

    private function resolveShopPdo(): ?PDO
    {
        $basePdo = $this->pdo ?? FallbackPdoResolver::resolveDefaultConnection();
        if (
            !$basePdo instanceof PDO
            || ($this->pdo === null
                && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    CmsTierContext::tier(), $basePdo, 'mod_products_records'
                ))
        ) {
            return null;
        }

        return $basePdo;
    }
}
