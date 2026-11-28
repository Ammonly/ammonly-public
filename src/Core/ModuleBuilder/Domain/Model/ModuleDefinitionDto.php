<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Composite Module Definition DTO.
 *
 * Aggregates complete module configuration: basic info, sections, fields,
 * filters, and relations for atomic creation or updates.
 *
 * @package App\Core\ModuleBuilder\Domain\Model
 */
final readonly class ModuleDefinitionDto
{
    /**
     * @param ModuleBasicInfoDto     $basicInfo Module essentials.
     * @param list<ModuleSectionDto> $sections  Form block sections.
     * @param list<ModuleFieldDto>   $fields    Field definitions with UiTypes.
     * @param list<ModuleFilterDto>  $filters   DataGrid list filters.
     * @param list<ModuleRelationDto>$relations Related module relations.
     * @param int|null               $id        Existing module ID if editing.
     */
    public ModuleBasicInfoDto $basic;

    public function __construct(
        public ModuleBasicInfoDto $basicInfo,
        public array $sections = [],
        public array $fields = [],
        public array $filters = [],
        public array $relations = [],
        public ?int $id = null
    ) {
        $this->basic = $basicInfo;
    }

    /**
     * Creates composite definition from request payload array.
     *
     * @param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $id = isset($data['id']) && is_numeric($data['id']) ? (int) $data['id'] : null;
        $basicData = (array) ($data['basic_info'] ?? $data['basic'] ?? $data['module'] ?? $data);
        $basicInfo = ModuleBasicInfoDto::fromArray($basicData);

        $sections = self::parseSections((array) ($data['sections'] ?? []));
        $fields = self::parseFields((array) ($data['fields'] ?? []), $basicInfo->tableAlias);
        $filters = self::parseFilters((array) ($data['filters'] ?? []), $fields);
        $relations = self::parseRelations((array) ($data['relations'] ?? []));

        return new self(
            basicInfo: $basicInfo,
            sections: $sections,
            fields: $fields,
            filters: $filters,
            relations: $relations,
            id: $id
        );
    }

    /**
     * @param array<mixed> $rawSections
     * @return list<ModuleSectionDto>
     */
    private static function parseSections(array $rawSections): array
    {
        if (empty($rawSections)) {
            return [
                new ModuleSectionDto(
                    name: 'general_info',
                    label: 'General',
                    sortOrder: 10,
                    isDefault: true
                ),
            ];
        }

        $sections = [];
        foreach ($rawSections as $sec) {
            if (is_array($sec)) {
                $sections[] = ModuleSectionDto::fromArray($sec);
            }
        }

        return $sections;
    }

    /**
     * @param array<mixed> $rawFields
     * @return list<ModuleFieldDto>
     */
    private static function parseFields(array $rawFields, string $tableAlias): array
    {
        $fields = [];
        foreach ($rawFields as $fld) {
            if (is_array($fld)) {
                $fields[] = ModuleFieldDto::fromArray($fld, $tableAlias);
            }
        }

        return $fields;
    }

    /**
     * @param array<mixed> $rawFilters
     * @param list<ModuleFieldDto> $fields
     * @return list<ModuleFilterDto>
     */
    private static function parseFilters(array $rawFilters, array $fields): array
    {
        if (empty($rawFilters)) {
            $visFields = array_map(static fn(ModuleFieldDto $f): string => $f->fieldKey, array_slice($fields, 0, 5));
            return [
                new ModuleFilterDto(
                    name: 'default',
                    label: 'All Records',
                    visibleFields: $visFields
                ),
            ];
        }

        $filters = [];
        foreach ($rawFilters as $flt) {
            if (is_array($flt)) {
                $filters[] = ModuleFilterDto::fromArray($flt);
            }
        }

        return $filters;
    }

    /**
     * @param array<mixed> $rawRelations
     * @return list<ModuleRelationDto>
     */
    private static function parseRelations(array $rawRelations): array
    {
        $relations = [];
        foreach ($rawRelations as $rel) {
            if (is_array($rel)) {
                $relations[] = ModuleRelationDto::fromArray($rel);
            }
        }

        return $relations;
    }

    /**
     * Serializes composite definition to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $basicData = $this->basicInfo->toArray();

        return [
            'id' => $this->id,
            'basic_info' => $basicData,
            'basic' => $basicData,
            'sections' => array_map(static fn(ModuleSectionDto $s): array => $s->toArray(), $this->sections),
            'fields' => array_map(static fn(ModuleFieldDto $f): array => $f->toArray(), $this->fields),
            'filters' => array_map(static fn(ModuleFilterDto $flt): array => $flt->toArray(), $this->filters),
            'relations' => array_map(static fn(ModuleRelationDto $r): array => $r->toArray(), $this->relations),
        ];
    }
}
