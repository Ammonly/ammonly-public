<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Privacy\Infrastructure\Cron;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Cron\Domain\Contract\CronTaskInterface;
use App\Core\Database\FallbackPdoResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Privacy\Application\Service\ShopRetentionCleanupService;
use PDO;

/**
 * Scheduled CRON job enforcing Tier 4 (`s_*`) Shop privacy, session, cart, chat, and auth retention rules.
 *
 * @package App\Modules\Shop\Privacy\Infrastructure\Cron
 */
final readonly class ShopRetentionCleanupCronJob implements CronTaskInterface
{
    private string $tablePrefix;

    public function __construct(
        private ShopRetentionCleanupService|PDO|null $source = null,
        ?string $tablePrefix = null,
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    /**
     * Executes Tier 4 Shop retention purge and returns concise summary text.
     */
    public function run(): string
    {
        $service = $this->resolveService();
        if ($service === null) {
            return 'ShopRetention: skipped (no database connection available).';
        }

        $results = $service->prune();
        $escrowReleased = $this->releaseShopEscrowIfPossible();
        if ($escrowReleased > 0) {
            $results['ewallet_escrow_unlocked'] = $escrowReleased;
        }
        $total = array_sum($results);
        $parts = [];
        foreach ($results as $table => $count) {
            if ($count > 0) {
                $parts[] = "{$table}: {$count}";
            }
        }
        $details = $parts !== [] ? ' (' . implode(', ', $parts) . ')' : '';

        return sprintf('ShopRetention: pruned %d total record(s)%s.', $total, $details);
    }

    private function resolveService(): ?ShopRetentionCleanupService
    {
        if ($this->source instanceof ShopRetentionCleanupService) {
            return $this->source;
        }

        $basePdo = $this->source ?? FallbackPdoResolver::resolveDefaultConnection();
        if (
            !$basePdo instanceof PDO
            || ($this->source === null
                && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    AppTier::from('shop'), $basePdo, 'mod_orders_records'
                ))
        ) {
            return null;
        }

        return new ShopRetentionCleanupService($basePdo, null, $this->tablePrefix);
    }

    private function releaseShopEscrowIfPossible(): int
    {
        if (!$this->source instanceof PDO && $this->source !== null) {
            return 0;
        }
        $basePdo = $this->source ?? FallbackPdoResolver::resolveDefaultConnection();
        if (
            !$basePdo instanceof PDO
            || ($this->source === null
                && !\App\Core\Tier\Application\Service\LocalHostingTierResolver::isLocallyHosted(
                    AppTier::from('shop'), $basePdo, 'mod_orders_records'
                ))
        ) {
            return 0;
        }

        return (new \App\Modules\Shop\Cart\Application\Service\ShopEwalletService($basePdo))
            ->releaseAllDueEscrowEntries();
    }
}
