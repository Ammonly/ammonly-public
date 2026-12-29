<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Automation\Integrations\Domain\Contract\EuVatRatesProviderInterface;
use App\Modules\Panel\Finance\Taxes\Infrastructure\Repository\SqlEuOssVatRateMatrixRepository;
use PDO;

/**
 * Synchronizes official EU destination VAT rates (`standard`, `reduced`, `super_reduced`, `parking`)
 * from an active `EuVatRatesProviderInterface` (`eu_tedb_vat`) into `{prefix}mod_tax_rates_records`.
 */
final readonly class EuOssVatRateSyncService
{
    private SqlEuOssVatRateMatrixRepository $matrixRepository;

    public function __construct(
        private EuVatRatesProviderInterface $provider,
        PDO|SqlEuOssVatRateMatrixRepository $persistence,
        ?string $tablePrefix = null,
    ) {
        $this->matrixRepository = $persistence instanceof SqlEuOssVatRateMatrixRepository
            ? $persistence
            : new SqlEuOssVatRateMatrixRepository($persistence, $tablePrefix);
    }

    /**
     * @param list<string> $memberStates
     * @return array{
     *     situation_on: string,
     *     source: string,
     *     upserted_count: int,
     *     countries_count: int
     * }
     */
    public function syncOssRates(?string $situationOn = null, array $memberStates = []): array
    {
        $fetched = $this->provider->fetchEuVatRates($situationOn, $memberStates);
        $upserted = $this->matrixRepository->upsertMatrix($fetched['rates_by_country']);

        return [
            'situation_on'    => $fetched['situation_on'],
            'source'          => $fetched['source'],
            'upserted_count'  => $upserted,
            'countries_count' => count($fetched['rates_by_country']),
        ];
    }
}
