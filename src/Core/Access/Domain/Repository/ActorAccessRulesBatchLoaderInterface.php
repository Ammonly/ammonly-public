<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Access\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Access\Domain\Model\AccessRule;

/**
 * Batch loader contract for retrieving all actor-matching access rules across modules in one query.
 *
 * Eliminates per-module N+1 CBAC rule queries when rendering multi-module navigation trees and views.
 */
interface ActorAccessRulesBatchLoaderInterface
{
    /**
     * Loads all access rules matching the actor's user ID, global `'all'` subject, or structure memberships,
     * grouped by `module_name` and ordered with explicit `is_deny` rules first (`is_deny DESC, id ASC`).
     *
     * @param int             $actorUserId       Authenticated actor user ID (`> 0`).
     * @param array<int, int> $actorStructureIds Actor organizational structure membership IDs.
     * @return array<string, list<AccessRule>> Rules indexed by `module_name`.
     */
    public function findAllMatchingActorRules(int $actorUserId, array $actorStructureIds = []): array;
}
