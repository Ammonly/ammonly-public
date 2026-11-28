<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Metadata;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Queries picklist option semantics with bounded LRU caching and bootstrap fallbacks.
 *
 * @phpstan-type OptionSemantics array{
 *     value: string, label: string, color: string, stage_category: string,
 *     default_probability: int|null, sla_max_hours: int|null,
 *     followup_preset: array<string, mixed>, meta: array<string, mixed>
 * }
 */
final class SqlPicklistSemanticsRepository implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 256;
    private const string PREFIX_PATTERN = '/^[phcs]_$/';
    private const string DEFAULT_CATEGORY = 'open';
    private const string DEFAULT_COLOR = 'secondary';
    private const string DEFAULT_HEX = '#4299e1';
    private const string COL_STAGE_CATEGORY = 'stage_category';
    private const string COL_DEFAULT_PROB = 'default_probability';
    private const string COL_SLA_MAX_HOURS = 'sla_max_hours';
    private const string COL_FOLLOWUP_JSON = 'followup_preset_json';
    private const string COL_META_JSON = 'meta_json';
    private const string PICKLIST_SUFFIX = 'core_picklist_records';
    private const string VALUE_SUFFIX = 'core_picklist_value_records';

    /** @var array<string, array<string, OptionSemantics>> */
    private static array $semanticsCache = [];
    /** @var array<string, mixed>|null */
    private static ?array $bootstrapConfig = null;
    private readonly string $tablePrefix;

    public function __construct(private readonly ?PDO $pdo = null, ?string $tablePrefix = null)
    {
        $this->tablePrefix = self::normalizePrefix($tablePrefix);
    }

    public static function fromActiveConnection(?string $tablePrefix = null): self
    {
        return new self(SqlModuleCatalogReader::resolveEffectivePdo(), $tablePrefix);
    }

    public static function resetMemoryState(): void
    {
        self::$semanticsCache = [];
        self::$bootstrapConfig = null;
    }

    /** @return array<string, OptionSemantics> */
    public function getOptionsSemantics(string $picklistName): array
    {
        $cleanName = strtolower(trim($picklistName));
        $defaults = self::loadBootstrapPicklist($cleanName);
        if ($this->pdo === null || $cleanName === '' || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return $defaults;
        }
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':name:' . $cleanName;
        $cached = BoundedLruMap::get(self::$semanticsCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $dbRows = $this->fetchRowsForPicklistName($this->pdo, $cleanName);
        $merged = $dbRows !== [] ? self::mergeDbRowsOverDefaults($dbRows, $defaults) : $defaults;
        BoundedLruMap::put(self::$semanticsCache, $cacheKey, $merged, self::MAX_CACHE_ENTRIES, self::class);
        return $merged;
    }

    /** @return array<string, OptionSemantics> */
    public function getOptionsSemanticsById(int $picklistId, string $fallbackPicklistName = ''): array
    {
        $defaults = $fallbackPicklistName !== '' ? self::loadBootstrapPicklist($fallbackPicklistName) : [];
        if ($this->pdo === null || $picklistId <= 0 || !SqlModuleCatalogReader::isRealDriver($this->pdo)) {
            return $defaults;
        }
        $cacheKey = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':id:' . $picklistId;
        $cached = BoundedLruMap::get(self::$semanticsCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $dbRows = $this->fetchRowsForPicklistId($this->pdo, $picklistId);
        $merged = $dbRows !== [] ? self::mergeDbRowsOverDefaults($dbRows, $defaults) : $defaults;
        BoundedLruMap::put(self::$semanticsCache, $cacheKey, $merged, self::MAX_CACHE_ENTRIES, self::class);
        return $merged;
    }

    /** @return OptionSemantics|null */
    public function getOptionSemantics(string $picklistName, string $optionValue): ?array
    {
        $options = $this->getOptionsSemantics($picklistName);
        $trimmed = trim($optionValue);
        return $options[$trimmed] ?? $options[mb_strtolower($trimmed)] ?? null;
    }

    /** @param list<string> $categories @return list<string> */
    public function getValuesByCategories(string $picklistName, array $categories): array
    {
        $wanted = array_map(static fn(string $c): string => strtolower(trim($c)), $categories);
        $matched = [];
        foreach ($this->getOptionsSemantics($picklistName) as $val => $meta) {
            if (in_array(strtolower($meta[self::COL_STAGE_CATEGORY]), $wanted, true)) {
                $matched[] = (string) $val;
            }
        }
        return $matched;
    }

    /** @return list<string> */
    public function getValuesByMetaFlag(string $picklistName, string $flagKey, bool $expected = true): array
    {
        $matched = [];
        foreach ($this->getOptionsSemantics($picklistName) as $val => $opt) {
            if (array_key_exists($flagKey, $opt['meta']) && (bool) $opt['meta'][$flagKey] === $expected) {
                $matched[] = (string) $val;
            }
        }
        return $matched;
    }

    public function getMetaFloat(string $p, string $optVal, string $key, float $default = 1.0): float
    {
        $val = $this->getOptionSemantics($p, $optVal)['meta'][$key] ?? null;
        return is_numeric($val) ? (float) $val : $default;
    }

    public function getMetaInt(string $p, string $optVal, string $key, int $default = 0): int
    {
        $val = $this->getOptionSemantics($p, $optVal)['meta'][$key] ?? null;
        return is_numeric($val) ? (int) $val : $default;
    }

    public function getMetaString(string $p, string $optVal, string $key, string $default = ''): string
    {
        $val = $this->getOptionSemantics($p, $optVal)['meta'][$key] ?? null;
        return is_scalar($val) && trim((string) $val) !== '' ? trim((string) $val) : $default;
    }

    public function getHexColor(string $p, string $optVal, string $defaultHex = self::DEFAULT_HEX): string
    {
        $opt = $this->getOptionSemantics($p, $optVal);
        if ($opt === null) {
            return $defaultHex;
        }
        $metaHex = isset($opt['meta']['hex_color']) ? trim((string) $opt['meta']['hex_color']) : '';
        $colorToken = strtolower(trim($opt['color']));
        if (str_starts_with($metaHex, '#') || str_starts_with($colorToken, '#')) {
            return str_starts_with($metaHex, '#') ? $metaHex : $colorToken;
        }
        $palette = self::loadBootstrapConfig()['color_palette_hex'] ?? [];
        return is_array($palette) && isset($palette[$colorToken]) && is_string($palette[$colorToken])
            ? $palette[$colorToken] : $defaultHex;
    }

    /** @return list<array<string, mixed>> */
    private function fetchRowsForPicklistName(PDO $pdo, string $cleanName): array
    {
        return $this->queryPicklistValuesByNames(
            $pdo,
            $this->tablePrefix,
            self::resolveCandidatePicklistNames($cleanName)
        );
    }

    /** @return list<array<string, mixed>> */
    private function fetchRowsForPicklistId(PDO $pdo, int $picklistId): array
    {
        $valTable = $this->tablePrefix . self::VALUE_SUFFIX;
        $quotedValTable = SqlIdentifierValidator::quote($valTable);
        $cols = SqlTableSchemaHelper::getTableColumns($pdo, $valTable);
        if (!isset($cols['picklist_id'], $cols['value'])) {
            return [];
        }
        $selectSql = self::buildValueSelectSql($cols, 'pv');
        $activeWhere = isset($cols['is_active']) ? ' AND pv.`is_active` = 1' : '';
        $orderSql = isset($cols['sort_order']) ? ' ORDER BY pv.`sort_order` ASC, pv.`id` ASC' : '';
        try {
            $stmt = $pdo->prepare(
                "SELECT {$selectSql} FROM {$quotedValTable} pv WHERE pv.`picklist_id` = :pid{$activeWhere}{$orderSql}"
            );
            $stmt->execute([':pid' => $picklistId]);
            /** @var list<array<string, mixed>> */
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlPicklistSemanticsRepository::fetchRowsForPicklistId] ' . $e->getMessage());
            return [];
        }
    }

    /** @param list<string> $names @return list<array<string, mixed>> */
    private function queryPicklistValuesByNames(PDO $pdo, string $pfx, array $names): array
    {
        $pkTable = $pfx . self::PICKLIST_SUFFIX;
        $valTable = $pfx . self::VALUE_SUFFIX;
        $quotedPkTable = SqlIdentifierValidator::quote($pkTable);
        $quotedValTable = SqlIdentifierValidator::quote($valTable);
        $pkCols = SqlTableSchemaHelper::getTableColumns($pdo, $pkTable);
        $valCols = SqlTableSchemaHelper::getTableColumns($pdo, $valTable);
        if (!isset($pkCols['id'], $pkCols['name'], $valCols['picklist_id'], $valCols['value'])) {
            return [];
        }
        $ph = implode(', ', array_fill(0, count($names), '?'));
        $sql = 'SELECT ' . self::buildValueSelectSql($valCols, 'pv') . " FROM {$quotedValTable} pv "
            . "INNER JOIN {$quotedPkTable} p ON p.`id` = pv.`picklist_id` WHERE LOWER(p.`name`) IN ({$ph})"
            . (isset($valCols['is_active']) ? ' AND pv.`is_active` = 1' : '')
            . (isset($valCols['sort_order']) ? ' ORDER BY pv.`sort_order` ASC, pv.`id` ASC' : '');
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($names);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlPicklistSemanticsRepository::queryPicklistValuesByNames] ' . $e->getMessage());
            return [];
        }
    }

    /** @param array<string, mixed> $cols */
    private static function buildValueSelectSql(array $cols, string $alias): string
    {
        $wanted = [
            'value', 'label', 'color', self::COL_STAGE_CATEGORY,
            self::COL_DEFAULT_PROB, self::COL_SLA_MAX_HOURS, self::COL_FOLLOWUP_JSON, self::COL_META_JSON,
        ];
        $present = array_values(array_intersect($wanted, array_keys($cols)));
        return implode(', ', array_map(
            static fn(string $c): string => SqlIdentifierValidator::quoteColumn("{$alias}.{$c}"),
            $present
        ));
    }

    /**
     * @param list<array<string, mixed>>     $dbRows
     * @param array<string, OptionSemantics> $defaults
     * @return array<string, OptionSemantics>
     */
    private static function mergeDbRowsOverDefaults(array $dbRows, array $defaults): array
    {
        $merged = $defaults;
        foreach ($dbRows as $row) {
            $val = trim((string) ($row['value'] ?? ''));
            if ($val !== '') {
                $merged[$val] = self::hydrateRow($val, $row, $defaults[$val] ?? $defaults[mb_strtolower($val)] ?? null);
            }
        }
        return $merged;
    }

    /** @param array<string, mixed> $row @param OptionSemantics|null $base @return OptionSemantics */
    private static function hydrateRow(string $val, array $row, ?array $base): array
    {
        $dbMeta = self::decodeJsonAssoc($row[self::COL_META_JSON] ?? null);
        $resolvedColor = self::nonEmptyStr($row['color'] ?? null, $base['color'] ?? self::DEFAULT_COLOR);
        $mergedMeta = array_replace($base['meta'] ?? [], $dbMeta);
        if (!isset($dbMeta['hex_color']) && $base !== null && $resolvedColor !== $base['color']) {
            unset($mergedMeta['hex_color']);
        }
        $probCol = self::COL_DEFAULT_PROB;
        $slaCol = self::COL_SLA_MAX_HOURS;
        return [
            'value' => $val,
            'label' => self::nonEmptyStr($row['label'] ?? null, $base['label'] ?? $val),
            'color' => $resolvedColor,
            self::COL_STAGE_CATEGORY => self::resolveStageCategory($row, $base),
            $probCol => self::nullableInt($row[$probCol] ?? null, $base[$probCol] ?? null),
            $slaCol => self::nullableInt($row[$slaCol] ?? null, $base[$slaCol] ?? null),
            'followup_preset' => array_replace(
                $base['followup_preset'] ?? [], self::decodeJsonAssoc($row[self::COL_FOLLOWUP_JSON] ?? null)
            ),
            'meta' => $mergedMeta,
        ];
    }

    /** @param array<string, mixed> $row @param OptionSemantics|null $base */
    private static function resolveStageCategory(array $row, ?array $base): string
    {
        $rawCat = isset($row[self::COL_STAGE_CATEGORY]) ? trim((string) $row[self::COL_STAGE_CATEGORY]) : '';
        if ($rawCat !== '' && ($rawCat !== self::DEFAULT_CATEGORY || $base === null)) {
            return $rawCat;
        }
        $fallback = $rawCat !== '' ? $rawCat : self::DEFAULT_CATEGORY;
        return $base[self::COL_STAGE_CATEGORY] ?? $fallback;
    }

    private static function nonEmptyStr(mixed $raw, string $fallback): string
    {
        return is_scalar($raw) && trim((string) $raw) !== '' ? (string) $raw : $fallback;
    }

    private static function nullableInt(mixed $raw, ?int $fallback): ?int
    {
        return is_numeric($raw) ? (int) $raw : $fallback;
    }

    /** @return array<string, mixed> */
    private static function decodeJsonAssoc(mixed $raw): array
    {
        $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, OptionSemantics> */
    private static function loadBootstrapPicklist(string $cleanName): array
    {
        $result = [];
        foreach (self::findRawBootstrapList($cleanName) as $val => $entry) {
            if (is_array($entry)) {
                $strVal = (string) $val;
                $result[$strVal] = self::hydrateBootstrapEntry($strVal, $entry);
            }
        }
        return $result;
    }

    /** @return array<int|string, mixed> */
    private static function findRawBootstrapList(string $cleanName): array
    {
        $cfg = self::loadBootstrapConfig();
        $picklists = is_array($cfg['picklists'] ?? null) ? $cfg['picklists'] : [];
        $aliases = is_array($cfg['picklist_aliases'] ?? null) ? $cfg['picklist_aliases'] : [];
        $aliasKey = isset($aliases[$cleanName]) && is_string($aliases[$cleanName]) ? $aliases[$cleanName] : '';
        $found = $picklists[$cleanName] ?? ($aliasKey !== '' ? ($picklists[$aliasKey] ?? []) : []);
        return is_array($found) ? $found : [];
    }

    /** @param array<string, mixed> $entry @return OptionSemantics */
    private static function hydrateBootstrapEntry(string $strVal, array $entry): array
    {
        return [
            'value' => $strVal, 'label' => isset($entry['label']) ? (string) $entry['label'] : $strVal,
            'color' => isset($entry['color']) ? (string) $entry['color'] : self::DEFAULT_COLOR,
            self::COL_STAGE_CATEGORY => (string) ($entry[self::COL_STAGE_CATEGORY] ?? self::DEFAULT_CATEGORY),
            self::COL_DEFAULT_PROB => self::nullableInt($entry[self::COL_DEFAULT_PROB] ?? null, null),
            self::COL_SLA_MAX_HOURS => self::nullableInt($entry[self::COL_SLA_MAX_HOURS] ?? null, null),
            'followup_preset' => is_array($entry['followup_preset'] ?? null) ? $entry['followup_preset'] : [],
            'meta' => is_array($entry['meta'] ?? null) ? $entry['meta'] : [],
        ];
    }

    /** @return list<string> */
    private static function resolveCandidatePicklistNames(string $cleanName): array
    {
        $aliases = self::loadBootstrapConfig()['picklist_aliases'] ?? [];
        $candidates = [$cleanName];
        if (is_array($aliases) && isset($aliases[$cleanName]) && is_string($aliases[$cleanName])) {
            $candidates[] = $aliases[$cleanName];
        }
        if ($cleanName === 'priority') {
            $candidates[] = 'ticket_priority';
        }
        return array_values(array_unique($candidates));
    }

    /** @return array<string, mixed> */
    private static function loadBootstrapConfig(): array
    {
        if (self::$bootstrapConfig === null) {
            $file = dirname(__DIR__, 5) . '/config/engine/picklist_defaults.php';
            $loaded = is_file($file) ? require $file : [];
            self::$bootstrapConfig = is_array($loaded) ? $loaded : [];
        }
        return self::$bootstrapConfig;
    }

    private static function normalizePrefix(?string $prefix): string
    {
        $trimmed = trim((string) ($prefix ?? ''));
        $candidate = $trimmed === ''
            ? (new TierPrefixResolver())->resolvePrefix()
            : rtrim($trimmed, '_') . '_';
        if (preg_match(self::PREFIX_PATTERN, $candidate) !== 1) {
            throw new InvalidArgumentException(
                sprintf('Invalid tier table prefix "%s". Expected one of p_, h_, c_, s_.', $prefix ?? $candidate)
            );
        }

        return $candidate;
    }
}
