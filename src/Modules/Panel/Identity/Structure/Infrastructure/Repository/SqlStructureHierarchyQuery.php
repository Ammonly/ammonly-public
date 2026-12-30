<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Identity\Structure\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Domain\Model\SpecialAccess;
use App\Core\Engine\Infrastructure\Schema\SqlTableSchemaHelper;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Core\Tier\Domain\Model\AppTier;
use InvalidArgumentException;
use PDO;
use Exception;

/**
 * Executes specialized hierarchy and record assignment queries for organizational structure across tiers.
 *
 * @package App\Modules\Panel\Identity\Structure\Infrastructure\Repository
 */
final readonly class SqlStructureHierarchyQuery
{
    private string $tablePrefix;

    /**
     * @param PDO $pdo Database PDO connection.
     * @param string|null $tablePrefix Database table prefix.
     */
    public function __construct(
        private PDO $pdo,
        ?string $tablePrefix = null
    ) {
        $resolved = $tablePrefix ?? (new TierPrefixResolver())->resolvePrefix();
        if (AppTier::tryFromPrefix($resolved) === null) {
            throw new InvalidArgumentException("Invalid tier prefix: {$resolved}");
        }
        $this->tablePrefix = $resolved;
    }

    public function forPrefix(string $prefix): self
    {
        return new self($this->pdo, $prefix);
    }

    public function forTier(AppTier $tier): self
    {
        return new self($this->pdo, $tier->prefix());
    }

    /**
     * Counts how many records across all modules have this structure node as owner or co-owner.
     *
     * @param int $structureId Structure node ID.
     * @return int Total records count.
     */
    public function countAssignedRecords(int $structureId): int
    {
        // 1. Check direct co-ownership table
        $tableCoOwners = SqlIdentifierValidator::quote($this->tablePrefix . 'core_record_co_owners');
        $stmtCo = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$tableCoOwners} "
            . "WHERE `owner_type` = 'structure' AND `structure_id` = :sid"
        );
        $stmtCo->execute([':sid' => $structureId]);
        $coCount = (int) $stmtCo->fetchColumn();

        // 2. Inspect active core modules that have owner_type and owner column
        $tableModules = SqlIdentifierValidator::quote($this->tablePrefix . 'core_module_records');
        $stmtMod = $this->pdo->query(
            "SELECT table_name FROM {$tableModules} WHERE is_active = 1 AND table_name IS NOT NULL"
        );
        if ($stmtMod === false) {
            return $coCount;
        }

        $totalCount = $coCount;
        /** @var array<int, array<string, mixed>> $modules */
        $modules = $stmtMod->fetchAll(PDO::FETCH_ASSOC);

        foreach ($modules as $mod) {
            $tableName = (string) $mod['table_name'];
            if (SqlTableSchemaHelper::hasColumn($this->pdo, $tableName, 'owner_type')) {
                $safeTable = SqlIdentifierValidator::quote($tableName);
                $q = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM {$safeTable} WHERE `owner_type` = 'structure' AND `owner` = :sid"
                );
                $q->execute([':sid' => $structureId]);
                $totalCount += (int) $q->fetchColumn();
            }
        }

        return $totalCount;
    }

    /**
     * Finds logo of the highest node in organizational hierarchy.
     *
     * @param string $tableName Validated table name.
     * @return string|null Logo asset path or URL.
     */
    public function findHighestHierarchyLogo(string $tableName): ?string
    {
        try {
            $safeTable = SqlIdentifierValidator::quote($tableName);
            $available = SpecialAccess::AVAILABLE;
            // 1. Highest priority: Root level active node (parent_id IS NULL) with configured logo
            $sqlRoot = "SELECT logo FROM {$safeTable}
                        WHERE status = 'active' AND special_access = {$available}
                          AND parent_id IS NULL
                          AND logo IS NOT NULL
                          AND logo != ''
                        ORDER BY sort_order ASC, id ASC
                        LIMIT 1";

            $rootLogo = $this->fetchLogoFromQuery($sqlRoot);
            if ($rootLogo !== null) {
                return $rootLogo;
            }

            // 2. Secondary priority: Any active node with configured logo closest to root
            $sqlAny = "SELECT logo FROM {$safeTable}
                       WHERE status = 'active' AND special_access = {$available}
                         AND logo IS NOT NULL
                         AND logo != ''
                       ORDER BY parent_id ASC, sort_order ASC, id ASC
                       LIMIT 1";

            return $this->fetchLogoFromQuery($sqlAny);
        } catch (Exception $e) {
            error_log('Logo resolution failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Executes single-column logo fetch query.
     *
     * @param string $sql SQL query string.
     * @return string|null Trimmed logo or null.
     */
    private function fetchLogoFromQuery(string $sql): ?string
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt !== false) {
            $logo = $stmt->fetchColumn();
            if (is_string($logo) && trim($logo) !== '') {
                return trim($logo);
            }
        }

        return null;
    }
}
