<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Database\Security\SqlIdentifierValidator;
use App\Core\Engine\Application\Persistence\UniversalPersistenceManager;
use App\Core\Tier\Application\Service\TierPrefixResolver;
use App\Modules\Structure\Domain\Exception\StructureReassignRequiredException;
use InvalidArgumentException;
use PDO;
use Exception;

/**
 * Manages user assignments to organizational structures and deletion safety checks
 * strictly within the validated active tier prefix (zero cross-tier fallback).
 */
final readonly class UniversalUserStructureService
{
    private const array VALID_PREFIXES = ['p_', 'h_', 'c_', 's_'];

    public function __construct(
        private UniversalPersistenceManager $persistence
    ) {
    }

    /**
     * Fetches assigned structure IDs for a system user.
     *
     * @param int         $userId User record ID.
     * @param string|null $prefix Optional tier table prefix ('p_', 'h_', 'c_', 's_').
     * @return list<int>
     */
    public function fetchUserStructureIds(int $userId, ?string $prefix = null): array
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);
        try {
            $pdo = $this->persistence->getPdo();
            $relTable = SqlIdentifierValidator::quote($resolvedPrefix . 'rel_users_structure');
            $stStmt = $pdo->prepare(
                "SELECT `structure_id` FROM {$relTable} WHERE `user_id` = :uid ORDER BY `structure_id` ASC"
            );
            $stStmt->execute([':uid' => $userId]);
            /** @var list<int|string> $structCol */
            $structCol = $stStmt->fetchAll(PDO::FETCH_COLUMN);

            return array_map('intval', $structCol);
        } catch (Exception $e) {
            error_log('[UniversalUserStructureService] fetchUserStructureIds: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Synchronizes user assignments in `{prefix}rel_users_structure` atomically.
     *
     * @param int         $userId User ID.
     * @param mixed       $raw    Raw input structures payload (array, JSON string, etc.).
     * @param string|null $prefix Optional tier table prefix ('p_', 'h_', 'c_', 's_').
     */
    public function syncUserStructures(int $userId, mixed $raw, ?string $prefix = null): void
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);
        if ($userId <= 0) {
            return;
        }

        $list = [];
        if (is_array($raw)) {
            $list = $raw;
        } elseif (is_string($raw)) {
            $list = json_decode($raw, true);
        }
        $targetIds = array_values(array_unique(array_filter(
            array_map('intval', is_array($list) ? $list : []),
            static fn(int $id): bool => $id > 0
        )));

        $pdo = $this->persistence->getPdo();
        $relTable = SqlIdentifierValidator::quote($resolvedPrefix . 'rel_users_structure');
        $startedTx = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            $this->applyStructureMembershipDelta($pdo, $relTable, $userId, $targetIds);
            if ($startedTx) {
                $pdo->commit();
            }
        } catch (Exception $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[UniversalUserStructureService] syncUserStructures: ' . $e->getMessage());
        }
    }

    /**
     * Asserts that an organizational structure node can be deleted without orphaned dependencies (Rule 2).
     * Fails closed on DB errors instead of silently permitting deletion.
     *
     * @param int         $structureId Structure node ID.
     * @param string|null $prefix      Optional tier table prefix ('p_', 'h_', 'c_', 's_').
     * @throws StructureReassignRequiredException When structure has children, assigned users or records.
     */
    public function assertStructureCanBeDeleted(int $structureId, ?string $prefix = null): void
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);
        $pdo = $this->persistence->getPdo();
        $structTable = SqlIdentifierValidator::quote($resolvedPrefix . 'mod_structure_records');
        $relTable = SqlIdentifierValidator::quote($resolvedPrefix . 'rel_users_structure');
        $coTable = SqlIdentifierValidator::quote($resolvedPrefix . 'core_record_co_owners');

        $stmtChild = $pdo->prepare("SELECT COUNT(*) FROM {$structTable} WHERE `parent_id` = :sid");
        $stmtChild->execute([':sid' => $structureId]);
        $children = (int) $stmtChild->fetchColumn();

        $stmtUsers = $pdo->prepare("SELECT COUNT(*) FROM {$relTable} WHERE `structure_id` = :sid");
        $stmtUsers->execute([':sid' => $structureId]);
        $users = (int) $stmtUsers->fetchColumn();

        $stmtCo = $pdo->prepare(
            "SELECT COUNT(*) FROM {$coTable} WHERE `owner_type` = 'structure' AND `structure_id` = :sid"
        );
        $stmtCo->execute([':sid' => $structureId]);
        $records = (int) $stmtCo->fetchColumn();

        if ($children > 0 || $users > 0 || $records > 0) {
            throw StructureReassignRequiredException::forStructure($structureId, $records, $users, $children);
        }
    }

    /**
     * Asserts that a user can be deleted without orphaned record ownership (Rule 2).
     *
     * @param int         $userId Target user ID.
     * @param string|null $prefix Optional tier table prefix ('p_', 'h_', 'c_', 's_').
     * @throws StructureReassignRequiredException When user still owns active records.
     */
    public function assertUserCanBeDeleted(int $userId, ?string $prefix = null): void
    {
        $resolvedPrefix = $this->resolveValidatedPrefix($prefix);
        $pdo = $this->persistence->getPdo();
        $coTable = SqlIdentifierValidator::quote($resolvedPrefix . 'core_record_co_owners');
        $stmtCo = $pdo->prepare(
            "SELECT COUNT(*) FROM {$coTable} "
            . "WHERE (`owner_type` = 'user' OR `owner_type` IS NULL) AND `user_id` = :uid"
        );
        $stmtCo->execute([':uid' => $userId]);
        $records = (int) $stmtCo->fetchColumn();

        if ($records > 0) {
            throw StructureReassignRequiredException::forUser($userId, $records);
        }
    }

    /** @param list<int> $targetIds */
    private function applyStructureMembershipDelta(PDO $pdo, string $relTable, int $userId, array $targetIds): void
    {
        $stmtCur = $pdo->prepare("SELECT `structure_id` FROM {$relTable} WHERE `user_id` = :uid");
        $stmtCur->execute([':uid' => $userId]);
        $currentIds = array_map('intval', $stmtCur->fetchAll(PDO::FETCH_COLUMN));

        $toRemove = array_diff($currentIds, $targetIds);
        if ($toRemove !== []) {
            $delStmt = $pdo->prepare("DELETE FROM {$relTable} WHERE `user_id` = :uid AND `structure_id` = :sid");
            foreach ($toRemove as $remSid) {
                $delStmt->execute([':uid' => $userId, ':sid' => $remSid]);
            }
        }

        $toAdd = array_diff($targetIds, $currentIds);
        if ($toAdd !== []) {
            $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $verb = $driver === 'sqlite' ? 'INSERT OR IGNORE INTO' : 'INSERT IGNORE INTO';
            $insStmt = $pdo->prepare(
                "{$verb} {$relTable} (`user_id`, `structure_id`, `created_at`) VALUES (:uid, :sid, :created_at)"
            );
            $now = date('Y-m-d H:i:s');
            foreach ($toAdd as $addSid) {
                $insStmt->execute([':uid' => $userId, ':sid' => $addSid, ':created_at' => $now]);
            }
        }
    }

    private function resolveValidatedPrefix(?string $prefix): string
    {
        $resolved = $prefix !== null ? trim($prefix) : (new TierPrefixResolver())->resolvePrefix();
        if (!in_array($resolved, self::VALID_PREFIXES, true)) {
            throw new InvalidArgumentException(sprintf('Invalid tier prefix "%s".', $resolved));
        }

        return $resolved;
    }
}
