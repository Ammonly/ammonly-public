<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Infrastructure\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use App\Modules\Cms\Ecommerce\Cart\Application\Service\CmsEwalletService;
use PDO;

/**
 * Scheduled CRON task (`shop_ewallet_escrow_release`) unlocking matured customer loyalty cashback
 * and return bonus escrow ledger rows into available eWallet balance (`#7 automation_cron`).
 */
final readonly class CmsEwalletEscrowReleaseCronJob implements CronTaskInterface
{
    public function __construct(
        private CmsEwalletService|PDO|null $source = null,
    ) {
    }

    public function run(): string
    {
        $service = $this->resolveService();
        if ($service === null) {
            return 'ShopEwalletEscrowRelease: skipped (no database connection available).';
        }

        $released = $service->releaseAllDueEscrowEntries();

        return sprintf('ShopEwalletEscrowRelease: unlocked %d due escrow entry/entries.', $released);
    }

    private function resolveService(): ?CmsEwalletService
    {
        if ($this->source instanceof CmsEwalletService) {
            return $this->source;
        }

        $basePdo = $this->source ?? FallbackPdoResolver::resolveDefaultConnection();
        if (
            !$basePdo instanceof PDO
            || ($this->source === null
                && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    CmsTierContext::tier(), $basePdo, 'mod_orders_records'
                ))
        ) {
            return null;
        }
        $pdo = $basePdo;

        return new CmsEwalletService($pdo);
    }
}
