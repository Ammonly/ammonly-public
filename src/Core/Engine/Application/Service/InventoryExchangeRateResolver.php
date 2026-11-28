<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use PDO;

/**
 * Resolves document and line-item currency codes and exchange rates for inventory calculations.
 */
final readonly class InventoryExchangeRateResolver
{
    private const string SETTING_DEFAULT_CURRENCY = 'default_currency';
    private const string FALLBACK_CURRENCY = 'USD';

    /**
     * Resolves configured system base currency from explicit override, runtime settings, or safe default.
     */
    public static function resolveConfiguredBaseCurrency(
        ?string $explicitCurrency = null,
        ?PDO $pdo = null
    ): string {
        $explicit = trim((string) ($explicitCurrency ?? ''));
        if ($explicit !== '') {
            return strtoupper($explicit);
        }

        $configured = trim(
            RuntimeSettingResolver::getString(self::SETTING_DEFAULT_CURRENCY, $pdo, null, self::FALLBACK_CURRENCY)
        );

        return $configured !== '' ? strtoupper($configured) : self::FALLBACK_CURRENCY;
    }

    /**
     * Resolves effective header currency code and exchange rate for a document calculation pass.
     *
     * @return array{currency: string, exchange_rate: float}
     */
    public function resolveDocumentCurrency(
        string $currencyCode,
        float $exchangeRate,
        bool $enableCurrencies,
        string $baseCurrency
    ): array {
        $trimmedCode = strtoupper(trim($currencyCode));
        $resolvedCurrency = ($enableCurrencies && $trimmedCode !== '') ? $trimmedCode : $baseCurrency;
        $resolvedExchangeRate = ($enableCurrencies && $resolvedCurrency !== $baseCurrency && $exchangeRate > 0.0)
            ? $exchangeRate
            : 1.0;

        return [
            'currency' => $resolvedCurrency,
            'exchange_rate' => $resolvedExchangeRate,
        ];
    }

    /**
     * Resolves active exchange rate for a selected document currency from request body or currency catalog.
     *
     * @param array<string, mixed>                                                        $body
     * @param list<array{code: string, name: string, symbol: string, exchange_rate: float}> $currencies
     */
    public function resolveExchangeRate(
        array $body,
        string $currencyCode,
        array $currencies,
        string $baseCurrency
    ): float {
        $normalizedCurrency = strtoupper(trim($currencyCode));
        if ($normalizedCurrency === '' || $normalizedCurrency === $baseCurrency) {
            return 1.0;
        }

        $previousCurrency = strtoupper(trim((string) ($body['previous_currency'] ?? '')));
        $currencyUnchanged = $previousCurrency === '' || $previousCurrency === $normalizedCurrency;
        if ($currencyUnchanged && isset($body['exchange_rate']) && (float) $body['exchange_rate'] > 0.0) {
            return (float) $body['exchange_rate'];
        }

        return $this->findCurrencyRate($normalizedCurrency, $currencies);
    }

    /**
     * Resolves effective currency code for an individual line item.
     *
     * @param array<string, mixed> $item
     */
    public function resolveItemCurrency(array $item, string $resolvedCurrency, bool $enableCurrencies): string
    {
        if ($enableCurrencies && !empty($item['currency'])) {
            return strtoupper(trim((string) $item['currency']));
        }

        return $resolvedCurrency;
    }

    /**
     * Resolves effective exchange rate for an individual line item.
     *
     * @param array<string, mixed> $item
     * @param array{
     *     base_currency: string,
     *     exchange_rate: float,
     *     currencies: bool,
     *     rates: array<string, float>
     * } $opts
     */
    public function resolveItemExchangeRate(array $item, string $itemCurrency, array $opts): float
    {
        if (!$opts['currencies'] || $itemCurrency === $opts['base_currency']) {
            return 1.0;
        }

        $rates = $opts['rates'];
        $hasValidRate = isset($rates[$itemCurrency]) && $rates[$itemCurrency] > 0.0;
        if ($this->hasItemCurrencyChanged($item, $itemCurrency) && $hasValidRate) {
            return (float) $rates[$itemCurrency];
        }

        return $this->resolveExplicitOrFallbackRate($item, $itemCurrency, $opts['exchange_rate'], $rates);
    }

    /**
     * @param list<array{code: string, name: string, symbol: string, exchange_rate: float}> $currencies
     */
    private function findCurrencyRate(string $currencyCode, array $currencies): float
    {
        foreach ($currencies as $curr) {
            if (strtoupper(trim($curr['code'])) === $currencyCode && (float) $curr['exchange_rate'] > 0.0) {
                return (float) $curr['exchange_rate'];
            }
        }

        return 1.0;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function hasItemCurrencyChanged(array $item, string $itemCurrency): bool
    {
        $itemPrevCurrency = strtoupper(trim((string) ($item['previous_currency'] ?? '')));

        return $itemPrevCurrency !== '' && $itemPrevCurrency !== $itemCurrency;
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, float> $currencyRates
     */
    private function resolveExplicitOrFallbackRate(
        array $item,
        string $itemCurrency,
        float $resolvedExchangeRate,
        array $currencyRates
    ): float {
        if (isset($item['exchange_rate']) && (float) $item['exchange_rate'] > 0.0) {
            return (float) $item['exchange_rate'];
        }
        if (isset($currencyRates[$itemCurrency]) && (float) $currencyRates[$itemCurrency] > 0.0) {
            return (float) $currencyRates[$itemCurrency];
        }

        return $resolvedExchangeRate > 0.0 ? $resolvedExchangeRate : 1.0;
    }
}
