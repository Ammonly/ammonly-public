<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Updater\Infrastructure\Cache;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Memory\Domain\Support\BoundedLruMap;
use App\Core\Memory\Domain\Support\RuntimeMemoryRegistry;
use App\Core\Updater\Domain\Model\SystemVersionRecordDto;
use PDO;

/**
 * Two-level (L1 request `BoundedLruMap` + L2 PHP-FPM APCu epoch) cache for `SqlSystemVersionRepository`.
 *
 * @package App\Core\Updater\Infrastructure\Cache
 */
final class SystemVersionApcuEpochCache implements ResettableCacheInterface
{
    public const string APCU_EPOCH_KEY = 'ammonly_sys_ver_epoch';
    private const int APCU_TTL_SECONDS = 300;

    /** @var array<string, ?SystemVersionRecordDto> */
    private static array $latestCache = [];

    public static function resetMemoryState(): void
    {
        self::$latestCache = [];
    }

    public static function bumpEpoch(): void
    {
        self::$latestCache = [];
        if (function_exists('apcu_enabled') && apcu_enabled() && function_exists('apcu_store')) {
            $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
            $cur = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;
            apcu_store(self::APCU_EPOCH_KEY, $cur + 1, 86400);
        }
    }

    /** @return array{0: bool, 1: ?SystemVersionRecordDto} */
    public static function readLatest(PDO $pdo, string $prefix): array
    {
        $l1Key = spl_object_id($pdo) . ':' . $prefix;
        if (array_key_exists($l1Key, self::$latestCache)) {
            return [true, self::$latestCache[$l1Key]];
        }
        $apcuKey = self::resolveApcuKey($pdo, $prefix);
        $hit = false;
        $rawRow = ($apcuKey !== null && function_exists('apcu_fetch')) ? apcu_fetch($apcuKey, $hit) : null;
        if (!$hit || ($rawRow !== null && !is_array($rawRow))) {
            return [false, null];
        }
        $dto = is_array($rawRow) ? SystemVersionRecordDto::fromRow($rawRow) : null;
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(self::$latestCache, $l1Key, $dto, 16, self::class);

        return [true, $dto];
    }

    /** @param array<string, mixed>|null $row */
    public static function storeLatest(PDO $pdo, string $prefix, ?array $row, ?SystemVersionRecordDto $dto): void
    {
        $apcuKey = self::resolveApcuKey($pdo, $prefix);
        if ($apcuKey !== null && function_exists('apcu_store')) {
            apcu_store($apcuKey, $row, self::APCU_TTL_SECONDS);
        }
        $l1Key = spl_object_id($pdo) . ':' . $prefix;
        RuntimeMemoryRegistry::register(self::class);
        BoundedLruMap::put(self::$latestCache, $l1Key, $dto, 16, self::class);
    }

    public static function resolveApcuKey(PDO $pdo, string $prefix): ?string
    {
        if (
            PHP_SAPI === 'cli'
            || !function_exists('apcu_enabled')
            || !apcu_enabled()
            || (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
        ) {
            return null;
        }
        $raw = function_exists('apcu_fetch') ? apcu_fetch(self::APCU_EPOCH_KEY) : false;
        $epoch = is_numeric($raw) && (int) $raw > 0 ? (int) $raw : 1;

        return "ammonly_sys_ver_v1:{$epoch}:{$prefix}";
    }
}
