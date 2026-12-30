<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Cart\Infrastructure\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Application\Service\ActiveTierContext;
use App\Modules\Workspace\Desk\Emails\Application\Service\SystemMailSenderService;
use App\Core\Content\Settings\Application\Service\CmsTransactionalMailerService;
use App\Core\Content\Settings\Application\Service\CmsConfigService;
use App\Core\Commerce\Cart\Application\Service\CmsAbandonedCartRecoveryService;
use App\Core\Commerce\Cart\Infrastructure\Repository\SqlTierAbandonedCartRepository;
use App\Core\Commerce\Cart\Infrastructure\Repository\SqlTierCartRepository;
use App\Core\Content\Settings\Infrastructure\Repository\SqlTierLayoutRepository;
use PDO;

/**
 * Scheduled CRON task (`shop_abandoned_cart_recovery`) scanning eligible abandoned carts
 * across registered customers and marketing-consented guests and dispatching recovery links.
 */
final readonly class CmsAbandonedCartRecoveryCronJob implements CronTaskInterface
{
    public function __construct(
        private CmsAbandonedCartRecoveryService|PDO|null $source = null,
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
     * @return array{0: ?CmsAbandonedCartRecoveryService, 1: string}
     */
    private function resolveServiceAndUrl(): array
    {
        if ($this->source instanceof CmsAbandonedCartRecoveryService) {
            return [$this->source, $this->storeBaseUrl];
        }

        $basePdo = $this->source ?? FallbackPdoResolver::resolveDefaultConnection();
        if (
            !$basePdo instanceof PDO
            || ($this->source === null
                && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    ActiveTierContext::tier(), $basePdo, 'mod_carts_records'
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
        $configService = new CmsConfigService(new SqlTierLayoutRepository($pdo));
        $mailSender = new SystemMailSenderService($pdo, tablePrefix: ActiveTierContext::prefix());
        $transactionalMailer = new CmsTransactionalMailerService($pdo, $mailSender, null, $configService);
        $service = new CmsAbandonedCartRecoveryService(
            $pdo,
            new SqlTierCartRepository($pdo),
            $mailSender,
            '',
            $transactionalMailer,
            new SqlTierAbandonedCartRepository($pdo),
            $configService
        );

        return [$service, $baseUrl];
    }
}
