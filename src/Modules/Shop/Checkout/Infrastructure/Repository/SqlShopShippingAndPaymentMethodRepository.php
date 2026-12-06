<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Shop\Checkout\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Domain\Model\AppTier;
use App\Modules\Shop\Checkout\Domain\Repository\ShopShippingAndPaymentMethodRepositoryInterface;
use PDO;
use PDOException;

/**
 * Declarative SQL repository for `<prefix>mod_shipping_methods_records` and `<prefix>mod_payment_methods_records`,
 * degrading cleanly to `config/shop/defaults.php` when PDO is unavailable or tables are not yet hydrated.
 */
final class SqlShopShippingAndPaymentMethodRepository implements ShopShippingAndPaymentMethodRepositoryInterface
{
    private const string HTTPS_PREFIX = 'https://';

    /** @var array<string, mixed>|null */
    private static ?array $defaultsCache = null;

    /** @var array<string, list<array<string, mixed>>|null> */
    private array $tableRowsCache = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? AppTier::shop()->prefix();
    }

    /** @return array<string, mixed> */
    public static function loadDefaults(): array
    {
        if (self::$defaultsCache === null) {
            $file = dirname(__DIR__, 6) . '/config/shop/defaults.php';
            $loaded = is_file($file) ? require $file : [];
            self::$defaultsCache = is_array($loaded) ? $loaded : [];
        }

        return self::$defaultsCache;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findActiveShippingMethods(bool $physicalOnly = false): array
    {
        $cols = [
            'id', 'code', 'carrier_code', 'carrier_name', 'name', 'description', 'delivery_type',
            'allowed_countries_json', 'price_net', 'base_price_gross', 'price_gross', 'tax_rate',
            'free_from_gross', 'cabinet_prices_json', 'max_weight_kg', 'free_shipping_eligible',
            'requires_locker', 'lead_time_label', 'lead_time_days', 'estimated_days',
            'tracking_url_template', 'sort_order', 'is_active',
        ];
        $rows = $this->queryTableRows($this->tablePrefix . 'mod_shipping_methods_records', $cols);
        if ($rows === null) {
            $rawDefaults = self::loadDefaults()['shipping_methods'] ?? [];
            $rows = is_array($rawDefaults) ? array_values($rawDefaults) : [];
        }

        $methods = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $normalized = ShopShippingAndPaymentRowNormalizer::normalizeShippingRow($row);
            if ($physicalOnly && $normalized['delivery_type'] === 'electronic') {
                continue;
            }
            $methods[] = $normalized;
        }

        return $methods;
    }

    /** @return ?array<string, mixed> */
    public function findShippingMethodByCode(string $code): ?array
    {
        $clean = strtolower(trim($code));
        if ($clean === '') {
            return null;
        }
        foreach ($this->findActiveShippingMethods(false) as $method) {
            if ($method['code'] === $clean) {
                return $method;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $method
     * @param list<string> $shippableCountries
     */
    public function isShippingMethodAllowedForCountry(
        array $method,
        string $countryCode,
        array $shippableCountries = []
    ): bool {
        $cc = strtoupper(trim($countryCode));
        if (preg_match('/^[A-Z]{2}$/', $cc) !== 1) {
            return false;
        }
        if ($shippableCountries !== [] && !in_array($cc, $shippableCountries, true)) {
            return false;
        }
        /** @var list<string> $allowed */
        $allowed = is_array($method['allowed_countries'] ?? null) ? $method['allowed_countries'] : [];

        return $allowed === [] || in_array($cc, $allowed, true);
    }

    public function resolveLockerMaxWeightKg(string $code = ''): float
    {
        $method = $code !== '' ? $this->findShippingMethodByCode($code) : null;
        if ($method === null) {
            $method = $this->findFirstLockerMethod($this->findActiveShippingMethods(true));
        }
        $max = is_array($method) && isset($method['max_weight_kg']) ? (float) $method['max_weight_kg'] : 0.0;
        if ($max > 0.0) {
            return $max;
        }
        $rawDefaults = self::loadDefaults()['shipping_methods'] ?? [];
        $defaultLocker = is_array($rawDefaults) ? $this->findFirstLockerMethod(array_values($rawDefaults)) : null;

        return is_array($defaultLocker) && isset($defaultLocker['max_weight_kg'])
            ? (float) $defaultLocker['max_weight_kg']
            : 0.0;
    }

    public function resolveCabinetPrice(string $code, string $cabinetSize): float
    {
        $method = $code !== '' ? $this->findShippingMethodByCode($code) : null;
        if ($method === null) {
            $fallback = $this->findFirstLockerMethod($this->findActiveShippingMethods(true));

            return is_array($fallback) ? round((float) ($fallback['base_price_gross'] ?? 0.0), 2) : 0.0;
        }
        $cab = strtoupper(trim($cabinetSize));
        $prices = is_array($method['cabinet_prices'] ?? null) ? $method['cabinet_prices'] : [];

        return isset($prices[$cab]) && is_numeric($prices[$cab])
            ? round((float) $prices[$cab], 2)
            : round((float) $method['base_price_gross'], 2);
    }

    /**
     * @param list<mixed> $methods
     * @return ?array<string, mixed>
     */
    private function findFirstLockerMethod(array $methods): ?array
    {
        foreach ($methods as $candidate) {
            if (is_array($candidate) && ($candidate['delivery_type'] ?? '') === 'locker') {
                return $candidate;
            }
        }

        return null;
    }

    public function resolveTrackingUrl(
        ?string $carrierUrl,
        ?string $shippingMethodCode,
        ?string $trackingNumber
    ): ?string {
        $direct = $this->sanitizeHttpsUrl($carrierUrl);
        if ($direct !== null) {
            return $direct;
        }
        $cleanTracking = trim((string) ($trackingNumber ?? ''));
        $method = $shippingMethodCode !== null ? $this->findShippingMethodByCode($shippingMethodCode) : null;
        $template = is_array($method) ? trim((string) ($method['tracking_url_template'] ?? '')) : '';
        if ($cleanTracking === '' || $template === '') {
            return null;
        }
        $encoded = rawurlencode($cleanTracking);
        $built = str_replace(['{{tracking_number}}', '{tracking_number}', '%s'], $encoded, $template);

        return $this->sanitizeHttpsUrl($built);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findActivePaymentMethods(?string $orderType = null, ?float $orderGross = null): array
    {
        $cols = [
            'id', 'code', 'gateway_driver', 'provider', 'name', 'description',
            'allowed_order_types', 'surcharge_fee_gross', 'fee_gross', 'min_order_gross', 'max_order_gross',
            'requires_b2b', 'is_instant', 'bank_iban', 'instructions', 'sort_order', 'is_active',
        ];
        $rows = $this->queryTableRows($this->tablePrefix . 'mod_payment_methods_records', $cols);
        if ($rows === null) {
            $rawDefaults = self::loadDefaults()['payment_methods'] ?? [];
            $rows = is_array($rawDefaults) ? array_values($rawDefaults) : [];
        }

        $cleanType = $orderType !== null ? strtolower(trim($orderType)) : '';
        $methods = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $norm = ShopShippingAndPaymentRowNormalizer::normalizePaymentRow($row);
            if (!$this->matchesPaymentConstraints($norm, $cleanType, $orderGross)) {
                continue;
            }
            $methods[] = $norm;
        }

        return $methods;
    }

    /** @return ?array<string, mixed> */
    public function findPaymentMethodByCode(string $code): ?array
    {
        $clean = strtolower(trim($code));
        if ($clean === '') {
            return null;
        }
        foreach ($this->findActivePaymentMethods() as $method) {
            if ($method['code'] === $clean) {
                return $method;
            }
        }

        return null;
    }

    /**
     * @param list<string> $wantedColumns
     * @return ?list<array<string, mixed>> Null when table does not exist or is completely empty (unseeded).
     */
    private function queryTableRows(string $table, array $wantedColumns): ?array
    {
        if (array_key_exists($table, $this->tableRowsCache)) {
            return $this->tableRowsCache[$table];
        }
        $cols = ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo))
            ? SqlTableSchemaHelper::getTableColumns($this->pdo, $table)
            : [];
        if (!isset($cols['code']) || $this->pdo === null) {
            return null;
        }

        $rows = null;
        try {
            $stmt = $this->pdo->query($this->buildTableSelectSql($table, $cols, $wantedColumns));
            /** @var list<array<string, mixed>> $fetched */
            $fetched = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if ($fetched !== []) {
                $rows = $fetched;
            } else {
                $countStmt = $this->pdo->query("SELECT COUNT(*) FROM `{$table}`");
                if ($countStmt !== false && (int) $countStmt->fetchColumn() > 0) {
                    $rows = [];
                }
            }
        } catch (PDOException $e) {
            error_log('[SqlShopShippingAndPaymentMethodRepository] query failed: ' . $e->getMessage());
        }

        return $this->tableRowsCache[$table] = $rows;
    }

    /**
     * @param array<string, mixed> $cols
     * @param list<string> $wantedColumns
     */
    private function buildTableSelectSql(string $table, array $cols, array $wantedColumns): string
    {
        $available = array_values(array_filter($wantedColumns, static fn(string $c): bool => isset($cols[$c])));
        $selectSql = '`' . implode('`, `', $available) . '`';
        $conds = [];
        if (isset($cols['special_access'])) {
            $conds[] = '`special_access` = 1';
        }
        if (isset($cols['is_active'])) {
            $conds[] = '`is_active` = 1';
        }
        $whereSql = $conds !== [] ? 'WHERE ' . implode(' AND ', $conds) : '';
        $orderSql = isset($cols['sort_order']) ? 'ORDER BY `sort_order` ASC, `id` ASC' : 'ORDER BY `id` ASC';

        return "SELECT {$selectSql} FROM `{$table}` {$whereSql} {$orderSql}";
    }

    /** @param array<string, mixed> $norm */
    private function matchesPaymentConstraints(array $norm, string $cleanType, ?float $orderGross): bool
    {
        $allowedType = (string) $norm['allowed_order_types'];
        $b2bBlocked = !empty($norm['requires_b2b']) && $cleanType !== '' && $cleanType !== 'b2b';
        $typeBlocked = $cleanType !== '' && $allowedType !== 'all' && $allowedType !== $cleanType;
        if ($b2bBlocked || $typeBlocked) {
            return false;
        }
        if ($orderGross === null) {
            return true;
        }
        $minOk = $orderGross >= (float) $norm['min_order_gross'];
        $max = $norm['max_order_gross'];

        return $minOk && ($max === null || $orderGross <= (float) $max);
    }

    private function sanitizeHttpsUrl(?string $raw): ?string
    {
        $clean = trim((string) ($raw ?? ''));
        if ($clean === '' || !str_starts_with(strtolower($clean), self::HTTPS_PREFIX)) {
            return null;
        }
        if (preg_match('/\s/', $clean) === 1 || filter_var($clean, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return $clean;
    }
}
