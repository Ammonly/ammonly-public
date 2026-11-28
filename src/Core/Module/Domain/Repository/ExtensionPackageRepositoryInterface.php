<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Module\Domain\Repository;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Module\Domain\Contract\CrudModuleManifestInterface;
use App\Core\Module\Domain\Contract\LanguagePackageManifestInterface;
use App\Core\Module\Domain\Contract\TemplatePackageManifestInterface;

/**
 * Persistence contract for extension package installation, registration, and export.
 *
 * Language packs and template packages are persisted strictly as CRUD records in
 * `core_language_records` (#17) and `core_view_template_records` (#1080), never in `core_module_records`.
 */
interface ExtensionPackageRepositoryInterface
{
    /**
     * Registers or updates a real CRUD module manifest and returns its module ID.
     */
    public function registerCrudModule(CrudModuleManifestInterface $manifest, int $userId = 1): int;

    /**
     * Upserts a language pack record in `core_language_records` (#17) and returns its record ID.
     */
    public function upsertLanguageRecord(LanguagePackageManifestInterface $manifest, int $userId = 1): int;

    /**
     * Upserts multilingual entity associations in `core_language_associations` when the table is present.
     *
     * @param list<array{context: string, entity_id: int, language_code: string, association_key: string}> $associations
     */
    public function upsertLanguageAssociations(array $associations): int;

    /**
     * Upserts UI theme layout positions/regions in `core_layout_records` and returns the region count.
     */
    public function upsertThemeRegions(TemplatePackageManifestInterface $manifest, int $userId = 1): int;

    /**
     * Upserts default layout block assignments in `core_layout_assignments` when the table is present.
     *
     * @param list<array{id?: int, position_id: int, block_class: string, sort_order?: int, is_active?: int}> $items
     */
    public function upsertLayoutAssignments(array $items, int $userId = 1): int;

    /**
     * Upserts view template records in `core_view_template_records` (#1080) and returns the imported count.
     *
     * @param list<array<string, mixed>> $templates
     */
    public function upsertViewTemplates(
        string $packageCode,
        array $templates,
        int $userId = 1,
        string $version = '1.0.0',
    ): int;

    /**
     * Finds a language record by language code or package name.
     *
     * @return array<string, mixed>|null
     */
    public function findLanguagePackageRecord(string $codeOrPackage): ?array;

    /**
     * Finds view template records matching a template code or package code.
     *
     * @return list<array<string, mixed>>
     */
    public function findViewTemplatesByPackage(string $codeOrPackage): array;

    /**
     * Finds a module record by module name.
     *
     * @return array<string, mixed>|null
     */
    public function findModuleRecordByName(string $name): ?array;
}
