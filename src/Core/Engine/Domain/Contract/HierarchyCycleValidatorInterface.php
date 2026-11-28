<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Exception\ValidationException;

/**
 * Domain contract for validating hierarchical relations to prevent circular loops.
 *
 * @package App\Core\Engine\Domain\Contract
 */
interface HierarchyCycleValidatorInterface
{
    /**
     * Validates that assigning $parentId to $recordId within $tableName will not cause a loop.
     *
     * @param string   $tableName Target database table name.
     * @param int|null $recordId  Target record ID being updated (null for create).
     * @param int|null $parentId  Desired parent record ID.
     * @throws ValidationException If a circular dependency is detected.
     */
    public function validateNoCycle(string $tableName, ?int $recordId, ?int $parentId): void;
}
