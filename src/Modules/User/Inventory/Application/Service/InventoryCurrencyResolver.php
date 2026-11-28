<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Inventory\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Modules\Currencies\Domain\Repository\CurrencyRepositoryInterface;
use App\Modules\Inventory\Infrastructure\Repository\SqlInventoryCatalogRepository;
use PDO;

/**
 * Resolver for currency configurations, base currency lookup, exchange rate maps, and currency modes in inventory.
 *
 * Queries `#87 currencies` (`*_mod_currencies_records` via `CurrencyRepositoryInterface` or
 * `SqlInventoryCatalogRepository`) and falls back to `#8 default_currency` (`RuntimeSettingResolver`).
 */
final readonly class InventoryCurrencyResolver
{
    public function __construct(
        private ?CurrencyRepositoryInterface $currencyRepository = null,
        private ?PDO $pdo = null,
        private ?string $tablePrefix = null,
    ) {
    }

    /** @param array<string, mixed> $options */
    public static function fromOptions(?CurrencyRepositoryInterface $currencyRepository, array $options = []): self
    {
        $resolver = $options['currencyResolver'] ?? null;
        if ($resolver instanceof self) {
            return $resolver;
        }
        $pdo = ($options['pdo'] ?? null) instanceof PDO ? $options['pdo'] : null;

        return new self($currencyRepository, $pdo);
    }

    /**
     * @return list<array{code: string, name: string, symbol: string, exchange_rate: float, is_base: bool}>
     */
    public function getActiveCurrencies(): array
    {
        if ($this->currencyRepository !== null) {
            $currencies = $this->currencyRepository->findActive();
            $result = [];
            foreach ($currencies as $curr) {
                $result[] = [
                    'code'          => strtoupper($curr->getCode()),
                    'name'          => $curr->getName(),
                    'symbol'        => $curr->getSymbol(),
                    'exchange_rate' => $curr->getExchangeRate(),
                    'is_base'       => $curr->isBase(),
                ];
            }
            if ($result !== []) {
                return $result;
            }
        }

        if ($this->pdo !== null) {
            $dbRows = (new SqlInventoryCatalogRepository($this->pdo, $this->tablePrefix))->fetchActiveCurrencies();
            if ($dbRows !== []) {
                return $dbRows;
            }
        }

        $fallbackCode = strtoupper(RuntimeSettingResolver::getString(
            'default_currency',
            $this->pdo,
            $this->tablePrefix,
            'PLN'
        ));

        return [[
            'code'          => $fallbackCode,
            'name'          => $fallbackCode,
            'symbol'        => $fallbackCode,
            'exchange_rate' => 1.0,
            'is_base'       => true,
        ]];
    }

    /**
     * Resolves the base currency code (`is_base = 1`), falling back to `default_currency` setting.
     *
     * @param list<array<string, mixed>>|null $currencies
     */
    public function resolveBaseCurrencyCode(?array $currencies = null): string
    {
        $list = $currencies ?? $this->getActiveCurrencies();
        foreach ($list as $c) {
            if (!empty($c['is_base']) && !empty($c['code'])) {
                return strtoupper((string) $c['code']);
            }
        }
        if (isset($list[0]['code']) && trim((string) $list[0]['code']) !== '') {
            return strtoupper(trim((string) $list[0]['code']));
        }

        return strtoupper(RuntimeSettingResolver::getString(
            'default_currency',
            $this->pdo,
            $this->tablePrefix,
            'PLN'
        ));
    }

    /**
     * @param list<array{code: string, exchange_rate: float}> $currencies
     * @return array<string, float>
     */
    public function buildCurrencyRatesMap(array $currencies): array
    {
        $rates = [];
        foreach ($currencies as $c) {
            $rates[$c['code']] = (float) $c['exchange_rate'];
        }

        return $rates;
    }

    /**
     * @param array<string, mixed>             $body
     * @param array<int, array<string, mixed>> $rawItems
     */
    public function resolveCurrencyMode(array $body, array $rawItems, bool $enableCurrencies): string
    {
        if (!$enableCurrencies) {
            return 'disabled';
        }
        $mode = (string) ($body['currency_mode'] ?? '');
        if ($mode !== '') {
            return $mode;
        }

        $currenciesFound = [];
        foreach ($rawItems as $rawItem) {
            if (!empty($rawItem['currency'])) {
                $currenciesFound[(string) $rawItem['currency']] = true;
            }
        }

        return count($currenciesFound) > 1 ? 'individual' : 'global';
    }
}
