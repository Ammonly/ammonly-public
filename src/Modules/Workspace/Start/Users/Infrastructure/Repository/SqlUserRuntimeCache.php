<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Users\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Modules\Workspace\Start\Users\Domain\Model\User;
use PDO;
use PDOException;

/**
 * Epoch-invalidated runtime L1 (BoundedLruMap) + L2 (APCu) cache for SqlUserRepository.
 */
final class SqlUserRuntimeCache implements ResettableCacheInterface
{
    private const int MAX_USER_CACHE = 256;
    private const int APCU_TTL_SECONDS = 300;
    private const string APCU_EPOCH_KEY = 'ammonly:users_repo:epoch';

    /** @var array<string, array<string, mixed>|null> */
    private static array $profileCache = [];
    /** @var array<string, User> */
    private static array $userCacheById = [];
    /** @var array<string, User> */
    private static array $userCacheByLogin = [];
    private static int $localEpoch = 1;

    public static function clear(): void
    {
        self::$profileCache = [];
        self::$userCacheById = [];
        self::$userCacheByLogin = [];
        self::$localEpoch++;
        if (function_exists('apcu_inc')) {
            $ok = false;
            apcu_inc(self::APCU_EPOCH_KEY, 1, $ok);
            if (!$ok && function_exists('apcu_store')) {
                apcu_store(self::APCU_EPOCH_KEY, self::$localEpoch, 86400);
            }
        }
    }

    public static function resetMemoryState(): void
    {
        self::clear();
    }

    public static function isMysqlApcuEligible(PDO $pdo): bool
    {
        if (!function_exists('apcu_fetch') || !function_exists('apcu_store')) {
            return false;
        }
        try {
            return (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        } catch (PDOException $e) {
            error_log('[SqlUserRuntimeCache] Driver probe skipped: ' . $e->getMessage());
            return false;
        }
    }

    public static function getById(PDO $pdo, string $usersTable, int $id): ?User
    {
        $key = spl_object_id($pdo) . ':' . $usersTable . ':' . $id;
        $cached = BoundedLruMap::get(self::$userCacheById, $key);

        return $cached instanceof User ? $cached : null;
    }

    public static function getByLogin(string $cacheKey): ?User
    {
        $cached = BoundedLruMap::get(self::$userCacheByLogin, $cacheKey);

        return $cached instanceof User ? $cached : null;
    }

    public static function putUser(PDO $pdo, string $usersTable, User $user, ?string $extraLoginKey = null): User
    {
        $seed = spl_object_id($pdo) . ':' . $usersTable . ':';
        $cap = self::MAX_USER_CACHE;
        if ($extraLoginKey !== null) {
            BoundedLruMap::put(self::$userCacheByLogin, $extraLoginKey, $user, $cap, self::class);
        }
        BoundedLruMap::put(self::$userCacheByLogin, $seed . strtolower($user->getUsername()), $user, $cap, self::class);
        BoundedLruMap::put(self::$userCacheByLogin, $seed . strtolower($user->getEmail()), $user, $cap, self::class);
        if ($user->getId() !== null) {
            BoundedLruMap::put(self::$userCacheById, $seed . $user->getId(), $user, $cap, self::class);
        }

        return $user;
    }

    public static function hasProfile(string $cacheKey): bool
    {
        return BoundedLruMap::has(self::$profileCache, $cacheKey);
    }

    /** @return array<string, mixed>|null */
    public static function getProfile(string $cacheKey): ?array
    {
        $cached = BoundedLruMap::get(self::$profileCache, $cacheKey);

        return is_array($cached) ? $cached : null;
    }

    /** @param array<string, mixed>|null $profile */
    public static function putProfile(string $cacheKey, ?array $profile): void
    {
        BoundedLruMap::put(self::$profileCache, $cacheKey, $profile, self::MAX_USER_CACHE, self::class);
    }

    /** @return array<string, mixed>|null */
    public static function readApcuRow(bool $eligible, string $usersTable, string $suffix): ?array
    {
        $key = self::buildApcuKey($eligible, $usersTable, $suffix);
        if ($key === null) {
            return null;
        }
        $hit = false;
        $val = apcu_fetch($key, $hit);

        return ($hit && is_array($val)) ? $val : null;
    }

    /** @param array<string, mixed> $row */
    public static function writeApcuRow(bool $eligible, string $usersTable, string $suffix, array $row): void
    {
        $key = self::buildApcuKey($eligible, $usersTable, $suffix);
        if ($key !== null) {
            apcu_store($key, $row, self::APCU_TTL_SECONDS);
        }
    }

    private static function buildApcuKey(bool $eligible, string $usersTable, string $suffix): ?string
    {
        if (!$eligible) {
            return null;
        }
        $hit = false;
        $rawEpoch = apcu_fetch(self::APCU_EPOCH_KEY, $hit);
        $epoch = ($hit && is_int($rawEpoch)) ? $rawEpoch : self::$localEpoch;

        return 'ammonly:users:' . $epoch . ':' . $usersTable . ':' . $suffix;
    }
}
