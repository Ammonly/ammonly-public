<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Currencies\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use Exception;
use PDO;

/**
 * SQL persistence helper for `{prefix}mod_currency_rates_history` and `default_currency` setting parity.
 */
final class SqlCurrencyRateHistoryGateway
{
    private static bool $syncingDefaultSetting = false;

    public static function resolveRateTableColumn(?PDO $pdo, string $table): string
    {
        if ($pdo === null) {
            return 'rate_table_no';
        }
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $table);
        if ($cols !== [] && !isset($cols['rate_table_no']) && isset($cols['nbp_table_no'])) {
            return 'nbp_table_no';
        }

        return 'rate_table_no';
    }

    public static function recordRateHistory(
        PDO $conn,
        string $tablePrefix,
        string $code,
        float $exchangeRate,
        string $tableNo,
        string $effectiveDate,
        string $source = 'MANUAL'
    ): void {
        $table = $tablePrefix . 'mod_currency_rates_history';
        $rateCol = self::resolveRateTableColumn($conn, $table);
        $isSqlite = (string) $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "INSERT INTO `{$table}` "
                . "(`currency_code`, `exchange_rate`, `{$rateCol}`, `effective_date`, `source`, `created_at`) "
                . 'VALUES (:code, :rate, :tbl, :dt, :src, CURRENT_TIMESTAMP) '
                . "ON CONFLICT(`currency_code`, `effective_date`, `{$rateCol}`) "
                . 'DO UPDATE SET `exchange_rate` = excluded.`exchange_rate`, `created_at` = CURRENT_TIMESTAMP'
            : "INSERT INTO `{$table}` "
                . "(`currency_code`, `exchange_rate`, `{$rateCol}`, `effective_date`, `source`, `created_at`) "
                . 'VALUES (:code, :rate, :tbl, :dt, :src, CURRENT_TIMESTAMP) '
                . 'ON DUPLICATE KEY UPDATE `exchange_rate` = VALUES(`exchange_rate`), '
                . '`created_at` = CURRENT_TIMESTAMP';

        $conn->prepare($sql)->execute([
            'code' => strtoupper(trim($code)),
            'rate' => round($exchangeRate, 8),
            'tbl'  => $tableNo,
            'dt'   => $effectiveDate,
            'src'  => $source,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function fetchHistoryRows(PDO $conn, string $tablePrefix, ?string $code, int $limit): array
    {
        $table = $tablePrefix . 'mod_currency_rates_history';
        $rateCol = self::resolveRateTableColumn($conn, $table);
        $alias = $rateCol === 'rate_table_no' ? '`rate_table_no`' : "`{$rateCol}` AS `rate_table_no`";
        $limit = max(1, min(200, $limit));
        $where = $code !== null ? ' WHERE `currency_code` = :code' : '';
        $sql = "SELECT `id`, `currency_code`, `exchange_rate`, {$alias}, `effective_date`, `source`, `created_at` "
            . "FROM `{$table}`{$where} ORDER BY `effective_date` DESC, `id` DESC LIMIT {$limit}";
        $stmt = $conn->prepare($sql);
        $stmt->execute($code !== null ? ['code' => strtoupper(trim($code))] : []);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function syncDefaultCurrencySetting(PDO $conn, string $tablePrefix, string $code): void
    {
        if (self::$syncingDefaultSetting) {
            return;
        }
        $settingsTable = $tablePrefix . 'core_settings_records';
        if (SqlTableSchemaHelper::getTableColumns($conn, $settingsTable) === []) {
            return;
        }

        self::$syncingDefaultSetting = true;
        try {
            $quoted = SqlIdentifierValidator::quote($settingsTable);
            $conn->prepare(
                "UPDATE {$quoted} SET `setting_value` = :val WHERE `setting_key` = 'default_currency'"
            )->execute(['val' => $code]);
        } catch (Exception $e) {
            error_log('[SqlCurrencyRateHistoryGateway] default_currency sync skip: ' . $e->getMessage());
        } finally {
            self::$syncingDefaultSetting = false;
        }
    }
}
