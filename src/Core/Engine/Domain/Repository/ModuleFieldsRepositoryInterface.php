<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain Repository Contract for Module Fields and Sections persistence.
 *
 * @package App\Core\Engine\Domain\Repository
 */
interface ModuleFieldsRepositoryInterface
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function listFields(int $moduleId): array;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listSections(int $moduleId): array;

    /**
     * @return array{id: int|string, is_system: int|bool}|null
     */
    public function findField(int $moduleId, int $fieldId): ?array;

    public function deleteField(int $moduleId, int $fieldId): bool;

    /**
     * @return array<string, mixed>|null
     */
    public function findValidationRules(int $moduleId, int $fieldId): ?array;

    public function updateValidationRules(int $fieldId, string $encodedRules): bool;

    /**
     * @return array<string, mixed>|null
     */
    public function findFieldFlag(int $moduleId, int $fieldId, string $columnName): ?array;

    public function updateFieldFlag(int $fieldId, string $columnName, int $newVal): bool;
}
