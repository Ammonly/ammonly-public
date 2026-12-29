<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Infrastructure\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Validates menu parent-tier ownership and rejects ancestor hierarchy cycles in a single query.
 */
final readonly class SqlMenuHierarchyValidator
{
    /** @return array<int, array{parent_id: int|null, target_tier_id: int}> */
    public static function fetchActiveHierarchyMap(PDO $pdo, string $tableName, string $activeSql): array
    {
        try {
            $stmt = $pdo->prepare(
                "SELECT `id`, `parent_id`, `target_tier_id` FROM `{$tableName}` WHERE 1=1{$activeSql}"
            );
            $stmt->execute();
            /** @var list<array<string, mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('[SqlMenuHierarchyValidator] hierarchy query error: ' . $e->getMessage());

            return [];
        }

        $map = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $pid = isset($row['parent_id']) && (int) $row['parent_id'] > 0 ? (int) $row['parent_id'] : null;
                $map[$id] = ['parent_id' => $pid, 'target_tier_id' => (int) ($row['target_tier_id'] ?? 1)];
            }
        }

        return $map;
    }

    /** @param array<int, array{parent_id: int|null, target_tier_id: int}> $hierarchy */
    public static function assertParentBelongsToTier(
        array $hierarchy,
        ?int $parentId,
        int $targetTierId,
        ?int $selfId = null
    ): void {
        if ($parentId === null || $parentId <= 0) {
            return;
        }
        if ($selfId !== null && $parentId === $selfId) {
            throw new InvalidArgumentException('Menu item cannot be its own parent.');
        }
        if (!isset($hierarchy[$parentId])) {
            throw new InvalidArgumentException("Parent menu item #{$parentId} does not exist.");
        }
        if ($hierarchy[$parentId]['target_tier_id'] !== $targetTierId) {
            throw new InvalidArgumentException("Parent menu item #{$parentId} belongs to a different target_tier_id.");
        }
        if ($selfId !== null) {
            $parentMap = array_map(static fn(array $n): ?int => $n['parent_id'], $hierarchy);
            $parentMap[$selfId] = $parentId;
            self::assertNoCycleInParentMap($parentMap);
        }
    }

    /**
     * @param array<int, array<string, mixed>>                              $items
     * @param array<int, array{parent_id: int|null, target_tier_id: int}>   $hierarchy
     */
    public static function validateReorderBatch(array $items, array $hierarchy): void
    {
        $proposedParents = array_map(static fn(array $n): ?int => $n['parent_id'], $hierarchy);
        foreach ($items as $item) {
            $id = (int) $item['id'];
            $parentId = isset($item['parent_id']) && (int) $item['parent_id'] > 0 ? (int) $item['parent_id'] : null;
            $itemTier = isset($item['target_tier_id']) && (int) $item['target_tier_id'] > 0
                ? (int) $item['target_tier_id']
                : ($hierarchy[$id]['target_tier_id'] ?? null);
            if ($parentId !== null && $itemTier !== null) {
                self::assertParentBelongsToTier($hierarchy, $parentId, $itemTier, $id);
            } elseif ($parentId !== null && $parentId === $id) {
                throw new InvalidArgumentException('Menu item cannot be its own parent.');
            }
            $proposedParents[$id] = $parentId;
        }
        self::assertNoCycleInParentMap($proposedParents);
    }

    /** @param array<int, int|null> $parentMap */
    public static function assertNoCycleInParentMap(array $parentMap): void
    {
        foreach (array_keys($parentMap) as $startId) {
            $visited = [$startId => true];
            $cursor = $parentMap[$startId];
            while ($cursor !== null) {
                if (isset($visited[$cursor])) {
                    throw new InvalidArgumentException('Menu hierarchy cycle detected.');
                }
                $visited[$cursor] = true;
                $cursor = $parentMap[$cursor] ?? null;
            }
        }
    }
}
