<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Infrastructure\Provider;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Metadata\SqlPicklistSemanticsRepository;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Settings\Domain\Contract\SettingOptionsProviderInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * SQL-backed implementation of `SettingOptionsProviderInterface` querying `#87 currencies`,
 * `#17 system_languages`, and `#19 system_picklists` with `config/` fallbacks when `$pdo === null`.
 */
final readonly class SqlSettingOptionsProvider implements SettingOptionsProviderInterface
{
    private string $tablePrefix;

    public function __construct(
        private ?PDO $pdo = null,
        ?string $tablePrefix = null,
    ) {
        $trimmed = trim((string) ($tablePrefix ?? ''));
        $candidate = $trimmed !== '' ? rtrim($trimmed, '_') . '_' : (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = TierRegistry::isValidPrefix($candidate)
            ? $candidate
            : AppTier::controlPlane()->prefix();
    }

    /** {@inheritdoc} */
    public function getCurrencyOptions(): array
    {
        if ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            foreach (array_unique([$this->tablePrefix, ...TierRegistry::prefixes()]) as $pfx) {
                $rows = $this->queryActiveCurrencies($this->pdo, $pfx . 'mod_currencies_records');
                if ($rows !== []) {
                    return $rows;
                }
            }
        }

        $defaults = self::loadSelectDefaults()['fallback_currencies'] ?? [];

        return is_array($defaults) ? $defaults : [];
    }

    /** {@inheritdoc} */
    public function getLanguageOptions(): array
    {
        if ($this->pdo !== null && SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            foreach (array_unique([AppTier::controlPlane()->prefix(), $this->tablePrefix]) as $pfx) {
                $rows = $this->queryActiveLanguages($this->pdo, $pfx . 'core_language_records');
                if ($rows !== []) {
                    return $rows;
                }
            }
        }

        $defaults = self::loadSelectDefaults()['fallback_languages'] ?? [];

        return is_array($defaults) ? $defaults : [];
    }

    /** {@inheritdoc} */
    public function getPicklistOptions(string $picklistName): array
    {
        $semantics = new SqlPicklistSemanticsRepository($this->pdo, $this->tablePrefix);
        $options = [];
        foreach ($semantics->getOptionsSemantics($picklistName) as $val => $meta) {
            $options[] = [
                'value' => (string) $val,
                'label' => $meta['label'] !== '' ? $meta['label'] : (string) $val,
            ];
        }

        return $options;
    }

    public function hasActiveModules(array $moduleNames, string $tierCode, string $targetPrefix = ''): bool
    {
        $defaultActive = in_array(strtolower(trim($tierCode)), TierRegistry::names(), true);
        if ($this->pdo === null || $moduleNames === []) {
            return $defaultActive;
        }
        $prefix = $targetPrefix !== '' ? $targetPrefix : $this->tablePrefix;
        try {
            $safeTable = SqlIdentifierValidator::assertIdentifier($prefix . 'core_module_records');
            if (SqlTableSchemaHelper::getTableColumns($this->pdo, $safeTable) !== []) {
                $placeholders = implode(',', array_fill(0, count($moduleNames), '?'));
                $stmt = $this->pdo->prepare(
                    "SELECT 1 FROM `{$safeTable}` WHERE `name` IN ({$placeholders}) AND `special_access` = 1 LIMIT 1"
                );
                $stmt->execute(array_values($moduleNames));
                $defaultActive = $stmt->fetchColumn() !== false;
                $stmt->closeCursor();
            }
        } catch (PDOException $e) {
            error_log('[SqlSettingOptionsProvider::hasActiveModules] ' . $e->getMessage());
        }

        return $defaultActive;
    }

    /** @return list<array{value: string, label: string}> */
    private function queryActiveCurrencies(PDO $pdo, string $table): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        if (!isset($cols['code'])) {
            return [];
        }
        $nameCol = isset($cols['name']) ? '`name`' : '`code` AS `name`';
        $where = isset($cols['is_active']) ? 'WHERE `is_active` = 1' : '';
        $order = isset($cols['sort_order']) ? 'ORDER BY `sort_order` ASC, `code` ASC' : 'ORDER BY `code` ASC';
        try {
            $stmt = $pdo->query("SELECT `code`, {$nameCol} FROM `{$safeTable}` {$where} {$order}");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $out = [];
            foreach ($rows as $r) {
                $code = strtoupper(trim((string) ($r['code'] ?? '')));
                $name = trim((string) ($r['name'] ?? $code));
                if ($code !== '') {
                    $lbl = ($name !== '' && $name !== $code) ? "{$code} — {$name}" : $code;
                    $out[] = ['value' => $code, 'label' => $lbl];
                }
            }

            return $out;
        } catch (PDOException $e) {
            error_log('[SqlSettingOptionsProvider::queryActiveCurrencies] ' . $e->getMessage());

            return [];
        }
    }

    /** @return list<array{value: string, label: string}> */
    private function queryActiveLanguages(PDO $pdo, string $table): array
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $safeTable);
        if (!isset($cols['code'])) {
            return [];
        }
        $nameCol = isset($cols['name']) ? '`name`' : '`code` AS `name`';
        $whereParts = [];
        if (isset($cols['is_active'])) {
            $whereParts[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $whereParts[] = '`special_access` != 3';
        }
        $whereSql = $whereParts !== [] ? 'WHERE ' . implode(' AND ', $whereParts) : '';
        $order = isset($cols['sort_order']) ? 'ORDER BY `sort_order` ASC, `code` ASC' : 'ORDER BY `code` ASC';
        try {
            $stmt = $pdo->query("SELECT `code`, {$nameCol} FROM `{$safeTable}` {$whereSql} {$order}");
            $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $out = [];
            foreach ($rows as $r) {
                $code = strtolower(trim((string) ($r['code'] ?? '')));
                $name = trim((string) ($r['name'] ?? strtoupper($code)));
                if ($code !== '') {
                    $out[] = ['value' => $code, 'label' => sprintf('%s (%s)', $name, strtoupper($code))];
                }
            }

            return $out;
        } catch (PDOException $e) {
            error_log('[SqlSettingOptionsProvider::queryActiveLanguages] ' . $e->getMessage());

            return [];
        }
    }

    /** @return array<string, mixed> */
    private static function loadSelectDefaults(): array
    {
        $file = dirname(__DIR__, 5) . '/config/engine/setting_select_defaults.php';
        $loaded = is_file($file) ? require $file : [];

        return is_array($loaded) ? $loaded : [];
    }
}
