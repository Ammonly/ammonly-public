<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Commerce\Catalog\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Commerce\Catalog\Domain\Model\CatalogEntityTranslation;

/**
 * Repository contract for `1:M` localized product (`s_mod_product_translations_records`)
 * and service (`s_mod_service_translations_records`) catalog overlays in Tier 4 Shop.
 */
interface CmsCatalogTranslationRepositoryInterface
{
    /**
     * Returns all translations for a single product or service keyed by normalized `language_code`.
     *
     * @param 'product'|'service' $entityType
     * @return array<string, CatalogEntityTranslation>
     */
    public function findTranslationsForEntity(string $entityType, int $entityId): array;

    /**
     * Batch-loads translations for a list of entity IDs in a specific language (`0` N+1 queries).
     *
     * @param 'product'|'service' $entityType
     * @param list<int>           $entityIds
     * @return array<int, CatalogEntityTranslation>
     */
    public function findBatchForEntities(string $entityType, array $entityIds, string $languageCode): array;

    /**
     * Batch-loads all `1..N` translations for a list of entity IDs (used for sitemap & feed generation).
     *
     * @param 'product'|'service' $entityType
     * @param list<int>           $entityIds
     * @return array<int, array<string, CatalogEntityTranslation>>
     */
    public function findAllTranslationsBatch(string $entityType, array $entityIds): array;

    /**
     * Finds a translation row by its localized SEF `slug` (preferring `$preferredLocale` if shared across languages).
     *
     * @param 'product'|'service' $entityType
     */
    public function findByLocalizedSlug(
        string $entityType,
        string $slug,
        ?string $preferredLocale = null
    ): ?CatalogEntityTranslation;

    /**
     * Checks whether the parent `Product` or `CmsService` record exists in `t3_mod_*_records`.
     *
     * @param 'product'|'service' $entityType
     */
    public function parentEntityExists(string $entityType, int $entityId): bool;

    /**
     * Loads authorization metadata (`id`, `special_access`, `owner`, `created_by`, `company_id`) for BOLA checks.
     *
     * @param 'product'|'service' $entityType
     * @return array<string, mixed>|null
     */
    public function findParentAuthorizationRecord(string $entityType, int $entityId): ?array;

    /**
     * Creates or updates a `(entity_id, language_code)` translation atomically, enforcing slug uniqueness.
     */
    public function upsertTranslation(CatalogEntityTranslation $translation): CatalogEntityTranslation;

    /**
     * Deletes a `(entity_id, language_code)` translation row.
     *
     * @param 'product'|'service' $entityType
     */
    public function deleteTranslation(string $entityType, int $entityId, string $languageCode): bool;
}
