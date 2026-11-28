<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Service\Relation;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use App\Core\Engine\Domain\Model\FieldMetadata;
use App\Core\Engine\Domain\Model\ModuleMetadata;
use App\Core\Engine\Domain\Model\RelationMmMetadata;
use App\Core\Engine\Infrastructure\Metadata\BootstrapModuleCatalogConfig;

/**
 * Relation M:M Field Resolver.
 *
 * Resolves foreign key columns and determines visible columns for relation DataGrid tabs and record pickers
 * from `RelationMmMetadata::visibleFields`, `FieldMetadata` (`isTitle`, `isSubtitle`, `isSummary`), and
 * declarative bootstrap fallbacks (`config/engine/bootstrap_modules.php`).
 *
 * @package App\Core\Engine\Application\Service\Relation
 */
final readonly class RelationMmFieldResolver
{
    /**
     * Resolves foreign key column name from plural/singular module naming convention.
     *
     * @param string $moduleName Machine module name (e.g. 'contacts', 'companies').
     * @return string Column name (e.g. 'contact_id', 'company_id').
     */
    public function resolveForeignKeyColumn(string $moduleName): string
    {
        if (str_ends_with($moduleName, 'ies') && strlen($moduleName) > 3) {
            return substr($moduleName, 0, -3) . 'y_id';
        }

        return rtrim($moduleName, 's') . '_id';
    }

    /**
     * Resolves visible fields for relation tab and picker DataGrid views.
     *
     * @param ModuleMetadata          $targetModule Target module metadata.
     * @param array<FieldMetadata>    $fields       All module fields.
     * @param RelationMmMetadata|null $relation     Optional M:M relation configuration.
     * @return array<FieldMetadata> Filtered prioritized visible fields.
     */
    public function resolveVisibleRelationFields(
        ModuleMetadata $targetModule,
        array $fields,
        ?RelationMmMetadata $relation = null,
    ): array {
        if ($relation !== null && $relation->visibleFields !== []) {
            $configured = $this->filterConfiguredFields($fields, $relation->visibleFields);
            if ($configured !== []) {
                return $configured;
            }
        }

        $flagged = array_values(array_filter(
            $fields,
            static fn(FieldMetadata $f): bool => !$f->isSystem && ($f->isTitle || $f->isSubtitle || $f->isSummary)
        ));
        $prioritized = $flagged !== []
            ? array_slice($flagged, 0, 6)
            : $this->filterPrimaryModuleFields($targetModule->name, $fields);
        if ($prioritized !== []) {
            return $prioritized;
        }

        $visible = array_values(array_filter(
            $fields,
            static fn(FieldMetadata $f): bool => !$f->isSystem && ($f->isFilterable || $f->isSortable)
        ));

        return $visible !== [] ? array_slice($visible, 0, 6) : array_slice($fields, 0, 6);
    }

    /**
     * Filters fields based on relation configured visible field keys.
     *
     * @param array<FieldMetadata> $fields      Field metadata list.
     * @param array<string>        $visibleKeys Configured field keys.
     * @return array<FieldMetadata> Matching field metadata list.
     */
    public function filterConfiguredFields(array $fields, array $visibleKeys): array
    {
        $fieldMap = [];
        foreach ($fields as $f) {
            $fieldMap[$f->fieldKey] = $f;
        }
        $configured = [];
        foreach ($visibleKeys as $key) {
            if (isset($fieldMap[$key])) {
                $configured[] = $fieldMap[$key];
            }
        }

        return $configured;
    }

    /**
     * Filters primary domain columns from declarative bootstrap config when DB flags are unseeded.
     *
     * @param string               $moduleName Module machine name.
     * @param array<FieldMetadata> $fields     All module fields.
     * @return array<FieldMetadata> Prioritized primary fields.
     */
    public function filterPrimaryModuleFields(string $moduleName, array $fields): array
    {
        $boot = BootstrapModuleCatalogConfig::load();
        $primaryMap = is_array($boot['mm_primary_fields'] ?? null) ? $boot['mm_primary_fields'] : [];
        $primaryKeys = is_array($primaryMap[$moduleName] ?? null) ? $primaryMap[$moduleName] : [];
        if ($primaryKeys === []) {
            return [];
        }

        $visible = [];
        foreach ($primaryKeys as $key) {
            foreach ($fields as $f) {
                if (is_string($key) && $f->fieldKey === $key) {
                    $visible[] = $f;
                    break;
                }
            }
        }

        return $visible;
    }
}
