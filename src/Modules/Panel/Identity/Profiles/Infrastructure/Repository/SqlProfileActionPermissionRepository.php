<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Profiles\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use PDO;

/**
 * SQL Repository for querying and persisting profile action permissions and action MFA requirements.
 */
final class SqlProfileActionPermissionRepository implements ResettableCacheInterface
{
    private const int MAX_CACHE_ENTRIES = 128;
    private const string SQL_UPDATE_TS = '`updated_at` = CURRENT_TIMESTAMP(6)';

    /** @var array<string, array<string, bool>> */
    private static array $profileActionsCache = [];

    /** @var array<string, array<string, bool>> */
    private static array $profileActionMfaCache = [];

    /** @var array<string, bool|null> */
    private static array $singleActionCache = [];

    private string $tablePrefix;

    public function __construct(
        private readonly PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $this->tablePrefix = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
    }

    public static function clearCache(): void
    {
        self::$profileActionsCache = [];
        self::$profileActionMfaCache = [];
        self::$singleActionCache = [];
    }

    public static function resetMemoryState(): void
    {
        self::clearCache();
    }

    /**
     * @return array<string, bool> Map keyed by "module.action" or "global.action".
     */
    public function getActionPermissions(int $profileId): array
    {
        $cacheKey = spl_object_id($this->pdo) . ":{$this->tablePrefix}:{$profileId}";
        $cached = BoundedLruMap::get(self::$profileActionsCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        [$permittedMap, $mfaMap] = $this->loadActionMaps($profileId);
        BoundedLruMap::put(self::$profileActionsCache, $cacheKey, $permittedMap, self::MAX_CACHE_ENTRIES, self::class);
        BoundedLruMap::put(self::$profileActionMfaCache, $cacheKey, $mfaMap, self::MAX_CACHE_ENTRIES, self::class);

        return $permittedMap;
    }

    /**
     * @return array<string, bool> Map keyed by "module.action" or "global.action".
     */
    public function getActionMfaRequirements(int $profileId): array
    {
        $cacheKey = spl_object_id($this->pdo) . ":{$this->tablePrefix}:{$profileId}";
        $cached = BoundedLruMap::get(self::$profileActionMfaCache, $cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $this->getActionPermissions($profileId);
        $loaded = BoundedLruMap::get(self::$profileActionMfaCache, $cacheKey);

        return is_array($loaded) ? $loaded : [];
    }

    public function requiresMfaForAction(int $profileId, string $actionName, ?string $moduleName = null): bool
    {
        $mfaMap = $this->getActionMfaRequirements($profileId);
        $modKey = $moduleName !== null && $moduleName !== '' ? $moduleName : 'global';
        $specificKey = "{$modKey}.{$actionName}";
        if (array_key_exists($specificKey, $mfaMap)) {
            return $mfaMap[$specificKey];
        }

        return $moduleName !== null && $moduleName !== '' && !empty($mfaMap["global.{$actionName}"]);
    }

    public function canActionInProfile(int $profileId, string $actionName, ?string $moduleName = null): ?bool
    {
        $modKey = $moduleName !== null && $moduleName !== '' ? $moduleName : 'global';
        $cacheKey = spl_object_id($this->pdo) . ":{$this->tablePrefix}:{$profileId}:{$modKey}:{$actionName}";
        if (BoundedLruMap::has(self::$singleActionCache, $cacheKey)) {
            return BoundedLruMap::get(self::$singleActionCache, $cacheKey);
        }

        $actions = $this->getActionPermissions($profileId);
        $resolved = null;
        $specificKey = "{$modKey}.{$actionName}";
        if (array_key_exists($specificKey, $actions)) {
            $resolved = $actions[$specificKey];
        } elseif ($moduleName !== null && $moduleName !== '' && array_key_exists("global.{$actionName}", $actions)) {
            $resolved = $actions["global.{$actionName}"];
        }
        BoundedLruMap::put(self::$singleActionCache, $cacheKey, $resolved, 512, self::class);

        return $resolved;
    }

    public function setActionPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $isPermitted
    ): void {
        self::clearCache();
        $tierId = (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId();
        $quotedTable = SqlIdentifierValidator::quote($this->tablePrefix . 'core_profile_actions');
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $sql = $isSqlite
            ? "INSERT INTO {$quotedTable} (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`)
                VALUES (:pid, :tid, :mod, :act, :perm)
                ON CONFLICT(`profile_id`, `tier_id`, `module_name`, `action_name`) DO UPDATE SET
                `is_permitted` = excluded.`is_permitted`, `updated_at` = CURRENT_TIMESTAMP"
            : "INSERT INTO {$quotedTable} (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`)
                VALUES (:pid, :tid, :mod, :act, :perm)
                ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`), " . self::SQL_UPDATE_TS;

        $this->pdo->prepare($sql)->execute([
            ':pid'  => $profileId,
            ':tid'  => $tierId,
            ':mod'  => $moduleName !== null && trim($moduleName) !== '' ? trim($moduleName) : '',
            ':act'  => $actionName,
            ':perm' => (int) $isPermitted,
        ]);
    }

    public function setActionMfaPermission(
        int $profileId,
        string $actionName,
        ?string $moduleName,
        bool $requireMfa,
    ): void {
        self::clearCache();
        $table = $this->tablePrefix . 'core_profile_actions';
        if (!SqlProfileMfaPermissionHelper::hasActionMfaColumn($this->pdo, $table)) {
            return;
        }
        $tierId = (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId();
        $quotedTable = SqlIdentifierValidator::quote($table);
        $sql = "INSERT INTO {$quotedTable} "
            . '(`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`, `require_mfa`) '
            . 'VALUES (:pid, :tid, :mod, :act, 0, :mfa) '
            . 'ON DUPLICATE KEY UPDATE `require_mfa` = VALUES(`require_mfa`), ' . self::SQL_UPDATE_TS;
        $this->pdo->prepare($sql)->execute([
            ':pid' => $profileId,
            ':tid' => $tierId,
            ':mod' => $moduleName !== null && trim($moduleName) !== '' ? trim($moduleName) : '',
            ':act' => $actionName,
            ':mfa' => (int) $requireMfa,
        ]);
    }

    /**
     * @param list<array<string, mixed>> $actions
     */
    public function saveActions(int $profileId, array $actions): void
    {
        self::clearCache();
        if (empty($actions)) {
            return;
        }

        $tierId = (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId();
        $table = $this->tablePrefix . 'core_profile_actions';
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasMfa = SqlProfileMfaPermissionHelper::hasActionMfaColumn($this->pdo, $table);
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $onDupPerm = 'ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`)';
        $mfaTail = $isSqlite ? '' : " {$onDupPerm}, `require_mfa` = VALUES(`require_mfa`), " . self::SQL_UPDATE_TS;
        $baseTail = $isSqlite ? '' : " {$onDupPerm}, " . self::SQL_UPDATE_TS;
        $sql = $hasMfa
            ? "{$verb} {$quotedTable} (`profile_id`, `tier_id`, `module_name`, `action_name`, "
                . "`is_permitted`, `require_mfa`) VALUES (:pid, :tid, :mod, :act, :perm, :mfa){$mfaTail}"
            : "{$verb} {$quotedTable} (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`) "
                . "VALUES (:pid, :tid, :mod, :act, :perm){$baseTail}";

        $stmt = $this->pdo->prepare($sql);
        foreach ($actions as $act) {
            $modName = isset($act['module_name']) && trim((string) $act['module_name']) !== ''
                ? trim((string) $act['module_name'])
                : '';
            $params = [
                ':pid'  => $profileId,
                ':tid'  => $tierId,
                ':mod'  => $modName,
                ':act'  => (string) ($act['action_name'] ?? ''),
                ':perm' => (int) ($act['is_permitted'] ?? false),
            ];
            if ($hasMfa) {
                $params[':mfa'] = (int) ($act['require_mfa'] ?? false);
            }
            $stmt->execute($params);
        }
    }

    public function copyActions(int $sourceProfileId, int $targetProfileId): void
    {
        self::clearCache();
        $table = $this->tablePrefix . 'core_profile_actions';
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasMfa = SqlProfileMfaPermissionHelper::hasActionMfaColumn($this->pdo, $table);
        $isSqlite = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $verb = $isSqlite ? 'INSERT OR REPLACE INTO' : 'INSERT INTO';
        $mfaTail = $isSqlite
            ? ''
            : ' ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`), `require_mfa` = VALUES(`require_mfa`)';
        $baseTail = $isSqlite ? '' : ' ON DUPLICATE KEY UPDATE `is_permitted` = VALUES(`is_permitted`)';
        $sql = $hasMfa
            ? "{$verb} {$quotedTable} (`profile_id`, `tier_id`, `module_name`, `action_name`, "
                . "`is_permitted`, `require_mfa`) SELECT :target_id, `tier_id`, `module_name`, `action_name`, "
                . "`is_permitted`, `require_mfa` FROM {$quotedTable} WHERE `profile_id` = :source_id{$mfaTail}"
            : "{$verb} {$quotedTable} (`profile_id`, `tier_id`, `module_name`, `action_name`, `is_permitted`) "
                . "SELECT :target_id, `tier_id`, `module_name`, `action_name`, `is_permitted` FROM {$quotedTable} "
                . "WHERE `profile_id` = :source_id{$baseTail}";

        $this->pdo->prepare($sql)->execute([':target_id' => $targetProfileId, ':source_id' => $sourceProfileId]);
    }

    /**
     * @return array{0: array<string, bool>, 1: array<string, bool>}
     */
    private function loadActionMaps(int $profileId): array
    {
        $table = $this->tablePrefix . 'core_profile_actions';
        $quotedTable = SqlIdentifierValidator::quote($table);
        $hasMfa = SqlProfileMfaPermissionHelper::hasActionMfaColumn($this->pdo, $table);
        $hasTierCol = SqlProfileMfaPermissionHelper::hasTierIdColumn($this->pdo, $table);
        $preferredTierId = $hasTierCol ? (new TierPrefixResolver())->resolveTier($this->tablePrefix)->tierId() : null;
        $tierCol = $hasTierCol ? '`tier_id`, ' : '';
        $cols = $hasMfa
            ? "{$tierCol}`module_name`, `action_name`, `is_permitted`, `require_mfa`"
            : "{$tierCol}`module_name`, `action_name`, `is_permitted`";
        $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$quotedTable} WHERE `profile_id` = :pid");
        $stmt->execute([':pid' => $profileId]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $permitted = [];
        $mfa = [];
        $matchedTier = [];
        foreach ($rows as $row) {
            $mod = $row['module_name'] !== null && $row['module_name'] !== '' ? (string) $row['module_name'] : 'global';
            $key = $mod . '.' . (string) $row['action_name'];
            $isNativeTier = $preferredTierId !== null && (int) ($row['tier_id'] ?? 0) === $preferredTierId;
            if (($matchedTier[$key] ?? false) && !$isNativeTier) {
                continue;
            }
            if ($isNativeTier) {
                $matchedTier[$key] = true;
            }
            $permitted[$key] = (bool) $row['is_permitted'];
            $mfa[$key] = $hasMfa && !empty($row['require_mfa']);
        }

        return [$permitted, $mfa];
    }
}
