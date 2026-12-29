<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Panel\Finance\Currencies\Domain\Model\Currency;
use App\Modules\Panel\Finance\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\ExchangeRatesException;

/**
 * Orchestrates exchange rate synchronization from the tier's active external provider (NBP or ECB).
 *
 * Updates strictly active non-base currencies (`is_active = 1`, `is_base = 0`) and automatically
 * triangulates cross-rates against whichever currency is configured as `is_base = 1` on the tier.
 */
final readonly class CurrencySyncService implements CurrencySyncServiceInterface
{
    public function __construct(
        private ExchangeRatesProviderInterface $exchangeRatesProvider,
        private CurrencyRepositoryInterface $currencyRepository
    ) {
    }

    /**
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     source: string,
     *     base_currency: string,
     *     updated_count: int,
     *     updated_codes: list<string>
     * }
     * @throws ExchangeRatesException If provider fails to fetch rates or cannot triangulate base currency.
     */
    public function syncRates(): array
    {
        $data = $this->exchangeRatesProvider->fetchExchangeRates();
        $driver = strtolower(trim($this->exchangeRatesProvider->getDriver()));
        $source = match (true) {
            str_starts_with($driver, 'ecb') => 'ECB',
            str_starts_with($driver, 'nbp') => 'NBP',
            default                         => strtoupper($driver !== '' ? $driver : 'FX'),
        };
        $tableNo = $data['table'];
        $effectiveDate = $data['effective_date'];
        $rates = $data['rates'];

        $activeCurrencies = $this->currencyRepository->findActive();
        $baseCode = $this->resolveTierBaseCode($activeCurrencies);
        $basePivotRate = isset($rates[$baseCode]) ? (float) $rates[$baseCode] : 0.0;
        if ($basePivotRate <= 0.0) {
            throw new ExchangeRatesException(sprintf(
                'Provider %s does not quote tier base currency %s required for cross-rate triangulation.',
                $source,
                $baseCode
            ));
        }

        $updatedCodes = [];
        foreach ($activeCurrencies as $currency) {
            $code = strtoupper($currency->getCode());
            if ($currency->isBase() || !$currency->isActive() || !isset($rates[$code])) {
                continue;
            }
            $pivotRate = (float) $rates[$code];
            if ($pivotRate <= 0.0) {
                continue;
            }

            $rebasedRate = round($pivotRate / $basePivotRate, 8);
            $this->currencyRepository->updateRate($code, $rebasedRate, $tableNo, $effectiveDate);
            $this->currencyRepository->recordRateHistory($code, $rebasedRate, $tableNo, $effectiveDate, $source);
            $updatedCodes[] = $code;
        }

        return [
            'table'          => $tableNo,
            'effective_date' => $effectiveDate,
            'source'         => $source,
            'base_currency'  => $baseCode,
            'updated_count'  => count($updatedCodes),
            'updated_codes'  => $updatedCodes,
        ];
    }

    /**
     * @param list<Currency> $activeCurrencies
     */
    private function resolveTierBaseCode(array $activeCurrencies): string
    {
        foreach ($activeCurrencies as $currency) {
            if ($currency->isBase()) {
                return strtoupper($currency->getCode());
            }
        }
        foreach ($this->currencyRepository->findAll() as $currency) {
            if ($currency->isBase()) {
                return strtoupper($currency->getCode());
            }
        }

        return '';
    }
}
