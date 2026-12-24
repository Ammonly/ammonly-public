<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Settings\Infrastructure\Service\RuntimeSettingResolver;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use Exception;
use PDO;
use PDOException;

/**
 * Tier-agnostic resolver for the active scope's default currency code.
 *
 * Resolution order (zero checks on tier name or tier ID):
 * 1. Active Currencies module table (`{prefix}mod_currencies_records`) where `is_base = 1` (and active/available).
 * 2. Central Parameters setting (`default_currency` via `RuntimeSettingResolver` -> `{prefix}core_settings_records`).
 * 3. Caller-supplied fallback code (`''` by default).
 */
final class DefaultCurrencyResolver implements ResettableCacheInterface
{
    private const string CURRENCIES_TABLE_SUFFIX = 'mod_currencies_records';
    private const string SETTING_DEFAULT_CURRENCY = 'default_currency';

    private static ?PDO $cachedDefaultPdo = null;
    private static bool $defaultPdoProbed = false;

    public static function resetMemoryState(): void
    {
        self::$cachedDefaultPdo = null;
        self::$defaultPdoProbed = false;
    }

    public static function resolve(?PDO $pdo = null, ?string $tablePrefix = null, string $fallback = ''): string
    {
        $effectivePdo = $pdo ?? self::resolveDefaultPdoOnce();
        $prefix = self::resolvePrefix($effectivePdo, $tablePrefix);

        if ($effectivePdo !== null && $prefix !== '' && self::isQueryablePdo($effectivePdo)) {
            $moduleBaseCode = self::queryBaseCurrencyFromModuleTable($effectivePdo, $prefix);
            if ($moduleBaseCode !== null) {
                return $moduleBaseCode;
            }
        }

        $paramCode = trim(RuntimeSettingResolver::getString(
            self::SETTING_DEFAULT_CURRENCY,
            $effectivePdo,
            $prefix !== '' ? $prefix : null,
            $fallback
        ));

        return $paramCode !== '' ? strtoupper($paramCode) : strtoupper(trim($fallback));
    }

    public static function resolveBootstrapDefault(string $fallback = ''): string
    {
        return strtoupper(trim(RuntimeSettingResolver::getBootstrapString(self::SETTING_DEFAULT_CURRENCY, $fallback)));
    }

    private static function resolveDefaultPdoOnce(): ?PDO
    {
        if (!self::$defaultPdoProbed) {
            self::$defaultPdoProbed = true;
            self::$cachedDefaultPdo = FallbackPdoResolver::resolveDefaultConnection();
        }

        return self::$cachedDefaultPdo;
    }

    private static function isQueryablePdo(PDO $pdo): bool
    {
        try {
            $driver = strtolower(trim((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)));

            return in_array($driver, ['mysql', 'sqlite', 'pgsql'], true);
        } catch (PDOException $e) {
            error_log('[DefaultCurrencyResolver] PDO driver inspection skipped: ' . $e->getMessage());

            return false;
        }
    }

    private static function resolvePrefix(?PDO $pdo, ?string $explicitPrefix): string
    {
        $trimmed = trim((string) ($explicitPrefix ?? ''));
        if ($trimmed !== '') {
            return rtrim($trimmed, '_') . '_';
        }

        try {
            return (new TierPrefixResolver(pdo: $pdo))->resolvePrefix();
        } catch (Exception $e) {
            error_log('[DefaultCurrencyResolver] Prefix lookup fallback: ' . $e->getMessage());

            return '';
        }
    }

    private static function queryBaseCurrencyFromModuleTable(PDO $pdo, string $prefix): ?string
    {
        $table = $prefix . self::CURRENCIES_TABLE_SUFFIX;
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if (!isset($cols['code'], $cols['is_base'])) {
            return null;
        }

        $conditions = ['`is_base` = 1'];
        if (isset($cols['is_active'])) {
            $conditions[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $conditions[] = '`special_access` = 1';
        }

        $quotedTable = SqlIdentifierValidator::quote($table);
        $whereSql = 'WHERE ' . implode(' AND ', $conditions);
        $orderSql = isset($cols['id']) ? ' ORDER BY `id` ASC' : '';
        $resolved = null;

        try {
            $stmt = $pdo->query("SELECT `code` FROM {$quotedTable} {$whereSql}{$orderSql} LIMIT 1");
            $code = $stmt !== false ? trim((string) $stmt->fetchColumn()) : '';
            if ($code !== '') {
                $resolved = strtoupper($code);
            }
        } catch (PDOException $e) {
            error_log('[DefaultCurrencyResolver] Module base currency query skipped: ' . $e->getMessage());
        }

        return $resolved;
    }
}
