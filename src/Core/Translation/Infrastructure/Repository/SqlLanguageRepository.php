<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL persistence implementation of LanguageRepositoryInterface with bounded L1 LRU and epoch-invalidated APCu L2.
 *
 * @package App\Core\Translation\Infrastructure\Repository
 */
final class SqlLanguageRepository implements LanguageRepositoryInterface, ResettableCacheInterface
{
    public const string APCU_EPOCH_KEY = 'ammonly_sql_language_epoch';
    private const int MAX_CACHE_ENTRIES = 64;
    private const int APCU_TTL_SECONDS = 300;

    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $activeLanguagesCache = [];

    /** @var array<string, array<string, mixed>> */
    private static array $languageByIdCache = [];

    private readonly string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null,
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    public static function clearCache(): void
    {
        self::$activeLanguagesCache = [];
        self::$languageByIdCache = [];
        self::bumpApcuEpoch();
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    public static function bumpApcuEpoch(): void
    {
        if (!self::isApcuEnabled() || !function_exists('apcu_store')) {
            return;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
        apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
    }

    /** {@inheritdoc} */
    public function getActiveLanguages(): array
    {
        $l1Key = spl_object_id($this->pdo) . ':' . $this->tablePrefix;
        $cached = BoundedLruMap::get(self::$activeLanguagesCache, $l1Key);
        if (is_array($cached)) {
            return $cached;
        }

        $apcuKey = $this->resolveApcuKey('active');
        $apcuLanguages = $this->readApcuArray($apcuKey);
        if ($apcuLanguages !== null) {
            /** @var array<string, array<string, mixed>> $apcuLanguages */
            return $this->rememberActiveLanguages($l1Key, $apcuLanguages);
        }

        $tableName = $this->tablePrefix . 'core_language_records';
        $languages = $this->loadActiveLanguagesFromDb($tableName);
        if ($languages !== null) {
            $this->writeApcuArray($apcuKey, $languages);
            $this->rememberActiveLanguages($l1Key, $languages);
        }

        return $languages ?? [];
    }

    /** {@inheritdoc} */
    public function findLanguage(int $id): ?array
    {
        $l1Key = spl_object_id($this->pdo) . ':' . $this->tablePrefix . ':' . $id;
        $cached = BoundedLruMap::get(self::$languageByIdCache, $l1Key);
        if (is_array($cached)) {
            return $cached;
        }

        $apcuKey = $this->resolveApcuKey('id:' . $id);
        $apcuRow = $this->readApcuArray($apcuKey);
        if ($apcuRow !== null) {
            return $this->rememberLanguageById($l1Key, $apcuRow);
        }

        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_language_records');
        $sql = 'SELECT `id`, `code`, `name`, `native_name`, `flag_icon`, `is_default`, `is_active` '
            . "FROM {$quotedTable} WHERE `id` = :id LIMIT 1";
        $resolved = null;

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $this->writeApcuArray($apcuKey, $row);
                $resolved = $this->rememberLanguageById($l1Key, $row);
            }
        } catch (Exception $e) {
            error_log('[SqlLanguageRepository] findLanguage error: ' . $e->getMessage());
        }

        return $resolved;
    }

    /**
     * @param array<string, array<string, mixed>> $languages
     * @return array<string, array<string, mixed>>
     */
    private function rememberActiveLanguages(string $l1Key, array $languages): array
    {
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(self::$activeLanguagesCache, $l1Key, $languages, self::MAX_CACHE_ENTRIES, self::class);

        return $languages;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function rememberLanguageById(string $l1Key, array $row): array
    {
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(self::$languageByIdCache, $l1Key, $row, self::MAX_CACHE_ENTRIES, self::class);

        return $row;
    }

    /** @return array<string, array<string, mixed>>|null */
    private function loadActiveLanguagesFromDb(string $tableName): ?array
    {
        $quotedTable = SqlIdentifierValidator::quote($tableName);
        try {
            return $this->queryLanguagesWithLifecycleFilter($quotedTable);
        } catch (Exception $e) {
            if ($this->isMissingColumnError($e)) {
                return $this->queryLegacyActiveLanguages($quotedTable);
            }
            error_log('[SqlLanguageRepository] getActiveLanguages error: ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function queryLanguagesWithLifecycleFilter(string $quotedTable): array
    {
        $sql = 'SELECT `id`, `code`, `locale`, `name`, `native_name`, `flag_icon`, `is_default`, `sort_order` '
            . "FROM {$quotedTable} "
            . "WHERE `is_active` = 1 AND `status` = 'active' AND `special_access` = 1 "
            . 'ORDER BY `sort_order` ASC, `id` ASC';

        return $this->fetchLanguageMap($sql);
    }

    /** @return array<string, array<string, mixed>>|null */
    private function queryLegacyActiveLanguages(string $quotedTable): ?array
    {
        $sql = 'SELECT `id`, `code`, `name`, `native_name`, `flag_icon`, `is_default`, `sort_order` '
            . "FROM {$quotedTable} WHERE `is_active` = 1 ORDER BY `sort_order` ASC, `id` ASC";
        try {
            return $this->fetchLanguageMap($sql);
        } catch (Exception $e) {
            error_log('[SqlLanguageRepository] getActiveLanguages legacy fallback error: ' . $e->getMessage());

            return null;
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function fetchLanguageMap(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        $languages = [];
        if ($stmt !== false) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $code = (string) ($row['code'] ?? '');
                if ($code === '') {
                    continue;
                }
                $languages[$code] = [
                    'id'          => (int) ($row['id'] ?? 0),
                    'code'        => $code,
                    'locale'      => (string) ($row['locale'] ?? $code),
                    'name'        => (string) ($row['name'] ?? ''),
                    'native_name' => (string) ($row['native_name'] ?? ''),
                    'flag_icon'   => (string) ($row['flag_icon'] ?? ''),
                    'is_default'  => (bool) ($row['is_default'] ?? false),
                    'sort_order'  => (int) ($row['sort_order'] ?? 0),
                ];
            }
        }

        return $languages;
    }

    private function isMissingColumnError(Exception $e): bool
    {
        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'no such column') || str_contains($msg, 'unknown column');
    }

    private static function isApcuEnabled(): bool
    {
        return PHP_SAPI !== 'cli' && function_exists('apcu_enabled') && apcu_enabled();
    }

    private function resolveApcuKey(string $suffix): ?string
    {
        if (!self::isApcuEnabled() || (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_sql_language_v1:{$epoch}:{$this->tablePrefix}:{$suffix}";
    }

    /** @return array<string, mixed>|null */
    private function readApcuArray(?string $apcuKey): ?array
    {
        if ($apcuKey === null || !function_exists('apcu_fetch')) {
            return null;
        }
        $hit = false;
        $val = apcu_fetch($apcuKey, $hit);

        return ($hit && is_array($val)) ? $val : null;
    }

    /** @param array<string, mixed> $value */
    private function writeApcuArray(?string $apcuKey, array $value): void
    {
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $value, self::APCU_TTL_SECONDS);
        }
    }
}
