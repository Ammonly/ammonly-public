<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Seo\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Persistence contract for reading tier-scoped Schema.org publisher settings and structure identity.
 *
 * @package App\Core\Seo\Domain\Repository
 */
interface TierSeoPublisherRepositoryInterface
{
    /**
     * Reads SEO publisher key-value settings from the active tier's `{prefix}core_settings_records` table.
     *
     * @return array<string, string>
     */
    public function fetchTierSeoSettings(string $prefix, string $tierSlug): array;

    /**
     * Reads primary organization/structure name and logo from `{prefix}mod_structure_records`.
     *
     * @return array{name: string, logo: string}
     */
    public function fetchTierStructureIdentity(string $prefix): array;
}
