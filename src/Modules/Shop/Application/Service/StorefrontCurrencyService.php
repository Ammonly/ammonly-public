<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Infrastructure\Repository\SqlShopB2bCommercialRepository;
use App\Modules\Shop\Checkout\Infrastructure\Repository\SqlShopShippingAndPaymentMethodRepository;
use PDO;

/**
 * Centralized storefront `#87 currencies` resolver backed by `s_mod_currencies_records` (`is_base = 1`)
 * and `StorefrontConfigService::defaultCurrency()`, degrading cleanly to `config/shop/defaults.php`.
 */
final class StorefrontCurrencyService
{
    private const string CURRENCY_CODE_PATTERN = '/^[A-Z]{3}$/';

    /** @var list<array{code: string, symbol: string, rate: float, is_base: bool}>|null */
    private ?array $currenciesCache = null;

    /** @var list<array<string, mixed>>|null */
    private ?array $rawDbRowsCache = null;

    private ?string $baseCurrencyCache = null;

    private readonly ?SqlShopB2bCommercialRepository $commercialRepository;
    private readonly StorefrontConfigService $configService;

    public function __construct(
        ?PDO $pdo = null,
        ?StorefrontConfigService $configService = null,
        ?SqlShopB2bCommercialRepository $commercialRepository = null
    ) {
        $this->commercialRepository = $commercialRepository
            ?? ($pdo !== null ? new SqlShopB2bCommercialRepository($pdo) : null);
        $this->configService = $configService ?? new StorefrontConfigService();
    }

    /**
     * @return list<array{code: string, symbol: string, rate: float, is_base: bool}>
     */
    public function listActiveCurrencies(): array
    {
        if ($this->currenciesCache !== null) {
            return $this->currenciesCache;
        }
        $dbNormalized = $this->normalizeDbCurrencyRows($this->loadRawDbCurrencyRows());
        $this->currenciesCache = $dbNormalized !== [] ? $dbNormalized : $this->loadFallbackCurrencies();

        return $this->currenciesCache;
    }

    public function resolveBaseCurrencyCode(): string
    {
        if ($this->baseCurrencyCache !== null) {
            return $this->baseCurrencyCache;
        }
        $resolved = $this->findDbBaseCurrencyCode();
        if ($resolved === '') {
            $configured = strtoupper(trim($this->configService->defaultCurrency()));
            $resolved = preg_match(self::CURRENCY_CODE_PATTERN, $configured) === 1
                ? $configured
                : $this->findFallbackBaseCurrencyCode();
        }

        return $this->baseCurrencyCache = $resolved;
    }

    public function convertFromBase(float $amountBase, string $targetCode): float
    {
        $target = strtoupper(trim($targetCode));
        $base = $this->resolveBaseCurrencyCode();
        if ($target === '' || $target === $base) {
            return round($amountBase, 2);
        }
        foreach ($this->listActiveCurrencies() as $cur) {
            if ($cur['code'] === $target && $cur['rate'] > 0.0) {
                return round($amountBase / $cur['rate'], 2);
            }
        }

        return round($amountBase, 2);
    }

    public function formatAmount(float $amount, ?string $currencyCode = null, string $decimalSep = '.'): string
    {
        $code = $currencyCode !== null && trim($currencyCode) !== ''
            ? strtoupper(trim($currencyCode))
            : $this->resolveBaseCurrencyCode();

        return number_format($amount, 2, $decimalSep, ' ') . ' ' . $code;
    }

    /**
     * @param list<array<string, mixed>> $dbRows
     * @return list<array{code: string, symbol: string, rate: float, is_base: bool}>
     */
    private function normalizeDbCurrencyRows(array $dbRows): array
    {
        $normalized = [];
        $hasBase = false;
        foreach ($dbRows as $row) {
            $code = strtoupper(trim((string) ($row['code'] ?? '')));
            if (preg_match(self::CURRENCY_CODE_PATTERN, $code) !== 1) {
                continue;
            }
            $isBase = !empty($row['is_base']);
            $hasBase = $hasBase || $isBase;
            $sym = trim((string) ($row['symbol'] ?? ''));
            $normalized[] = [
                'code'    => $code,
                'symbol'  => $sym !== '' ? $sym : $code,
                'rate'    => $isBase ? 1.0 : max(0.0001, (float) ($row['exchange_rate'] ?? 1.0)),
                'is_base' => $isBase,
            ];
        }
        if ($normalized !== [] && !$hasBase) {
            $normalized[0]['is_base'] = true;
        }

        return $normalized;
    }

    /** @return list<array<string, mixed>> */
    private function loadRawDbCurrencyRows(): array
    {
        if ($this->rawDbRowsCache !== null) {
            return $this->rawDbRowsCache;
        }

        return $this->rawDbRowsCache = $this->commercialRepository?->fetchActiveCurrencyRows() ?? [];
    }

    private function findDbBaseCurrencyCode(): string
    {
        foreach ($this->loadRawDbCurrencyRows() as $row) {
            $code = strtoupper(trim((string) ($row['code'] ?? '')));
            if (!empty($row['is_base']) && preg_match(self::CURRENCY_CODE_PATTERN, $code) === 1) {
                return $code;
            }
        }

        return '';
    }

    private function findFallbackBaseCurrencyCode(): string
    {
        foreach ($this->loadFallbackCurrencies() as $item) {
            if ($item['is_base']) {
                return $item['code'];
            }
        }

        return 'PLN';
    }

    /**
     * @return list<array{code: string, symbol: string, rate: float, is_base: bool}>
     */
    private function loadFallbackCurrencies(): array
    {
        $rawConfigured = strtoupper(trim($this->configService->defaultCurrency()));
        $configuredBase = preg_match(self::CURRENCY_CODE_PATTERN, $rawConfigured) === 1 ? $rawConfigured : '';
        $raw = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['currencies'] ?? [];
        if (!is_array($raw) || $raw === []) {
            $code = $configuredBase !== '' ? $configuredBase : 'PLN';
            return [['code' => $code, 'symbol' => $code, 'rate' => 1.0, 'is_base' => true]];
        }
        $out = [];
        $matchedBase = false;
        foreach ($raw as $item) {
            $entry = is_array($item) ? $this->normalizeFallbackItem($item, $configuredBase) : null;
            if ($entry !== null) {
                $matchedBase = $matchedBase || $entry['is_base'];
                $out[] = $entry;
            }
        }
        if ($out !== [] && !$matchedBase && $configuredBase !== '') {
            array_unshift($out, [
                'code' => $configuredBase, 'symbol' => $configuredBase, 'rate' => 1.0, 'is_base' => true,
            ]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     * @return ?array{code: string, symbol: string, rate: float, is_base: bool}
     */
    private function normalizeFallbackItem(array $item, string $configuredBase): ?array
    {
        $code = strtoupper(trim((string) ($item['code'] ?? '')));
        if (preg_match(self::CURRENCY_CODE_PATTERN, $code) !== 1) {
            return null;
        }
        $isBase = $configuredBase !== '' ? ($code === $configuredBase) : !empty($item['is_base']);
        $sym = trim((string) ($item['symbol'] ?? $code));

        return [
            'code'    => $code,
            'symbol'  => $sym !== '' ? $sym : $code,
            'rate'    => $isBase ? 1.0 : max(0.0001, (float) ($item['rate'] ?? 1.0)),
            'is_base' => $isBase,
        ];
    }
}
