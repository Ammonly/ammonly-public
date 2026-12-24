<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\RecordView\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\RecordView\Domain\Model\RecordViewDefinition;
use App\Core\RecordView\Domain\Repository\RecordViewRepositoryInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;
use PDOException;

/**
 * MariaDB/SQLite repository for record view definitions and user preferences with APCu + memory caching.
 *
 * @package App\Core\RecordView\Infrastructure\Repository
 */
final class SqlRecordViewRepository implements RecordViewRepositoryInterface, ResettableCacheInterface
{
    private const string PREF_KEY = 'record_view';
    private const int APCU_TTL_SECONDS = 300;

    /** @var array<string, list<RecordViewDefinition>> */
    private static array $memoryCache = [];

    private readonly string $defaultPrefix;

    public function __construct(
        private readonly ?PDO $pdo = null,
        ?string $defaultPrefix = null,
    ) {
        $this->defaultPrefix = $defaultPrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function resetMemoryState(): void
    {
        self::$memoryCache = [];
    }

    public static function clearMemoryCache(): void
    {
        self::resetMemoryState();
    }

    public function invalidateModuleCache(string $moduleName, ?string $tablePrefix = null): void
    {
        $mod = strtolower(trim($moduleName));
        $prefix = $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix);
        $cacheKey = 'ammonly_rec_views_v1_' . $prefix . $mod;
        unset(self::$memoryCache[$cacheKey]);
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_delete')) {
            apcu_delete($cacheKey);
        }
    }

    /** {@inheritdoc} */
    public function findActiveForModule(string $moduleName, ?string $tablePrefix = null): array
    {
        $mod = strtolower(trim($moduleName));
        if ($this->pdo === null || $mod === '') {
            return [];
        }

        $prefix = $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix);
        $cacheKey = 'ammonly_rec_views_v1_' . $prefix . $mod;
        $cached = $this->readCachedDefinitions($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $definitions = $this->queryDefinitionsFromDatabase($prefix, $mod);
        $this->storeCachedDefinitions($cacheKey, $definitions);

        return $definitions;
    }

    /** {@inheritdoc} */
    public function hasAnyDefinitionsForModule(string $moduleName, ?string $tablePrefix = null): bool
    {
        $mod = strtolower(trim($moduleName));
        if ($this->pdo === null || $mod === '') {
            return false;
        }
        $table = SqlIdentifierValidator::assertIdentifier(
            $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix) . 'core_record_view_records',
            'record_views_table'
        );

        try {
            $stmt = $this->pdo->prepare("SELECT 1 FROM `{$table}` WHERE `target_module` = :mod LIMIT 1");
            $stmt->execute([':mod' => $mod]);

            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            error_log('[SqlRecordViewRepository::hasAnyDefinitionsForModule] ' . $e->getMessage());

            return false;
        }
    }

    /** {@inheritdoc} */
    public function readUserPreferredView(int $userId, string $moduleName, ?string $tablePrefix = null): ?string
    {
        $mod = strtolower(trim($moduleName));
        if ($this->pdo === null || $userId <= 0 || $mod === '') {
            return null;
        }

        $table = SqlIdentifierValidator::assertIdentifier(
            $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix) . 'core_user_preference_records',
            'preference_table'
        );
        $sql = "SELECT `preference_value` FROM `{$table}` "
             . 'WHERE `user_id` = :uid AND `preference_key` = :pkey AND `module_name` = :mod '
             . 'ORDER BY `id` DESC LIMIT 1';

        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':uid' => $userId, ':pkey' => self::PREF_KEY, ':mod' => $mod]);
            $raw = $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('[SqlRecordViewRepository::readUserPreferredView] ' . $e->getMessage());

            return null;
        }

        return $this->extractPreferenceString($raw);
    }

    /** {@inheritdoc} */
    public function saveUserPreferredView(
        int $userId,
        string $moduleName,
        string $viewSlug,
        ?string $tablePrefix = null,
    ): void {
        $mod = strtolower(trim($moduleName));
        $slug = RecordViewDefinition::sanitizeSlug($viewSlug);
        if ($this->pdo === null || $userId <= 0 || $mod === '') {
            return;
        }

        $table = SqlIdentifierValidator::assertIdentifier(
            $this->sanitizePrefix($tablePrefix ?? $this->defaultPrefix) . 'core_user_preference_records',
            'preference_table'
        );
        $encoded = (string) json_encode($slug);

        try {
            $upd = $this->pdo->prepare(
                "UPDATE `{$table}` SET `preference_value` = :val "
                . 'WHERE `user_id` = :uid AND `preference_key` = :pkey AND `module_name` = :mod'
            );
            $upd->execute([':val' => $encoded, ':uid' => $userId, ':pkey' => self::PREF_KEY, ':mod' => $mod]);
            if ($upd->rowCount() === 0 && $this->readUserPreferredView($userId, $mod, $tablePrefix) === null) {
                $ins = $this->pdo->prepare(
                    "INSERT INTO `{$table}` (`user_id`, `module_name`, `preference_key`, `preference_value`) "
                    . 'VALUES (:uid, :mod, :pkey, :val)'
                );
                $ins->execute([':uid' => $userId, ':mod' => $mod, ':pkey' => self::PREF_KEY, ':val' => $encoded]);
            }
        } catch (PDOException $e) {
            error_log('[SqlRecordViewRepository::saveUserPreferredView] ' . $e->getMessage());
        }
    }

    /**
     * @return list<RecordViewDefinition>
     */
    private function queryDefinitionsFromDatabase(string $prefix, string $moduleName): array
    {
        $table = SqlIdentifierValidator::assertIdentifier(
            $prefix . 'core_record_view_records',
            'record_views_table'
        );
        $hasProfileScope = $this->pdo !== null
            && \App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper::hasColumn(
                $this->pdo,
                $prefix . 'core_record_view_records',
                'allowed_profile_ids'
            );
        $extraCols = $hasProfileScope ? ', `view_access`, `allowed_profile_ids`, `allowed_access_ids` ' : ' ';
        $sql = 'SELECT `id`, `view_code`, `target_module`, `slug`, `label`, `icon_class`, `view_kind`, '
             . '`provider_key`, `template_path`, `required_action`, `config_json`, `visibility_conditions`, '
             . "`is_default`, `sort_order`{$extraCols}"
             . "FROM `{$table}` "
             . 'WHERE `target_module` = :mod AND `special_access` = 1 '
             . 'ORDER BY `sort_order` ASC, `id` ASC';

        try {
            $stmt = $this->pdo?->prepare($sql);
            if ($stmt === null) {
                return [];
            }
            $stmt->execute([':mod' => $moduleName]);
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlRecordViewRepository::queryDefinitionsFromDatabase] ' . $e->getMessage());

            return [];
        }

        return array_map(static fn(array $row): RecordViewDefinition => RecordViewDefinition::fromRow($row), $rows);
    }

    /**
     * @return list<RecordViewDefinition>|null
     */
    private function readCachedDefinitions(string $cacheKey): ?array
    {
        if ($this->pdo !== null && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return null;
        }
        $result = self::$memoryCache[$cacheKey] ?? null;
        if ($result === null && function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_fetch')) {
            $ok = false;
            $val = apcu_fetch($cacheKey, $ok);
            if ($ok && is_array($val)) {
                /** @var list<RecordViewDefinition> $val */
                self::$memoryCache[$cacheKey] = $val;
                RuntimeMemoryRegistry::register(self::class);
                $result = $val;
            }
        }

        return $result;
    }

    /**
     * @param list<RecordViewDefinition> $definitions
     */
    private function storeCachedDefinitions(string $cacheKey, array $definitions): void
    {
        if ($this->pdo !== null && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }
        self::$memoryCache[$cacheKey] = $definitions;
        RuntimeMemoryRegistry::register(self::class);
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            apcu_store($cacheKey, $definitions, self::APCU_TTL_SECONDS);
        }
    }

    private function extractPreferenceString(mixed $raw): ?string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        $candidate = is_string($decoded) ? $decoded : trim($raw, "\"' \t\n\r\0\x0B");

        return $candidate !== '' ? RecordViewDefinition::sanitizeSlug($candidate) : null;
    }

    private function sanitizePrefix(string $prefix): string
    {
        $trimmed = trim($prefix);

        return TierRegistry::isValidPrefix((string) ($trimmed)) ? $trimmed : AppTier::panel()->prefix();
    }
}
