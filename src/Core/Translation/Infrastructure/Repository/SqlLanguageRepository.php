<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Translation\Domain\Repository\LanguageRepositoryInterface;
use Exception;
use PDO;

/**
 * SQL persistence implementation of LanguageRepositoryInterface.
 *
 * @package App\Core\Translation\Infrastructure\Repository
 */
final class SqlLanguageRepository implements LanguageRepositoryInterface, ResettableCacheInterface
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private static array $activeLanguagesCache = [];

    /** @var array<string, array<string, mixed>> */
    private static array $languageByIdCache = [];

    private readonly string $tablePrefix;

    /**
     * SqlLanguageRepository constructor.
     *
     * @param PDO         $pdo         PDO database connection instance.
     * @param string|null $tablePrefix Optional database table prefix.
     */
    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolvedPrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        $this->tablePrefix = SqlIdentifierValidator::assertIdentifier($resolvedPrefix, 'table_prefix');
    }

    public static function clearCache(): void
    {
        self::$activeLanguagesCache = [];
        self::$languageByIdCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * {@inheritdoc}
     */
    public function getActiveLanguages(): array
    {
        if (isset(self::$activeLanguagesCache[$this->tablePrefix])) {
            return self::$activeLanguagesCache[$this->tablePrefix];
        }

        $tableName = $this->tablePrefix . 'core_language_records';

        try {
            $languages = $this->queryLanguagesWithLifecycleFilter($tableName);
            RuntimeMemoryRegistry::register(self::class);
            self::$activeLanguagesCache[$this->tablePrefix] = $languages;
        } catch (Exception $e) {
            if ($this->isMissingColumnError($e)) {
                $languages = $this->queryLegacyActiveLanguages($tableName);
            } else {
                error_log('[SqlLanguageRepository] getActiveLanguages error: ' . $e->getMessage());
                $languages = [];
            }
        }

        return $languages;
    }

    /** @return array<string, array<string, mixed>> */
    private function queryLanguagesWithLifecycleFilter(string $tableName): array
    {
        $sql = "SELECT `id`, `code`, `locale`, `name`, `native_name`, `flag_icon`, `is_default`, `sort_order`
                FROM `{$tableName}`
                WHERE `is_active` = 1 AND `status` = 'active' AND `special_access` = 1
                ORDER BY `sort_order` ASC, `id` ASC";

        return $this->fetchLanguageMap($sql);
    }

    /** @return array<string, array<string, mixed>> */
    private function queryLegacyActiveLanguages(string $tableName): array
    {
        $sql = "SELECT `id`, `code`, `name`, `native_name`, `flag_icon`, `is_default`, `sort_order`
                FROM `{$tableName}`
                WHERE `is_active` = 1
                ORDER BY `sort_order` ASC, `id` ASC";
        try {
            $languages = $this->fetchLanguageMap($sql);
            RuntimeMemoryRegistry::register(self::class);
            self::$activeLanguagesCache[$this->tablePrefix] = $languages;
            return $languages;
        } catch (Exception $e) {
            error_log('[SqlLanguageRepository] getActiveLanguages legacy fallback error: ' . $e->getMessage());
            return [];
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function fetchLanguageMap(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        $languages = [];
        if ($stmt !== false) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $code = (string) $row['code'];
                $languages[$code] = [
                    'id'          => (int) $row['id'],
                    'code'        => $code,
                    'locale'      => (string) ($row['locale'] ?? $code),
                    'name'        => (string) $row['name'],
                    'native_name' => (string) $row['native_name'],
                    'flag_icon'   => (string) $row['flag_icon'],
                    'is_default'  => (bool) $row['is_default'],
                    'sort_order'  => (int) $row['sort_order'],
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

    /**
     * {@inheritdoc}
     */
    public function findLanguage(int $id): ?array
    {
        $cacheKey = $this->tablePrefix . ':' . $id;
        if (isset(self::$languageByIdCache[$cacheKey])) {
            return self::$languageByIdCache[$cacheKey];
        }

        $tableName = $this->tablePrefix . 'core_language_records';
        $sql = "SELECT `id`, `code`, `name`, `native_name`, `flag_icon`, `is_default`, `is_active`
                FROM `{$tableName}`
                WHERE `id` = :id LIMIT 1";

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            $result = is_array($row) ? $row : null;
            if ($result !== null) {
                RuntimeMemoryRegistry::register(self::class);
                self::$languageByIdCache[$cacheKey] = $result;
            }

            return $result;
        } catch (Exception $e) {
            error_log('[SqlLanguageRepository] findLanguage error: ' . $e->getMessage());
            return null;
        }
    }
}
