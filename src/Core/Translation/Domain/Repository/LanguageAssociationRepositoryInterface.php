<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Translation\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Translation\Domain\Model\LanguageAssociation;

/**
 * Contract for managing cross-language record associations.
 *
 * @package App\Core\Translation\Domain\Repository
 */
interface LanguageAssociationRepositoryInterface
{
    /**
     * Links a map of `[language_code => entity_id]` under a shared association key.
     *
     * @param string             $context
     * @param array<string, int> $languageEntityMap
     * @param string|null        $associationKey
     * @return string The resolved or generated association key.
     */
    public function saveAssociations(
        string $context,
        array $languageEntityMap,
        ?string $associationKey = null
    ): string;

    /**
     * Returns all language associations (`[language_code => entity_id]`) linked to the given entity.
     *
     * @return array<string, int>
     */
    public function findAssociatedEntityIds(string $context, int $entityId): array;

    /**
     * Returns all association models belonging to a specific association key.
     *
     * @return array<string, LanguageAssociation> Indexed by `language_code`.
     */
    public function findByAssociationKey(string $context, string $associationKey): array;

    /**
     * Resolves the association key assigned to a single entity, or null if unlinked.
     */
    public function findAssociationKeyForEntity(string $context, int $entityId): ?string;

    /**
     * Removes an entity from its association group.
     */
    public function unlinkEntity(string $context, int $entityId): void;
}
