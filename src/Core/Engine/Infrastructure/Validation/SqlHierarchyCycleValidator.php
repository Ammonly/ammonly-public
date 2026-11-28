<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Infrastructure\Validation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Contract\HierarchyCycleValidatorInterface;
use App\Core\Engine\Domain\Exception\ValidationException;
use PDO;

/**
 * SQL database implementation of HierarchyCycleValidatorInterface using PDO.
 *
 * @package App\Core\Engine\Infrastructure\Validation
 */
final readonly class SqlHierarchyCycleValidator implements HierarchyCycleValidatorInterface
{
    private const int MAX_TRAVERSAL_DEPTH = 50;

    /**
     * @param PDO $pdo Active database connection.
     */
    public function __construct(
        private PDO $pdo
    ) {
    }

    /**
     * Validates that assigning $parentId to $recordId within $tableName will not cause a loop.
     *
     * @param string   $tableName Target database table name.
     * @param int|null $recordId  Target record ID being updated (null for create).
     * @param int|null $parentId  Desired parent record ID.
     * @throws ValidationException If a direct or indirect circular dependency is detected.
     */
    public function validateNoCycle(string $tableName, ?int $recordId, ?int $parentId): void
    {
        if ($recordId === null || $parentId === null || $parentId <= 0) {
            return;
        }

        if ($recordId === $parentId) {
            throw new ValidationException(['parent_id' => 'A record cannot be assigned as its own parent.']);
        }

        if (!preg_match('/^\w+$/', $tableName)) {
            throw new ValidationException(['parent_id' => 'Invalid table name format for hierarchy validation.']);
        }

        $visited = [$recordId => true];
        $currentParentId = $parentId;
        $depth = 0;

        while ($currentParentId !== null && $depth < self::MAX_TRAVERSAL_DEPTH) {
            if (isset($visited[$currentParentId])) {
                throw new ValidationException([
                    'parent_id' => 'Hierarchical loop detected: assigning this parent creates a circular dependency.'
                ]);
            }

            $visited[$currentParentId] = true;
            $depth++;

            $stmt = $this->pdo->prepare(
                "SELECT parent_id FROM `{$tableName}` WHERE id = :id LIMIT 1"
            );
            $stmt->execute([':id' => $currentParentId]);
            $rawParent = $stmt->fetchColumn();

            $currentParentId = $rawParent !== false && $rawParent !== null ? (int) $rawParent : null;
        }
    }
}
