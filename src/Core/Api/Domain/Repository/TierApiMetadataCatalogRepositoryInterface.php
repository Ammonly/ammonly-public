<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Api\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Api\Domain\Model\ApiMethodDefinition;
use App\Core\Tier\Domain\Model\AppTier;

/**
 * Persistence contract for Level-1 Tier API metadata inspection and SQL catalog synchronization.
 *
 * @package App\Core\Api\Domain\Repository
 */
interface TierApiMetadataCatalogRepositoryInterface
{
    /**
     * Queries active/inactive module rows from a tier or panel `{prefix}core_module_records` table.
     *
     * @return list<array<string, mixed>>
     */
    public function queryModuleRows(string $table, AppTier $tier, bool $filterTierSql): array;

    /**
     * Queries active domain action rows from `{prefix}core_action_records`.
     *
     * @return list<array<string, mixed>>
     */
    public function queryActiveActionRows(string $prefix): array;

    /**
     * Queries active field rows (`module_id`, `field_key`) from `{prefix}core_field_records`.
     *
     * @return list<array<string, mixed>>
     */
    public function queryActiveFieldRows(string $prefix): array;

    /**
     * Synchronizes compiled Level-1 methods into `{prefix}core_api_methods` and `{prefix}core_tier_api_methods`.
     *
     * @param array<string, ApiMethodDefinition> $methodsByCode
     */
    public function persistTierMethods(AppTier $tier, array $methodsByCode): void;
}
