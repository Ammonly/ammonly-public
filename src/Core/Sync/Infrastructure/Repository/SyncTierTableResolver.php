<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Sync\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Memory\Domain\Contract\ResettableCacheInterface;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use PDO;
use PDOException;
use WeakMap;

/**
 * Resolves accessible tier-prefixed synchronization tables across MariaDB privilege boundaries
 * while preserving `p_*` fallback for Panel operations and SQLite test fixtures.
 *
 * @package App\Core\Sync\Infrastructure\Repository
 */
final class SyncTierTableResolver implements ResettableCacheInterface
{
    /** @var WeakMap<PDO, array<string, string>>|null */
    private static ?WeakMap $visibleTablesCache = null;

    /**
     * Resolves the first existing and visible physical table for a base sync table name.
     */
    public static function resolveAccessibleTable(
        PDO $pdo,
        string $baseTable,
        ?string $preferredTier = null
    ): ?string {
        $safeBase = SqlIdentifierValidator::assertIdentifier($baseTable);
        $visible = self::fetchVisibleTables($pdo);
        $resolved = null;

        foreach (self::buildCandidatePrefixes($preferredTier) as $prefix) {
            $candidate = SqlIdentifierValidator::assertIdentifier($prefix . $safeBase);
            $key = strtolower($candidate);
            if (isset($visible[$key])) {
                $resolved = $visible[$key];
                break;
            }
        }

        return $resolved;
    }

    /** {@inheritdoc} */
    public static function resetMemoryState(): void
    {
        self::$visibleTablesCache = null;
    }

    /**
     * @return list<string>
     */
    private static function buildCandidatePrefixes(?string $preferredTier): array
    {
        $candidates = [];
        if ($preferredTier !== null && $preferredTier !== '') {
            $tier = AppTier::tryFrom(strtolower(trim($preferredTier)));
            if ($tier !== null) {
                $candidates[] = $tier->prefix();
            }
        }

        $runtimePrefix = (new TierPrefixResolver())->resolvePrefix();
        if (!in_array($runtimePrefix, $candidates, true)) {
            $candidates[] = $runtimePrefix;
        }
        if (!in_array(AppTier::PREFIX_PANEL, $candidates, true)) {
            $candidates[] = AppTier::PREFIX_PANEL;
        }

        return $candidates;
    }

    /**
     * @return array<string, string>
     */
    private static function fetchVisibleTables(PDO $pdo): array
    {
        try {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (PDOException $e) {
            error_log('[SyncTierTableResolver] Driver lookup failed: ' . $e->getMessage());

            return [];
        }

        if ($driver !== 'sqlite') {
            $cache = self::$visibleTablesCache ??= new WeakMap();
            if (isset($cache[$pdo])) {
                return $cache[$pdo];
            }
        }

        $tables = self::queryTableNames($pdo, $driver);
        if ($driver !== 'sqlite' && $tables !== []) {
            $cache = self::$visibleTablesCache ??= new WeakMap();
            $cache[$pdo] = $tables;
        }

        return $tables;
    }

    /**
     * @return array<string, string>
     */
    private static function queryTableNames(PDO $pdo, string $driver): array
    {
        $sql = $driver === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type = 'table'"
            : 'SHOW TABLES';
        $tables = [];

        try {
            $stmt = $pdo->query($sql);
            $names = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
            foreach ($names as $name) {
                if (is_string($name) && $name !== '') {
                    $tables[strtolower($name)] = $name;
                }
            }
        } catch (PDOException $e) {
            error_log('[SyncTierTableResolver] Table probe failed: ' . $e->getMessage());
        }

        return $tables;
    }
}
