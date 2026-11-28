<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Catalog\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Application\Service\StorefrontCurrencyService;
use App\Modules\Shop\Catalog\Application\DTO\ShopOmnibusPriceDto;
use PDO;

/**
 * Service enforcing compliance with the European Omnibus Directive (Article 6a of Directive 98/6/EC).
 *
 * Tracks historical product prices and calculates the lowest gross price applied during
 * a 30-day window prior to any price reduction announcement.
 *
 * @package App\Modules\Shop\Catalog\Application\Service
 */
final readonly class ShopOmnibusPriceService
{
    private const string SQL_DATETIME_FORMAT = 'Y-m-d H:i:s';

    private \App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopPdpAndComparisonRepository $repository;

    public function __construct(private PDO $pdo)
    {
        $this->repository = new \App\Modules\Shop\Catalog\Infrastructure\Repository\SqlShopPdpAndComparisonRepository(
            $pdo
        );
    }

    /**
     * Resolves Omnibus Directive price comparison for a given product or variant.
     *
     * @param int $productId Target product identifier.
     * @param int|null $variantId Optional variant identifier.
     * @param float $currentPriceGross Current effective sales gross price.
     * @param float|null $regularPriceGross Optional regular reference price before discount.
     * @return ShopOmnibusPriceDto
     */
    public function resolveOmnibusPrice(
        int $productId,
        ?int $variantId,
        float $currentPriceGross,
        ?float $regularPriceGross = null,
        string $currency = ''
    ): ShopOmnibusPriceDto {
        $cutoff = (new \DateTimeImmutable('-30 days'))->format(self::SQL_DATETIME_FORMAT);
        $normCur = strtoupper(trim($currency)) ?: $this->resolveDefaultCurrency();
        $rawMin = $this->repository->fetchMinOmnibusPrice30d($productId, $variantId, $normCur, $cutoff);

        $referencePrice = $regularPriceGross !== null && $regularPriceGross > $currentPriceGross
            ? $regularPriceGross
            : null;

        $isDiscounted = $referencePrice !== null || ($rawMin !== null && $currentPriceGross < $rawMin);
        $lowest30Days = $rawMin !== null && $referencePrice !== null
            ? min($rawMin, $referencePrice)
            : ($rawMin ?? ($referencePrice ?? $currentPriceGross));

        $label = $isDiscounted ? self::formatOmnibusLabel($lowest30Days, $normCur) : null;

        return new ShopOmnibusPriceDto(
            currentPriceGross: $currentPriceGross,
            lowestPrice30DaysGross: $lowest30Days,
            isDiscounted: $isDiscounted,
            omnibusLabel: $label
        );
    }

    /**
     * Batch-resolves Omnibus 30-day lowest prices for catalog product cards without N+1 queries.
     *
     * @param list<int>        $productIds
     * @param array<int,float> $currentPricesByProductId
     * @return array<int, ShopOmnibusPriceDto>
     */
    public function resolveBatchOmnibusPrices(
        array $productIds,
        array $currentPricesByProductId,
        string $currency = ''
    ): array {
        if ($productIds === []) {
            return [];
        }
        $cutoff = (new \DateTimeImmutable('-30 days'))->format(self::SQL_DATETIME_FORMAT);
        $normCur = strtoupper(trim($currency)) ?: $this->resolveDefaultCurrency();
        $mins = $this->repository->fetchBatchMinOmnibusPrices30d($productIds, $normCur, $cutoff);
        $result = [];
        foreach ($productIds as $pid) {
            $curr = $currentPricesByProductId[$pid] ?? 0.0;
            $min = $mins[$pid] ?? null;
            $disc = $min !== null && $curr < $min;
            $low = $min ?? $curr;
            $result[$pid] = new ShopOmnibusPriceDto(
                $curr, $low, $disc, $disc ? self::formatOmnibusLabel($low, $normCur) : null
            );
        }

        return $result;
    }

    public static function formatOmnibusLabel(float $lowestGross, string $currency = ''): string
    {
        $formatted = number_format($lowestGross, 2, ',', ' ');
        $cur = strtoupper(trim($currency));

        return $cur !== ''
            ? sprintf('Lowest price in 30 days before discount: %s %s', $formatted, $cur)
            : sprintf('Lowest price in 30 days before discount: %s', $formatted);
    }

    /**
     * Batch-resolves Omnibus DTOs indexed by product ID across one or more `Product[]` collections.
     *
     * @param list<mixed> ...$productLists
     * @return array<int, ShopOmnibusPriceDto>
     */
    public function resolveBatchForProductLists(array ...$productLists): array
    {
        $ids = [];
        $prices = [];
        $currency = '';
        foreach ($productLists as $list) {
            foreach ($list as $item) {
                if ($item instanceof \App\Modules\Shop\Catalog\Domain\Model\Product) {
                    $ids[] = $item->id;
                    $prices[$item->id] = $item->salesPriceGross;
                    $currency = $item->currency ?: $currency;
                }
            }
        }

        if ($ids === []) {
            return [];
        }
        $effCurrency = $currency !== '' ? $currency : $this->resolveDefaultCurrency();

        return $this->resolveBatchOmnibusPrices($ids, $prices, $effCurrency);
    }

    public function recordPrice(
        int $productId,
        ?int $variantId,
        float $net,
        float $gross,
        string $currency = '',
        ?int $userId = null
    ): void {
        $now = (new \DateTimeImmutable())->format(self::SQL_DATETIME_FORMAT);
        $effCur = strtoupper(trim($currency)) ?: $this->resolveDefaultCurrency();
        $this->repository->recordPriceHistorySnapshot($productId, $variantId, $net, $gross, $effCur, $userId, $now);
    }

    private function resolveDefaultCurrency(): string
    {
        return (new StorefrontCurrencyService($this->pdo))->resolveBaseCurrencyCode();
    }
}
