<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Installer\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Tier\Domain\Model\AppTier;
use App\Core\Tier\Domain\Service\TierRegistry;
use App\Core\Tier\Infrastructure\Repository\SqlClusterTierRegistryRepository;
use InvalidArgumentException;
use PDO;

/**
 * Purges physical tables, views, and unused database accounts for unselected tiers,
 * and synchronizes `p_core_tiers` registry state after schema provisioning.
 */
final readonly class TierDatabasePurgeFinalizer
{
    public function __construct(
        private ?string $rootDir = null,
    ) {
    }

    /**
     * @param list<string>                              $enabledTierNames
     * @param array<string, array<string, string>>      $tierUrls
     * @return array{dropped_tables: int, dropped_views: int}
     */
    public function finalize(
        PDO $pdo,
        array $enabledTierNames,
        array $tierUrls = [],
        string $environment = 'production'
    ): array {
        if ($enabledTierNames === []) {
            throw new InvalidArgumentException('At least one enabled tier must be specified before database purge.');
        }

        $enabledEnums = [];
        $allowedPrefixes = [];
        foreach ($enabledTierNames as $name) {
            $cleanName = strtolower(trim($name));
            $desc = TierRegistry::descriptor($cleanName, $this->rootDir);
            $tier = $desc !== null ? AppTier::tryFromProfile($desc->name) : AppTier::tryFromProfile($cleanName);
            if ($tier === null) {
                throw new InvalidArgumentException(
                    sprintf("Unrecognized tier '%s' in database purge finalizer.", $name)
                );
            }
            $enabledEnums[] = $tier;
            $allowedPrefixes[$desc !== null ? $desc->prefix : $tier->prefix()] = true;
        }

        if (isset($allowedPrefixes[AppTier::panel()->prefix()])) {
            $registryRepo = new SqlClusterTierRegistryRepository($pdo, $this->rootDir);
            $registryRepo->syncInstalledTiersTopology($enabledEnums, $tierUrls, $environment);
        }

        $disallowedPrefixes = [];
        foreach (TierRegistry::prefixes($this->rootDir) as $prefix) {
            if (!isset($allowedPrefixes[$prefix])) {
                $disallowedPrefixes[] = $prefix;
            }
        }

        if ($disallowedPrefixes === []) {
            return ['dropped_tables' => 0, 'dropped_views' => 0];
        }

        return $this->dropDisallowedObjects($pdo, $disallowedPrefixes);
    }

    /**
     * @param list<string> $disallowedPrefixes
     * @return array{dropped_tables: int, dropped_views: int}
     */
    private function dropDisallowedObjects(PDO $pdo, array $disallowedPrefixes): array
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver !== 'mysql') {
            return $this->dropSqliteObjects($pdo, $disallowedPrefixes);
        }

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0;');
        try {
            $droppedViews = $this->dropMysqlObjectsByType($pdo, 'VIEW', 'DROP VIEW IF EXISTS', $disallowedPrefixes);
            $droppedTables = $this->dropMysqlObjectsByType(
                $pdo,
                'BASE TABLE',
                'DROP TABLE IF EXISTS',
                $disallowedPrefixes
            );
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1;');
        }

        return ['dropped_tables' => $droppedTables, 'dropped_views' => $droppedViews];
    }

    /**
     * @param list<string> $disallowedPrefixes
     */
    private function dropMysqlObjectsByType(
        PDO $pdo,
        string $tableType,
        string $dropCommand,
        array $disallowedPrefixes
    ): int {
        $stmt = $pdo->query("SHOW FULL TABLES WHERE Table_type = '{$tableType}'");
        $rawObjects = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_COLUMN, 0) : [];

        $quotedTargets = [];
        foreach ($rawObjects as $rawName) {
            $name = (string) $rawName;
            if (!SqlIdentifierValidator::isValid($name) || !$this->matchesAnyPrefix($name, $disallowedPrefixes)) {
                continue;
            }
            $quotedTargets[] = SqlIdentifierValidator::quote($name);
        }

        foreach (array_chunk($quotedTargets, 50) as $chunk) {
            $pdo->exec($dropCommand . ' ' . implode(', ', $chunk) . ';');
        }

        return count($quotedTargets);
    }

    /**
     * @param list<string> $disallowedPrefixes
     * @return array{dropped_tables: int, dropped_views: int}
     */
    private function dropSqliteObjects(PDO $pdo, array $disallowedPrefixes): array
    {
        $stmt = $pdo->query("SELECT type, name FROM sqlite_master WHERE type IN ('table', 'view')");
        $rows = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $droppedTables = 0;
        $droppedViews = 0;
        foreach ($rows as $row) {
            $name = (string) ($row['name'] ?? '');
            $type = (string) ($row['type'] ?? '');
            if (!SqlIdentifierValidator::isValid($name) || !$this->matchesAnyPrefix($name, $disallowedPrefixes)) {
                continue;
            }
            $quoted = SqlIdentifierValidator::quote($name);
            if ($type === 'view') {
                $pdo->exec("DROP VIEW IF EXISTS {$quoted}");
                $droppedViews++;
            } else {
                $pdo->exec("DROP TABLE IF EXISTS {$quoted}");
                $droppedTables++;
            }
        }

        return ['dropped_tables' => $droppedTables, 'dropped_views' => $droppedViews];
    }

    /**
     * @param list<string> $prefixes
     */
    private function matchesAnyPrefix(string $identifier, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($identifier, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
