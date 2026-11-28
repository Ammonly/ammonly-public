<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Module Filter / View Definition DTO.
 *
 * @package App\Core\ModuleBuilder\Domain\Model
 */
final readonly class ModuleFilterDto
{
    /**
     * @param string                    $name          Filter machine name (e.g. 'default').
     * @param string                    $label         Display name (e.g. 'All Records').
     * @param list<string>              $visibleFields Field keys visible in DataGrid table.
     * @param int|null                  $id            Primary key if editing.
     * @param string                    $iconClass     Filter icon.
     * @param string                    $defaultSort   Field key for default sorting.
     * @param string                    $defaultOrder  'ASC' or 'DESC'.
     * @param int                       $perPage       Records per page.
     * @param bool                      $isDefault     Whether this is the default active view.
     * @param string                    $scope         'public' or 'private'.
     * @param array<string, mixed>|null $conditions   JSON filter criteria.
     */
    public function __construct(
        public string $name,
        public string $label,
        public array $visibleFields = [],
        public ?int $id = null,
        public string $iconClass = 'bi bi-filter',
        public string $defaultSort = 'id',
        public string $defaultOrder = 'DESC',
        public int $perPage = 25,
        public bool $isDefault = true,
        public string $scope = 'public',
        public ?array $conditions = null
    ) {
    }

    /**
     * Creates instance from array.
     *
     * @param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $label = trim((string) ($data['label'] ?? 'All Records'));
        $name = trim((string) ($data['name'] ?? 'default'));
        $fields = (array) ($data['visible_fields'] ?? []);
        $cleanFields = array_values(array_filter(array_map('strval', $fields)));

        return new self(
            name: $name !== '' ? $name : 'default',
            label: $label !== '' ? $label : 'All Records',
            visibleFields: $cleanFields,
            id: isset($data['id']) && is_numeric($data['id']) ? (int) $data['id'] : null,
            iconClass: (string) ($data['icon_class'] ?? 'bi bi-filter'),
            defaultSort: (string) ($data['default_sort'] ?? 'id'),
            defaultOrder: strtoupper((string) ($data['default_order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC',
            perPage: isset($data['per_page']) && is_numeric($data['per_page']) ? (int) $data['per_page'] : 25,
            isDefault: !isset($data['is_default']) || !empty($data['is_default']),
            scope: (string) ($data['scope'] ?? 'public'),
            conditions: isset($data['conditions']) && is_array($data['conditions']) ? $data['conditions'] : null
        );
    }

    /**
     * Serializes to array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'label' => $this->label,
            'icon_class' => $this->iconClass,
            'visible_fields' => $this->visibleFields,
            'default_sort' => $this->defaultSort,
            'default_order' => $this->defaultOrder,
            'per_page' => $this->perPage,
            'is_default' => $this->isDefault,
            'scope' => $this->scope,
            'conditions' => $this->conditions,
        ];
    }
}
