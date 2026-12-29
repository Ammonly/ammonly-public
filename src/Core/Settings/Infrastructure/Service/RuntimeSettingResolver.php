<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Settings\Infrastructure\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\FallbackPdoResolver;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Metadata\SqlModuleCatalogReader;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use PDO;
use PDOException;

/**
 * Resolves runtime integer, float, string, list, and JSON parameters from `#8 settings_parameters`
 * (`*_core_settings_records`) with bounded LRU caching and bootstrap fallbacks (`config/engine/limits.php`).
 */
final class RuntimeSettingResolver implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;
    private const string COL_SETTING_KEY = 'setting_key';
    private const string COL_SETTING_VALUE = 'setting_value';
    private const string COL_SPECIAL_ACCESS = 'special_access';
    private const string SETTINGS_TABLE_SUFFIX = 'core_settings_records';

    /** @var array<string, string|null> */
    private static array $rawCache = [];

    /** @var array<string, mixed>|null */
    private static ?array $bootstrapLimits = null;

    private static ?PDO $cachedDefaultPdo = null;
    private static bool $defaultPdoProbed = false;

    public static function resetMemoryState(): void
    {
        self::$rawCache = [];
        self::$bootstrapLimits = null;
        self::$cachedDefaultPdo = null;
        self::$defaultPdoProbed = false;
    }

    /**
     * Resolves a positive integer setting from `{prefix}core_settings_records`, falling back to
     * `p_core_settings_records` and finally `config/engine/limits.php`.
     */
    public static function getInt(
        string $key,
        ?PDO $pdo = null,
        ?string $prefix = null,
        ?int $maxBound = null
    ): int {
        $fallback = self::getBootstrapInt($key);
        $raw = self::resolveRawSetting($key, $pdo, $prefix);
        $resolved = ($raw !== null && is_numeric(trim($raw)) && (int) trim($raw) > 0)
            ? (int) trim($raw)
            : $fallback;

        return self::clamp($resolved, $maxBound);
    }

    /**
     * Resolves a non-negative floating-point setting from DB or `config/engine/limits.php`.
     */
    public static function getFloat(
        string $key,
        ?PDO $pdo = null,
        ?string $prefix = null,
        float $default = 0.0
    ): float {
        $limits = self::loadBootstrapLimits();
        $fallback = isset($limits[$key]) && is_numeric($limits[$key]) ? (float) $limits[$key] : $default;
        $raw = self::resolveRawSetting($key, $pdo, $prefix);

        return ($raw !== null && is_numeric(trim($raw))) ? (float) trim($raw) : $fallback;
    }

    /**
     * Resolves a non-empty string setting from DB or `config/engine/limits.php`.
     */
    public static function getString(
        string $key,
        ?PDO $pdo = null,
        ?string $prefix = null,
        string $default = ''
    ): string {
        $limits = self::loadBootstrapLimits();
        $fallback = isset($limits[$key]) && is_string($limits[$key]) && trim($limits[$key]) !== ''
            ? trim($limits[$key])
            : $default;
        $raw = self::resolveRawSetting($key, $pdo, $prefix);

        return ($raw !== null && trim($raw) !== '') ? trim($raw) : $fallback;
    }

    /**
     * Resolves a list of positive integers (e.g. allowed page sizes) from DB settings or bootstrap config.
     *
     * @return list<int>
     */
    public static function getIntList(string $key, ?PDO $pdo = null, ?string $prefix = null): array
    {
        $limits = self::loadBootstrapLimits();
        $defaultList = [];
        if (is_array($limits[$key] ?? null)) {
            foreach ($limits[$key] as $item) {
                if (is_numeric($item) && (int) $item > 0) {
                    $defaultList[] = (int) $item;
                }
            }
        }

        $raw = self::resolveRawSetting($key, $pdo, $prefix);
        if ($raw === null || trim($raw) === '') {
            return $defaultList;
        }
        $parsed = self::parsePositiveIntList($raw);

        return $parsed !== [] ? $parsed : $defaultList;
    }

    /**
     * Resolves a list of normalized lowercase non-empty strings (CSV or JSON array) from DB or bootstrap config.
     *
     * @return list<string>
     */
    public static function getStringList(string $key, ?PDO $pdo = null, ?string $prefix = null): array
    {
        $limits = self::loadBootstrapLimits();
        $defaultList = [];
        if (is_array($limits[$key] ?? null)) {
            foreach ($limits[$key] as $item) {
                if (is_scalar($item) && trim((string) $item) !== '') {
                    $defaultList[] = strtolower(trim((string) $item));
                }
            }
        }

        $raw = self::resolveRawSetting($key, $pdo, $prefix);
        if ($raw === null || trim($raw) === '') {
            return $defaultList;
        }
        $parsed = self::parseNormalizedStringList($raw);

        return $parsed !== [] ? $parsed : $defaultList;
    }

    /**
     * Resolves a JSON associative array setting from DB, falling back to `$default`.
     *
     * @param array<string, mixed> $default
     * @return array<string, mixed>
     */
    public static function getJson(
        string $key,
        ?PDO $pdo = null,
        ?string $prefix = null,
        array $default = []
    ): array {
        $raw = self::resolveRawSetting($key, $pdo, $prefix);
        if ($raw === null || trim($raw) === '') {
            return $default;
        }
        $decoded = json_decode(trim($raw), true);

        return is_array($decoded) ? $decoded : $default;
    }

    /**
     * Resolves a boolean setting (`1`/`true`/`yes`/`on` vs `0`/`false`/`no`/`off`) from DB or `limits.php`.
     */
    public static function getBool(
        string $key,
        ?PDO $pdo = null,
        ?string $prefix = null,
        bool $default = false
    ): bool {
        $limits = self::loadBootstrapLimits();
        $fallback = array_key_exists($key, $limits) ? filter_var($limits[$key], FILTER_VALIDATE_BOOLEAN) : $default;
        $raw = self::resolveRawSetting($key, $pdo, $prefix);
        if ($raw === null || trim($raw) === '') {
            return $fallback;
        }
        $normalized = strtolower(trim($raw));
        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        return in_array($normalized, ['0', 'false', 'no', 'off'], true) ? false : $fallback;
    }

    public static function getBootstrapInt(string $key, int $default = 1): int
    {
        $limits = self::loadBootstrapLimits();
        $val = $limits[$key] ?? $default;

        return is_numeric($val) && (int) $val > 0 ? (int) $val : $default;
    }

    public static function getBootstrapString(string $key, string $default = ''): string
    {
        $limits = self::loadBootstrapLimits();
        $val = $limits[$key] ?? null;

        return is_string($val) && trim($val) !== '' ? trim($val) : $default;
    }

    private static function resolveRawSetting(string $key, ?PDO $pdo, ?string $prefix): ?string
    {
        $effectivePdo = $pdo ?? self::resolveDefaultPdo();
        if ($effectivePdo === null) {
            return null;
        }

        $effectivePrefix = self::normalizePrefix($prefix);
        $cacheKey = spl_object_id($effectivePdo) . ':' . $effectivePrefix . ':' . $key;
        if (BoundedLruMap::has(self::$rawCache, $cacheKey)) {
            return BoundedLruMap::get(self::$rawCache, $cacheKey);
        }

        $controlPlane = AppTier::controlPlane();
        $raw = self::querySettingValue($effectivePdo, $effectivePrefix . self::SETTINGS_TABLE_SUFFIX, $key);
        if ($raw === null && $effectivePrefix !== $controlPlane->prefix()) {
            $raw = self::querySettingValue($effectivePdo, $controlPlane->coreTable('settings_records'), $key);
        }
        BoundedLruMap::put(self::$rawCache, $cacheKey, $raw, self::MAX_CACHE_ENTRIES, self::class);

        return $raw;
    }

    /** @return array<string, mixed> */
    private static function loadBootstrapLimits(): array
    {
        if (self::$bootstrapLimits !== null) {
            return self::$bootstrapLimits;
        }

        $file = dirname(__DIR__, 5) . '/config/engine/limits.php';
        $loaded = is_file($file) ? require $file : [];
        self::$bootstrapLimits = is_array($loaded) ? $loaded : [];

        return self::$bootstrapLimits;
    }

    private static function resolveDefaultPdo(): ?PDO
    {
        if (!self::$defaultPdoProbed) {
            self::$defaultPdoProbed = true;
            self::$cachedDefaultPdo = FallbackPdoResolver::resolveDefaultConnection();
        }

        return self::$cachedDefaultPdo;
    }

    private static function normalizePrefix(?string $prefix): string
    {
        $trimmed = trim((string) ($prefix ?? ''));
        if ($trimmed === '') {
            return (new TierPrefixResolver())->resolvePrefix();
        }

        $candidate = strtolower(rtrim($trimmed, '_')) . '_';

        return (TierRegistry::isValidPrefix($candidate)
            || SqlIdentifierValidator::isValid($candidate . self::SETTINGS_TABLE_SUFFIX))
            ? $candidate
            : AppTier::controlPlane()->prefix();
    }

    private static function querySettingValue(PDO $pdo, string $table, string $key): ?string
    {
        $safeTable = SqlIdentifierValidator::assertIdentifier($table);
        $cols = SqlModuleCatalogReader::isRealDriver($pdo)
            ? SqlTableSchemaHelper::getTableColumns($pdo, $safeTable)
            : [];
        if (!isset($cols[self::COL_SETTING_KEY], $cols[self::COL_SETTING_VALUE])) {
            return null;
        }

        $where = isset($cols[self::COL_SPECIAL_ACCESS])
            ? '`setting_key` = :k AND `special_access` = 1'
            : '`setting_key` = :k';

        try {
            $stmt = $pdo->prepare("SELECT `setting_value` FROM `{$safeTable}` WHERE {$where} LIMIT 1");
            $stmt->execute([':k' => $key]);
            $val = $stmt->fetchColumn();

            return ($val !== false && is_scalar($val)) ? (string) $val : null;
        } catch (PDOException $e) {
            error_log('[RuntimeSettingResolver] setting lookup failed: ' . $e->getMessage());

            return null;
        }
    }

    /** @return list<int> */
    private static function parsePositiveIntList(string $raw): array
    {
        $trimmed = trim($raw);
        $items = str_starts_with($trimmed, '[') ? json_decode($trimmed, true) : explode(',', $trimmed);
        if (!is_array($items)) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (is_numeric($item) && (int) $item > 0) {
                $result[] = (int) $item;
            }
        }

        return array_values(array_unique($result));
    }

    /** @return list<string> */
    private static function parseNormalizedStringList(string $raw): array
    {
        $trimmed = trim($raw);
        $items = str_starts_with($trimmed, '[') ? json_decode($trimmed, true) : explode(',', $trimmed);
        if (!is_array($items)) {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $result[] = strtolower(trim((string) $item, " \t\n\r\0\x0B."));
            }
        }

        return array_values(array_unique(array_filter($result, static fn(string $s): bool => $s !== '')));
    }

    private static function clamp(int $value, ?int $maxBound): int
    {
        $positive = $value > 0 ? $value : 1;

        return ($maxBound !== null && $maxBound > 0 && $positive > $maxBound) ? $maxBound : $positive;
    }
}
