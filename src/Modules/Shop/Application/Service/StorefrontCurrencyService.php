<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Modules\Shop\Cart\Domain\Model\Cart;
use App\Modules\Shop\Cart\Domain\Model\CartItem;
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

    /**
     * @var list<array{
     *     code: string,
     *     symbol: string,
     *     rate: float,
     *     is_base: bool,
     *     rate_table_no?: ?string,
     *     effective_date?: ?string
     * }>|null
     */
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
     * @return list<array{
     *     code: string,
     *     symbol: string,
     *     rate: float,
     *     is_base: bool,
     *     rate_table_no?: ?string,
     *     effective_date?: ?string
     * }>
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

    public function isCurrencyActive(string $code): bool
    {
        $clean = strtoupper(trim($code));
        if (preg_match(self::CURRENCY_CODE_PATTERN, $clean) !== 1) {
            return false;
        }
        foreach ($this->listActiveCurrencies() as $cur) {
            if ($cur['code'] === $clean) {
                return true;
            }
        }

        return false;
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

    /**
     * @return array{
     *     code: string,
     *     symbol: string,
     *     rate: float,
     *     is_base: bool,
     *     rate_table_no: ?string,
     *     effective_date: ?string
     * }
     */
    public function resolveCurrencySnapshot(?string $targetCode = null): array
    {
        $target = $targetCode !== null ? strtoupper(trim($targetCode)) : '';
        if (preg_match(self::CURRENCY_CODE_PATTERN, $target) === 1) {
            foreach ($this->listActiveCurrencies() as $cur) {
                if ($cur['code'] === $target) {
                    $defaultTable = $cur['is_base'] ? 'BASE' : null;

                    return [
                        'code'           => $cur['code'],
                        'symbol'         => $cur['symbol'],
                        'rate'           => $cur['is_base'] ? 1.0 : round(max(0.00000001, $cur['rate']), 8),
                        'is_base'        => $cur['is_base'],
                        'rate_table_no'  => $cur['rate_table_no'] ?? $defaultTable,
                        'effective_date' => $cur['effective_date'] ?? null,
                    ];
                }
            }
        }
        $base = $this->resolveBaseCurrencyCode();

        return [
            'code'           => $base,
            'symbol'         => $base,
            'rate'           => 1.0,
            'is_base'        => true,
            'rate_table_no'  => 'BASE',
            'effective_date' => null,
        ];
    }

    public function convertFromBase(float $amountBase, string $targetCode): float
    {
        $snap = $this->resolveCurrencySnapshot($targetCode);

        return ($snap['is_base'] || $snap['rate'] <= 0.0)
            ? round($amountBase, 2)
            : round($amountBase / $snap['rate'], 2);
    }

    public function convertToBase(float $amountForeign, string $sourceCode): float
    {
        $snap = $this->resolveCurrencySnapshot($sourceCode);

        return ($snap['is_base'] || $snap['rate'] <= 0.0)
            ? round($amountForeign, 2)
            : round($amountForeign * $snap['rate'], 2);
    }

    public function projectCartToCurrency(Cart $cart, ?string $targetCode = null): Cart
    {
        $snap = $this->resolveCurrencySnapshot($targetCode);
        $projectedItems = [];
        foreach ($cart->items as $item) {
            [$unitNet, $unitGross] = $this->resolveProjectedItemUnitPrices($item, $snap['code'], $snap['is_base']);
            $convertedItem = new CartItem(
                id: $item->id, cartId: $item->cartId, itemType: $item->itemType,
                productId: $item->productId, variantId: $item->variantId, serviceId: $item->serviceId,
                itemName: $item->itemName, sku: $item->sku, unitPriceNet: $unitNet, unitPriceGross: $unitGross,
                taxRate: $item->taxRate, quantity: $item->quantity, totalGross: round($unitGross * $item->quantity, 2),
                attributesSnapshot: $item->attributesSnapshot, thumbnailUrl: $item->thumbnailUrl
            );
            $convertedItem->recalculate();
            $projectedItems[] = $convertedItem;
        }
        $projected = new Cart(
            id: $cart->id, sessionToken: $cart->sessionToken, userId: $cart->userId, currency: $snap['code'],
            itemsCount: $cart->itemsCount, totalNet: 0.0, totalGross: 0.0, expiresAt: $cart->expiresAt,
            items: $projectedItems
        );
        $projected->recalculateTotals();

        return $projected;
    }

    /** @return array{0: float, 1: float} `[unitNet, unitGross]` */
    private function resolveProjectedItemUnitPrices(CartItem $item, string $targetCode, bool $isBase): array
    {
        $snap = $item->attributesSnapshot;
        if (
            (string) ($snap['price_locked'] ?? '') === '1'
            && strtoupper((string) ($snap['locked_currency'] ?? '')) === $targetCode
            && isset($snap['locked_unit_price_net'], $snap['locked_unit_price_gross'])
        ) {
            return [
                round((float) $snap['locked_unit_price_net'], 2),
                round((float) $snap['locked_unit_price_gross'], 2),
            ];
        }
        if ($isBase) {
            return [round($item->unitPriceNet, 2), round($item->unitPriceGross, 2)];
        }

        return [
            $this->convertFromBase($item->unitPriceNet, $targetCode),
            $this->convertFromBase($item->unitPriceGross, $targetCode),
        ];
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
     * @return list<array{
     *     code: string,
     *     symbol: string,
     *     rate: float,
     *     is_base: bool,
     *     rate_table_no: ?string,
     *     effective_date: ?string
     * }>
     */
    private function normalizeDbCurrencyRows(array $dbRows): array
    {
        $normalized = [];
        $hasBase = false;
        foreach ($dbRows as $row) {
            $entry = $this->normalizeSingleDbRow($row);
            if ($entry !== null) {
                $hasBase = $hasBase || $entry['is_base'];
                $normalized[] = $entry;
            }
        }
        if ($normalized !== [] && !$hasBase) {
            $normalized[0]['is_base'] = true;
            $normalized[0]['rate'] = 1.0;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $row
     * @return ?array{
     *     code: string,
     *     symbol: string,
     *     rate: float,
     *     is_base: bool,
     *     rate_table_no: ?string,
     *     effective_date: ?string
     * }
     */
    private function normalizeSingleDbRow(array $row): ?array
    {
        $code = strtoupper(trim((string) ($row['code'] ?? '')));
        if (preg_match(self::CURRENCY_CODE_PATTERN, $code) !== 1) {
            return null;
        }
        $isBase = !empty($row['is_base']);
        $sym = trim((string) ($row['symbol'] ?? ''));
        $rawTable = isset($row['rate_table_no']) ? trim((string) $row['rate_table_no']) : '';
        $defaultTable = $isBase ? 'BASE' : null;
        $rawDate = isset($row['effective_date']) ? trim((string) $row['effective_date']) : '';

        return [
            'code'           => $code,
            'symbol'         => $sym !== '' ? $sym : $code,
            'rate'           => $isBase ? 1.0 : max(0.00000001, (float) ($row['exchange_rate'] ?? 1.0)),
            'is_base'        => $isBase,
            'rate_table_no'  => $rawTable !== '' ? $rawTable : $defaultTable,
            'effective_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) === 1 ? $rawDate : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function loadRawDbCurrencyRows(): array
    {
        return $this->rawDbRowsCache ??= $this->commercialRepository?->fetchActiveCurrencyRows() ?? [];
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

        return 'EUR';
    }

    /**
     * @return list<array{
     *     code: string,
     *     symbol: string,
     *     rate: float,
     *     is_base: bool,
     *     rate_table_no: ?string,
     *     effective_date: ?string
     * }>
     */
    private function loadFallbackCurrencies(): array
    {
        $rawConfigured = strtoupper(trim($this->configService->defaultCurrency()));
        $configuredBase = preg_match(self::CURRENCY_CODE_PATTERN, $rawConfigured) === 1 ? $rawConfigured : '';
        $raw = SqlShopShippingAndPaymentMethodRepository::loadDefaults()['currencies'] ?? [];
        if (!is_array($raw) || $raw === []) {
            $code = $configuredBase !== '' ? $configuredBase : 'EUR';

            return [[
                'code'           => $code,
                'symbol'         => $code,
                'rate'           => 1.0,
                'is_base'        => true,
                'rate_table_no'  => 'BASE',
                'effective_date' => null,
            ]];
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
                'code'           => $configuredBase,
                'symbol'         => $configuredBase,
                'rate'           => 1.0,
                'is_base'        => true,
                'rate_table_no'  => 'BASE',
                'effective_date' => null,
            ]);
        }
        usort($out, static fn(array $a, array $b): int => (int) $b['is_base'] <=> (int) $a['is_base']);

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     * @return ?array{
     *     code: string,
     *     symbol: string,
     *     rate: float,
     *     is_base: bool,
     *     rate_table_no: ?string,
     *     effective_date: ?string
     * }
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
            'code'           => $code,
            'symbol'         => $sym !== '' ? $sym : $code,
            'rate'           => $isBase ? 1.0 : max(0.00000001, (float) ($item['rate'] ?? 1.0)),
            'is_base'        => $isBase,
            'rate_table_no'  => $isBase ? 'BASE' : null,
            'effective_date' => null,
        ];
    }
}
