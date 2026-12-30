<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Content\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Content\Settings\Infrastructure\Repository\SqlTierDashboardAnalyticsRepository;

/**
 * Application service supplying aggregated Storefront conversion funnel and zero-result search metrics
 * to Presentation Gridstack widgets without exposing `PDO` or concrete `Sql*Repository` in Presentation.
 */
final readonly class CmsDashboardAnalyticsService
{
    public function __construct(
        private SqlTierDashboardAnalyticsRepository $repository
    ) {
    }

    public static function fromPdo(\PDO $pdo): self
    {
        return new self(new SqlTierDashboardAnalyticsRepository($pdo));
    }

    /**
     * @return array{
     *     products: int,
     *     pdp_views: int,
     *     carts: int,
     *     checkout_entries: int,
     *     orders: int,
     *     paid: int,
     *     recovered_carts: int,
     *     coupon_orders: int
     * }
     */
    public function getConversionFunnelCounts(): array
    {
        return $this->repository->fetchConversionFunnelCounts();
    }

    public function recordEvent(string $metricKey): void
    {
        $this->repository->incrementDailyCounter($metricKey);
    }

    /** @return ?list<array<string, mixed>> */
    public function getTopZeroResultQueries(int $limit = 8): ?array
    {
        return $this->repository->fetchTopZeroResultQueries($limit);
    }
}
