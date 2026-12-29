<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Tier\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Tier\Domain\Model\AppTier;

/**
 * Persistence contract for reading and updating per-tier search engine indexing policy flags.
 *
 * @package App\Core\Tier\Domain\Repository
 */
interface TierSearchPolicyRepositoryInterface
{
    /**
     * Reads whether search engine indexing is active (`special_access = 1` and `is_search_indexable = 1`)
     * for the given tier, returning `null` when unconfigured or missing.
     */
    public function readTierSearchIndexingFlag(AppTier $tier): ?bool;

    /**
     * Persists the `is_search_indexable` flag across control-plane and tier-local `core_tiers` tables.
     */
    public function writeTierSearchIndexingFlag(AppTier $tier, bool $isSearchIndexable): void;
}
