<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Currencies\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Hook\MetadataCatalogCacheInvalidationHook;
use App\Core\Engine\Infrastructure\Repository\SqlPicklistValueRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Panel\Finance\Currencies\Domain\Model\Currency;
use Exception;
use PDO;

/**
 * SQL persistence helper for `{prefix}mod_currency_rates_history` and `default_currency` setting parity.
 */
final class SqlCurrencyRateHistoryGateway
{
    public const int CURRENCY_PICKLIST_ID = 75;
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

    /** @param array<int, Currency> $all */
    public static function executeBaseCurrencyPivot(
        PDO $conn,
        string $tablePrefix,
        string $table,
        string $normalizedBaseCode,
        float $pivotRate,
        array $all,
    ): void {
        $rateCol = self::resolveRateTableColumn($conn, $table);
        $startedTx = !$conn->inTransaction();
        if ($startedTx) {
            $conn->beginTransaction();
        }
        try {
            $conn->prepare("UPDATE `{$table}` SET `is_base` = 0 WHERE `code` <> :code")
                ->execute(['code' => $normalizedBaseCode]);
            self::rebaseOtherCurrencyRates($conn, $table, $all, $normalizedBaseCode, $pivotRate);
            $conn->prepare(
                "UPDATE `{$table}` SET `is_base` = 1, `is_active` = 1, "
                . "`exchange_rate` = 1.00000000, `{$rateCol}` = 'BASE' WHERE `code` = :code"
            )->execute(['code' => $normalizedBaseCode]);
            if ($startedTx) {
                $conn->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }
        self::syncDefaultCurrencySetting($conn, $tablePrefix, $normalizedBaseCode);
    }

    /** @param array<int, Currency> $all */
    public static function rebaseOtherCurrencyRates(
        PDO $conn,
        string $table,
        array $all,
        string $normalizedBaseCode,
        float $pivotRate,
    ): void {
        $cases = [];
        $inPhs = [];
        $params = [];
        foreach (array_values($all) as $idx => $other) {
            if (strtoupper($other->getCode()) === $normalizedBaseCode) {
                continue;
            }
            $cKey = ":c{$idx}";
            $rKey = ":r{$idx}";
            $cases[] = "WHEN {$cKey} THEN {$rKey}";
            $inPhs[] = $cKey;
            $params[$cKey] = $other->getCode();
            $params[$rKey] = round(max(0.00000001, $other->getExchangeRate() / $pivotRate), 8);
        }
        if ($cases !== []) {
            $caseSql = implode(' ', $cases);
            $inSql = implode(', ', $inPhs);
            $conn->prepare(
                "UPDATE `{$table}` SET `exchange_rate` = CASE `code` {$caseSql} ELSE `exchange_rate` END "
                . "WHERE `code` IN ({$inSql})"
            )->execute($params);
        }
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

    /**
     * Synchronizes a `#87 currencies` entity into `{prefix}core_picklist_value_records` (`picklist_id = 75`)
     * so `single_select` currency fields (`cms_products`, `cms_services`, `quotes`, `contracts`) never drift.
     */
    public static function syncCurrencyPicklistOption(PDO $conn, string $tablePrefix, Currency $currency): void
    {
        $valTable = $tablePrefix . 'core_picklist_value_records';
        $pkTable = $tablePrefix . 'core_picklist_records';
        if (
            SqlTableSchemaHelper::getTableColumns($conn, $valTable) === []
            || SqlTableSchemaHelper::getTableColumns($conn, $pkTable) === []
        ) {
            return;
        }
        $code = strtoupper(trim($currency->getCode()));
        $sym = trim($currency->getSymbol());
        $label = ($sym !== '' && $sym !== $code) ? "{$code} ({$sym})" : $code;
        $qVal = SqlIdentifierValidator::quote($valTable);
        $qPk = SqlIdentifierValidator::quote($pkTable);
        $isSqlite = (string) $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';

        try {
            $pkExists = $conn->prepare("SELECT 1 FROM {$qPk} WHERE `id` = :pid LIMIT 1");
            $pkExists->execute([':pid' => self::CURRENCY_PICKLIST_ID]);
            if ($pkExists->fetchColumn() === false) {
                return;
            }
            $sql = $isSqlite
                ? "INSERT INTO {$qVal} (`picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, "
                    . "`is_default`, `is_active`, `created_by`, `owner`) VALUES "
                    . "(:pid, :val, :lbl, :sort, 'info', 'bi bi-cash-coin', :def, :act, 1, 1) "
                    . 'ON CONFLICT(`picklist_id`, `value`) DO UPDATE SET '
                    . '`label` = excluded.`label`, `is_active` = excluded.`is_active`, '
                    . '`is_default` = excluded.`is_default`'
                : "INSERT INTO {$qVal} (`picklist_id`, `value`, `label`, `sort_order`, `color`, `icon_class`, "
                    . "`is_default`, `is_active`, `created_by`, `owner`) VALUES "
                    . "(:pid, :val, :lbl, :sort, 'info', 'bi bi-cash-coin', :def, :act, 1, 1) "
                    . 'ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `is_active` = VALUES(`is_active`), '
                    . '`is_default` = VALUES(`is_default`)';
            $conn->prepare($sql)->execute([
                ':pid'  => self::CURRENCY_PICKLIST_ID,
                ':val'  => $code,
                ':lbl'  => $label,
                ':sort' => max(10, $currency->getSortOrder()),
                ':def'  => $currency->isBase() ? 1 : 0,
                ':act'  => $currency->isActive() ? 1 : 0,
            ]);
            SqlPicklistValueRepository::clearCache();
            MetadataCatalogCacheInvalidationHook::purgeTierByPrefix($tablePrefix);
        } catch (Exception $e) {
            error_log('[SqlCurrencyRateHistoryGateway] picklist #75 sync skip: ' . $e->getMessage());
        }
    }
}
