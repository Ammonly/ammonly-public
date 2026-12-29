<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Accounting\Invoices\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Settings\Application\Service\DefaultCurrencyResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Panel\Automation\Integrations\Domain\Contract\ExchangeRatesProviderInterface;
use App\Modules\Panel\Automation\Integrations\Domain\Exception\ExchangeRatesException;
use App\Modules\Panel\Automation\Integrations\Infrastructure\Currency\TierExchangeRatesProviderResolver;
use App\Modules\Workspace\Accounting\Invoices\Domain\Exception\InvoiceDomainException;
use App\Modules\Workspace\Accounting\Invoices\Infrastructure\Repository\SqlInvoiceRelationLookupReader;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Centralized fiscal exchange-rate resolver for CRM sales & proforma invoice conversions.
 *
 * Resolves the pre-tax-point date from explicit options or source document dates, queries active
 * `#80 Integrations` providers (`nbp_rates_a` / `ecb_rates`) via `ExchangeRatesProviderInterface`
 * without concrete driver checks, triangulates cross-rates against the tier's configured base
 * currency via `BigDecimal`, degrades safely when `#80` is `inactive`, and fails with a structured
 * `422` validation error when an active provider fails.
 */
final readonly class FiscalExchangeRateResolver
{
    private const string DEFAULT_RATE = '1.000000';
    private const string DATE_PREFIX_PATTERN = '/^(\d{4}-\d{2}-\d{2})/';

    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $defaultTier = array_find(
            AppTier::cases(),
            static fn(AppTier $t): bool => !$t->isControlPlane() && $t->hasCapability('workspace')
        );
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver($defaultTier, $this->pdo))->resolvePrefix();
    }

    public function resolveConfiguredBaseCurrency(): string
    {
        return $this->pdo !== null
            ? DefaultCurrencyResolver::resolve($this->pdo, $this->tablePrefix)
            : DefaultCurrencyResolver::resolveBootstrapDefault();
    }

    /**
     * @param array<string, mixed> $sourceDoc
     * @param array<string, mixed> $options
     */
    public function resolveEffectiveSaleDate(
        array $sourceDoc,
        array $options,
        ?string $fallbackToday = null,
    ): string {
        $today = $fallbackToday ?? (new DateTimeImmutable())->format('Y-m-d');

        return self::firstValidDate([
            $options['sale_date'] ?? null,
            $sourceDoc['sale_date'] ?? null,
            $sourceDoc['delivery_date'] ?? null,
        ]) ?? $today;
    }

    /**
     * @param array<string, mixed> $sourceDoc
     * @param array<string, mixed> $options
     */
    public function resolveTaxPointDate(
        array $sourceDoc,
        array $options,
        ?string $fallbackToday = null,
    ): string {
        $today = $fallbackToday ?? (new DateTimeImmutable())->format('Y-m-d');

        return self::firstValidDate([
            $options['sale_date'] ?? null,
            $sourceDoc['sale_date'] ?? null,
            $sourceDoc['delivery_date'] ?? null,
            $options['issue_date'] ?? null,
            $sourceDoc['issue_date'] ?? null,
        ]) ?? $today;
    }

    /**
     * @param array<string, mixed> $sourceDoc
     * @param array<string, mixed> $options
     * @param array<string, mixed> $sellerSnapshot
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    public function resolve(
        array $sourceDoc,
        array $options,
        string $currency,
        array $sellerSnapshot = [],
        ?ExchangeRatesProviderInterface $provider = null,
    ): array {
        $explicitRate = trim((string) ($options['exchange_rate'] ?? ''));
        if ($explicitRate !== '') {
            return [
                $explicitRate,
                isset($options['currency_rate_date']) ? (string) $options['currency_rate_date'] : null,
                isset($options['currency_table_no']) ? (string) $options['currency_table_no'] : null,
            ];
        }

        $docCurrency = strtoupper(trim($currency));
        $baseCurrency = $this->resolveEffectiveBaseCurrency($options, $sellerSnapshot, $provider);
        if ($baseCurrency !== '' && $docCurrency === $baseCurrency) {
            return [self::DEFAULT_RATE, null, null];
        }

        return $this->isProviderUsable($provider)
            ? $this->fetchAndTriangulateFromProvider($sourceDoc, $options, $docCurrency, $baseCurrency, $provider)
            : $this->resolveFallbackRate($sourceDoc, $docCurrency, $baseCurrency);
    }

    /**
     * @param array<string, mixed> $sourceDoc
     * @param array<string, mixed> $options
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function fetchAndTriangulateFromProvider(
        array $sourceDoc,
        array $options,
        string $docCurrency,
        string $baseCurrency,
        ?ExchangeRatesProviderInterface $provider,
    ): array {
        $taxPoint = $this->resolveTaxPointDate($sourceDoc, $options);
        try {
            /** @var ExchangeRatesProviderInterface $provider */
            $fetched = $provider->fetchExchangeRates($taxPoint);

            return $this->triangulateFetchedRate($fetched, $docCurrency, $baseCurrency, $provider);
        } catch (ExchangeRatesException | InvalidArgumentException $e) {
            throw InvoiceDomainException::validationFailed([
                'fx_rate_unavailable',
                'exchange_rate: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, mixed> $sellerSnapshot
     */
    private function resolveEffectiveBaseCurrency(
        array $options,
        array $sellerSnapshot,
        ?ExchangeRatesProviderInterface $provider,
    ): string {
        $explicit = strtoupper(trim((string) (
            $options['base_currency'] ?? $sellerSnapshot['base_currency'] ?? ''
        )));
        if ($explicit !== '') {
            return $explicit;
        }

        $configured = $this->resolveConfiguredBaseCurrency();
        if ($configured !== '') {
            return $configured;
        }

        return $provider !== null ? self::providerNativeQuoteCurrency($provider) : '';
    }

    private function isProviderUsable(?ExchangeRatesProviderInterface $provider): bool
    {
        if ($provider === null) {
            return false;
        }
        if ($provider instanceof TierExchangeRatesProviderResolver) {
            return $provider->hasActiveProvider();
        }

        return true;
    }

    /**
     * @param array<string, mixed> $fetched
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function triangulateFetchedRate(
        array $fetched,
        string $docCurrency,
        string $baseCurrency,
        ExchangeRatesProviderInterface $provider,
    ): array {
        $providerBase = self::providerNativeQuoteCurrency($provider);
        [$docDecimal, $docRawStr] = self::extractCurrencyQuote($fetched, $docCurrency, $providerBase);
        if ($docDecimal === null || $docRawStr === null) {
            throw new ExchangeRatesException(sprintf(
                'Exchange rate provider "%s" does not quote document currency "%s".',
                $provider->getDriver(),
                $docCurrency
            ));
        }

        $effectiveDate = trim((string) ($fetched['effective_date'] ?? ''));
        $tableNo = trim((string) ($fetched['table'] ?? ''));
        $metaDate = $effectiveDate !== '' ? $effectiveDate : null;
        $metaTable = $tableNo !== '' ? $tableNo : null;

        if ($baseCurrency === '' || $baseCurrency === $providerBase) {
            return [$docRawStr, $metaDate, $metaTable];
        }

        [$baseDecimal] = self::extractCurrencyQuote($fetched, $baseCurrency, $providerBase);
        if ($baseDecimal === null || $baseDecimal->isLessThanOrEqualTo(BigDecimal::zero())) {
            throw new ExchangeRatesException(sprintf(
                'Exchange rate provider "%s" does not quote base currency "%s" required for triangulation.',
                $provider->getDriver(),
                $baseCurrency
            ));
        }

        $rebased = $docDecimal->dividedBy($baseDecimal, 6, RoundingMode::HalfUp)->__toString();

        return [$rebased, $metaDate, $metaTable];
    }

    /**
     * @param array<string, mixed> $fetched
     * @return array{0: ?BigDecimal, 1: ?string}
     */
    private static function extractCurrencyQuote(array $fetched, string $code, string $providerBase): array
    {
        $decMap = is_array($fetched['rates_decimal'] ?? null) ? $fetched['rates_decimal'] : [];
        if (isset($decMap[$code]) && is_scalar($decMap[$code]) && is_numeric((string) $decMap[$code])) {
            $raw = (string) $decMap[$code];
            $bd = BigDecimal::of($raw);
            if ($bd->isGreaterThan(BigDecimal::zero())) {
                return [$bd, $raw];
            }
        }

        $floatMap = is_array($fetched['rates'] ?? null) ? $fetched['rates'] : [];
        if (isset($floatMap[$code]) && is_numeric($floatMap[$code]) && (float) $floatMap[$code] > 0.0) {
            $formatted = number_format((float) $floatMap[$code], 6, '.', '');

            return [BigDecimal::of($formatted), $formatted];
        }

        return $code === $providerBase
            ? [BigDecimal::one(), self::DEFAULT_RATE]
            : [null, null];
    }

    private static function providerNativeQuoteCurrency(ExchangeRatesProviderInterface $provider): string
    {
        $driver = strtolower(trim($provider->getDriver()));

        return match (true) {
            str_starts_with($driver, 'ecb') => 'EUR',
            str_starts_with($driver, 'nbp') => 'PLN',
            default                         => '',
        };
    }

    /**
     * @param array<string, mixed> $sourceDoc
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private function resolveFallbackRate(array $sourceDoc, string $docCurrency, string $baseCurrency): array
    {
        $srcCurrency = strtoupper(trim((string) ($sourceDoc['currency'] ?? '')));
        $srcRate = trim((string) ($sourceDoc['exchange_rate'] ?? ''));
        $requiresVerifiedRate = $docCurrency !== '' && ($baseCurrency === '' || $docCurrency !== $baseCurrency);
        if ($requiresVerifiedRate && self::isUnconfirmedParity($srcRate, $sourceDoc['currency_rate_date'] ?? null)) {
            $srcRate = '';
        }
        if (($srcCurrency === '' || $srcCurrency === $docCurrency) && $srcRate !== '') {
            return [
                $srcRate,
                isset($sourceDoc['currency_rate_date']) ? (string) $sourceDoc['currency_rate_date'] : null,
                isset($sourceDoc['currency_table_no']) ? (string) $sourceDoc['currency_table_no'] : null,
            ];
        }

        $catalogFallback = $this->lookupTierCatalogRate($docCurrency);
        if ($catalogFallback !== null) {
            return $catalogFallback;
        }
        if ($requiresVerifiedRate) {
            throw InvoiceDomainException::validationFailed([
                'fx_rate_unavailable',
                sprintf('exchange_rate: No exchange rate is available for document currency "%s".', $docCurrency),
            ]);
        }

        return [self::DEFAULT_RATE, null, null];
    }

    /**
     * The column default (`1.000000`, no rate date) on a foreign-currency source is a placeholder, not a rate.
     */
    private static function isUnconfirmedParity(string $rate, mixed $rateDate): bool
    {
        return (is_scalar($rateDate) ? trim((string) $rateDate) : '') === ''
            && is_numeric($rate)
            && BigDecimal::of($rate)->isEqualTo(BigDecimal::one());
    }

    /** @return ?array{0: string, 1: ?string, 2: ?string} */
    private function lookupTierCatalogRate(string $docCurrency): ?array
    {
        if ($this->pdo === null || $docCurrency === '') {
            return null;
        }

        return (new SqlInvoiceRelationLookupReader($this->pdo, $this->tablePrefix))
            ->findCatalogCurrencyRate($docCurrency);
    }

    /** @param list<mixed> $candidates */
    private static function firstValidDate(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $raw = trim((string) ($candidate ?? ''));
            if ($raw !== '' && preg_match(self::DATE_PREFIX_PATTERN, $raw, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }
}
