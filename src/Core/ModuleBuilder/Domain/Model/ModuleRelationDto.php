<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Module Relation Definition DTO.
 *
 * @package App\Core\ModuleBuilder\Domain\Model
 */
final readonly class ModuleRelationDto
{
    /**
     * @param string       $name              Machine slug (for example `rel_contracts_comments`).
     * @param string       $label             Tab display label (e.g. 'Komentarze').
     * @param string       $targetModule      Target module slug (e.g. 'comments').
     * @param int|null     $id                Primary key if editing.
     * @param string       $relationType      '1:M' or 'M:M'.
     * @param string       $targetFieldKey    Foreign key on target table (e.g. 'parent_id').
     * @param string|null  $intermediateTable Pivot table if M:M.
     * @param list<string> $visibleFields     Field keys shown in related tab.
     * @param int          $sortOrder         Display order in related tabs.
     * @param bool         $isActive          Whether relation is active.
     */
    public string $relationName;
    public string $targetModuleName;

    public function __construct(
        public string $name,
        public string $label,
        public string $targetModule,
        public ?int $id = null,
        public string $relationType = '1:M',
        public string $targetFieldKey = 'parent_id',
        public ?string $intermediateTable = null,
        public array $visibleFields = [],
        public int $sortOrder = 10,
        public bool $isActive = true
    ) {
        $this->relationName = $this->name;
        $this->targetModuleName = $this->targetModule;
    }

    /**
     * Creates instance from array.
     *
     * @param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        $label = trim((string) ($data['label'] ?? ''));
        $targetMod = trim((string) ($data['target_module'] ?? $data['targetModuleName'] ?? ''));
        $name = trim((string) ($data['name'] ?? $data['relationName'] ?? $data['relation_name'] ?? ''));
        if ($name === '' && $targetMod !== '') {
            $name = 'rel_' . $targetMod;
        }

        $fields = (array) ($data['visible_fields'] ?? []);
        $cleanFields = array_values(array_filter(array_map('strval', $fields)));

        return new self(
            name: $name,
            label: $label !== '' ? $label : ucfirst($targetMod),
            targetModule: $targetMod,
            id: isset($data['id']) && is_numeric($data['id']) ? (int) $data['id'] : null,
            relationType: (string) ($data['relation_type'] ?? '1:M'),
            targetFieldKey: (string) ($data['target_field_key'] ?? 'parent_id'),
            intermediateTable: isset($data['intermediate_table']) ? (string) $data['intermediate_table'] : null,
            visibleFields: $cleanFields,
            sortOrder: isset($data['sort_order']) ? (int) $data['sort_order'] : 10,
            isActive: !isset($data['is_active']) || !empty($data['is_active'])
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
            'relation_name' => $this->name,
            'relationName' => $this->name,
            'label' => $this->label,
            'target_module' => $this->targetModule,
            'targetModuleName' => $this->targetModule,
            'relation_type' => $this->relationType,
            'relationType' => $this->relationType,
            'target_field_key' => $this->targetFieldKey,
            'targetFieldKey' => $this->targetFieldKey,
            'intermediate_table' => $this->intermediateTable,
            'visible_fields' => $this->visibleFields,
            'sort_order' => $this->sortOrder,
            'is_active' => $this->isActive,
        ];
    }
}
