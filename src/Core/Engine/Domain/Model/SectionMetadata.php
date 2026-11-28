<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Section Metadata Value Object.
 *
 * Immutable value object representing a logical field partition (section/tab)
 * within a module, driving field organization across record detail, edit, and create views.
 *
 * @package App\Core\Engine\Domain\Model
 */
final readonly class SectionMetadata
{
    /** @var string Default fallback section icon. */
    public const string DEFAULT_ICON = 'bi bi-folder2-open';

    /**
     * SectionMetadata constructor.
     *
     * @param int         $id        Section primary key.
     * @param int         $moduleId  FK to p_core_module_records.
     * @param string      $name      Machine-readable slug (e.g. 'basic', 'additional', 'system').
     * @param string      $label     Human-readable display label (e.g. 'Podstawowe').
     * @param string|null $iconClass Optional Bootstrap Icon CSS class.
     * @param int         $sortOrder Display tab order sequence.
     * @param bool        $isActive  Whether the section is active.
     * @param bool        $isSystem  Whether section is protected from deletion.
     * @param bool        $isDefault Whether this is the default active tab on load.
     */
    public function __construct(
        public int     $id,
        public int     $moduleId,
        public string  $name,
        public string  $label,
        public ?string $iconClass = null,
        public int     $sortOrder = 10,
        public bool    $isActive = true,
        public bool    $isSystem = false,
        public bool    $isDefault = false
    ) {
    }

    /**
     * Factory method creating SectionMetadata from raw database row.
     *
     * @param array<string, mixed> $row Database associative array.
     * @return self Populated SectionMetadata instance.
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            moduleId: (int) ($row['module_id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            label: (string) ($row['label'] ?? ''),
            iconClass: isset($row['icon_class']) && $row['icon_class'] !== ''
                ? (string) $row['icon_class']
                : null,
            sortOrder: (int) ($row['sort_order'] ?? 10),
            isActive: (bool) ($row['is_active'] ?? true),
            isSystem: (bool) ($row['is_system'] ?? false),
            isDefault: (bool) ($row['is_default'] ?? false)
        );
    }

    /**
     * Returns an effective Bootstrap Icon class for UI rendering.
     *
     * @return string CSS class string.
     */
    public function getIconClass(): string
    {
        return $this->iconClass ?? match ($this->name) {
            'basic', 'general', 'podstawowe' => 'bi bi-info-circle',
            'additional', 'dodatkowe'        => 'bi bi-plus-circle',
            'system', 'systemowe'            => 'bi bi-gear',
            'contact_info', 'kontakt'        => 'bi bi-telephone',
            'address_info', 'adres'          => 'bi bi-geo-alt',
            default                          => self::DEFAULT_ICON,
        };
    }

    /**
     * Filters and returns fields belonging to this section for a given view mode.
     *
     * @param array<FieldMetadata> $fields All module fields.
     * @param string $viewMode Current view mode ('detail', 'edit', 'create').
     * @param bool $isFirstSection Whether this is the first section (takes unassigned fields).
     * @param list<int> $knownSectionIds Optional list of existing section IDs for this module.
     * @return array<FieldMetadata> List of visible fields in this section.
     */
    public function getVisibleFields(
        array $fields,
        string $viewMode,
        bool $isFirstSection = false,
        array $knownSectionIds = []
    ): array {
        $visible = [];
        foreach ($fields as $field) {
            $isOrphaned = $knownSectionIds !== [] && !in_array($field->sectionId, $knownSectionIds, true);
            $isUnassigned = $field->sectionId === null || $field->sectionId === 0 || $isOrphaned;
            $matches = $field->sectionId === $this->id || ($isFirstSection && $isUnassigned);
            if (!$matches) {
                continue;
            }

            $isVisible = match ($viewMode) {
                'detail' => $field->isVisibleInDetail(),
                'edit'   => $field->isVisibleInEdit(),
                default  => $field->isVisibleInCreate(),
            };

            if ($isVisible) {
                $visible[] = $field;
            }
        }

        return $visible;
    }

    /**
     * Checks if this section contains any visible fields for the given view mode.
     *
     * @param array<FieldMetadata> $fields All module fields.
     * @param string $viewMode Current view mode ('detail', 'edit', 'create').
     * @param bool $isFirstSection Whether this is the first section.
     * @param list<int> $knownSectionIds Optional list of existing section IDs for this module.
     * @return bool True if section has visible fields.
     */
    public function hasVisibleFields(
        array $fields,
        string $viewMode,
        bool $isFirstSection = false,
        array $knownSectionIds = []
    ): bool {
        return $this->getVisibleFields($fields, $viewMode, $isFirstSection, $knownSectionIds) !== [];
    }

    /**
     * Converts value object to serializable array representation.
     *
     * @return array<string, mixed> Array representation.
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'module_id'  => $this->moduleId,
            'name'       => $this->name,
            'label'      => $this->label,
            'icon_class' => $this->getIconClass(),
            'sort_order' => $this->sortOrder,
            'is_active'  => $this->isActive,
            'is_system'  => $this->isSystem,
            'is_default' => $this->isDefault,
        ];
    }
}
