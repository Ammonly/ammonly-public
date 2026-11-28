<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use RuntimeException;

/**
 * Service orchestrating exchange rate synchronization from external providers (e.g. NBP).
 */
final readonly class CurrencySyncService implements CurrencySyncServiceInterface
{
    public function __construct(
        private ExchangeRatesProviderInterface $exchangeRatesProvider,
        private CurrencyRepositoryInterface $currencyRepository
    ) {
    }

    /**
     * Synchronizes current exchange rates with external provider.
     *
     * @return array{
     *     table: string,
     *     effective_date: string,
     *     updated_count: int,
     *     updated_codes: list<string>
     * }
     * @throws RuntimeException If provider fails to fetch rates.
     */
    public function syncRates(): array
    {
        $data = $this->exchangeRatesProvider->fetchExchangeRates();
        $tableNo = $data['table'];
        $effectiveDate = $data['effective_date'];
        $rates = $data['rates'];

        $existingCurrencies = $this->currencyRepository->findAll();
        $updatedCodes = [];

        foreach ($existingCurrencies as $currency) {
            $code = strtoupper($currency->getCode());
            if ($currency->isBase() || !isset($rates[$code])) {
                continue;
            }

            $newRate = (float) $rates[$code];
            $this->currencyRepository->updateRate($code, $newRate, $tableNo, $effectiveDate);
            $this->currencyRepository->recordRateHistory($code, $newRate, $tableNo, $effectiveDate, 'NBP');
            $updatedCodes[] = $code;
        }

        return [
            'table' => $tableNo,
            'effective_date' => $effectiveDate,
            'updated_count' => count($updatedCodes),
            'updated_codes' => $updatedCodes,
        ];
    }
}
