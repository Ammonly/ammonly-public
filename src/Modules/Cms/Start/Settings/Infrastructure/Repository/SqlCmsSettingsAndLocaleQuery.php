<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Start\Settings\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Modules\Cms\Start\Settings\Application\Service\CmsTierContext;
use PDO;
use PDOException;

/**
 * Executes schema-aware storefront settings (`<prefix>core_settings_records`) and active language
 * (`<prefix>core_language_records`) lookups with fail-safe empty fallbacks.
 *
 * @package App\Modules\Cms\Start\Settings\Infrastructure\Repository
 */
final readonly class SqlCmsSettingsAndLocaleQuery
{
    private string $tablePrefix;

    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $defaultPrefix = CmsTierContext::prefix();
        $cleaned = preg_replace('/\W/', '', $tablePrefix ?? $defaultPrefix) ?? $defaultPrefix;
        $this->tablePrefix = $cleaned !== '' ? $cleaned : $defaultPrefix;
    }

    /**
     * Resolves an integration/system setting value from environment or tier-prefixed `core_settings_records`.
     * Returns empty string safely when unconfigured or unavailable (Zero Hardcoded External Domains Imperative).
     */
    public function resolveConfiguredSettingValue(string $settingKey, string $envKey = ''): string
    {
        $envVal = $envKey !== '' ? getenv($envKey) : false;
        if (is_string($envVal) && trim($envVal) !== '') {
            return trim($envVal);
        }

        $cleanKey = trim($settingKey);
        if ($cleanKey === '') {
            return '';
        }

        return $this->querySettingValue($cleanKey);
    }

    /**
     * Fetches active storefront settings from `<prefix>core_settings_records` as a flat key-value map.
     *
     * @return array<string, string>
     */
    public function fetchStorefrontSettingsMap(?string $settingsTable = null): array
    {
        $resolvedTable = $settingsTable !== null && trim($settingsTable) !== ''
            ? $settingsTable
            : $this->tablePrefix . 'core_settings_records';
        $safeTable = SqlIdentifierValidator::quote($resolvedTable);

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `setting_key`, `setting_value` FROM {$safeTable} WHERE `special_access` = 1"
            );
            $stmt->execute();
            /** @var list<array{setting_key?: mixed, setting_value?: mixed}> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $map = [];
            foreach ($rows as $row) {
                $key = is_string($row['setting_key'] ?? null) ? trim($row['setting_key']) : '';
                if ($key !== '') {
                    $map[$key] = is_scalar($row['setting_value'] ?? null)
                        ? trim((string) $row['setting_value'])
                        : '';
                }
            }

            return $map;
        } catch (PDOException $e) {
            error_log('[SqlCmsSettingsAndLocaleQuery] fetchStorefrontSettingsMap error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Resolves active 2-letter storefront language codes from `#17` (`<prefix>core_language_records`),
     * returning `[]` when the table is not yet hydrated so callers fall back to `config/cms/defaults.php`.
     *
     * @return list<string>
     */
    public function fetchActiveLanguageCodes(?string $languageTable = null): array
    {
        $resolvedTable = $languageTable !== null && trim($languageTable) !== ''
            ? $languageTable
            : $this->tablePrefix . 'core_language_records';
        $cols = SqlTableSchemaHelper::getTableColumns($this->pdo, $resolvedTable);
        if (!isset($cols['code'])) {
            return [];
        }
        $safeTable = SqlIdentifierValidator::quote($resolvedTable);
        $conditions = [];
        if (isset($cols['is_active'])) {
            $conditions[] = '`is_active` = 1';
        }
        if (isset($cols['special_access'])) {
            $conditions[] = '`special_access` = 1';
        }
        $whereSql = $conditions !== [] ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $orderParts = [];
        if (isset($cols['is_default'])) {
            $orderParts[] = '`is_default` DESC';
        }
        if (isset($cols['sort_order'])) {
            $orderParts[] = '`sort_order` ASC';
        }
        $orderParts[] = '`id` ASC';
        $orderSql = 'ORDER BY ' . implode(', ', $orderParts);

        try {
            $stmt = $this->pdo->query("SELECT `code` FROM {$safeTable} {$whereSql} {$orderSql}");
            $rawCodes = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];

            return $this->normalizeShortLocaleCodes($rawCodes);
        } catch (PDOException $e) {
            error_log('[SqlCmsSettingsAndLocaleQuery] fetchActiveLanguageCodes error: ' . $e->getMessage());

            return [];
        }
    }

    private function querySettingValue(string $cleanKey): string
    {
        $safeSettingsTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_settings_records');

        try {
            $stmt = $this->pdo->prepare(
                "SELECT `setting_value` FROM {$safeSettingsTable} "
                . 'WHERE `setting_key` = :key AND `special_access` = 1 LIMIT 1'
            );
            $stmt->execute([':key' => $cleanKey]);
            $val = $stmt->fetchColumn();

            return is_string($val) ? trim($val) : '';
        } catch (PDOException) {
            return '';
        }
    }

    /**
     * @param array<int, mixed> $rawCodes
     * @return list<string>
     */
    private function normalizeShortLocaleCodes(array $rawCodes): array
    {
        $codes = [];
        foreach ($rawCodes as $raw) {
            $short = is_scalar($raw) ? strtolower(substr(trim((string) $raw), 0, 2)) : '';
            if (preg_match('/^[a-z]{2}$/', $short) === 1 && !in_array($short, $codes, true)) {
                $codes[] = $short;
            }
        }

        return $codes;
    }
}
