<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Workspace\Start\Comments\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Domain Repository Contract for resolving organizational structure mention candidates.
 *
 * @package App\Modules\Workspace\Start\Comments\Domain\Repository
 */
interface CommentStructureMentionRepositoryInterface
{
    /**
     * Resolves matching structure nodes for @mention suggestions scoped strictly to one tier.
     *
     * @param string       $query Search query.
     * @param int          $limit Max candidate limit.
     * @param AppTier|null $tier  Optional active tier override.
     * @return array<int, array<string, mixed>>
     */
    public function searchStructureNodes(string $query, int $limit = 4, ?AppTier $tier = null): array;
}
