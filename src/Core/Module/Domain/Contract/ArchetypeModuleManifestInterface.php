<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Contract;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Contract for archetype and reference-derived business modules.
 */
interface ArchetypeModuleManifestInterface extends CrudModuleManifestInterface
{
    /**
     * Archetype type identifier (e.g. 'crud', 'dictionary', 'reference').
     */
    public function getArchetype(): string;

    /**
     * Optional reference module name to inherit baseline schemas and assets from.
     */
    public function getReferenceModule(): ?string;

    /**
     * Dictionary of explicitly declared custom fields (field_name => configuration).
     *
     * @return array<string, array<string, mixed>>
     */
    public function getDeclaredFields(): array;

    /**
     * Optional custom sections declared in module manifest.
     *
     * @return list<array<string, mixed>>
     */
    public function getDeclaredSections(): array;

    /**
     * Optional custom filters declared in module manifest.
     *
     * @return list<array<string, mixed>>
     */
    public function getDeclaredFilters(): array;

    /**
     * Checks whether a specific field is declared in the archetype definition.
     */
    public function hasDeclaredField(string $fieldName): bool;

    /**
     * Indicates whether this module utilizes archetype synthesis.
     */
    public function isArchetype(): bool;
}
