<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\ModuleBuilder\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Module Section / Block DTO.
 *
 * @package App\Core\ModuleBuilder\Domain\Model
 */
final readonly class ModuleSectionDto
{
    /**
     * @param string      $name       Section machine name slug.
     * @param string      $label      Section display title.
     * @param int|null    $id         Existing primary key if editing.
     * @param string|null $iconClass  Optional section icon.
     * @param int         $sortOrder  Section visual order.
     * @param bool        $isDefault  Whether this is the primary default section.
     * @param bool        $isActive   Whether section is enabled.
     */
    public function __construct(
        public string $name,
        public string $label,
        public ?int $id = null,
        public ?string $iconClass = null,
        public int $sortOrder = 10,
        public bool $isDefault = false,
        public bool $isActive = true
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
        $label = trim((string) ($data['label'] ?? ''));
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' && $label !== '') {
            $name = strtolower((string) preg_replace('/\W/', '_', $label));
            $name = trim((string) preg_replace('/_+/', '_', $name), '_');
        }

        return new self(
            name: $name,
            label: $label,
            id: isset($data['id']) && is_numeric($data['id']) ? (int) $data['id'] : null,
            iconClass: isset($data['icon_class']) && (string) $data['icon_class'] !== ''
                ? (string) $data['icon_class']
                : null,
            sortOrder: isset($data['sort_order']) ? (int) $data['sort_order'] : 10,
            isDefault: !empty($data['is_default']),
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
            'label' => $this->label,
            'icon_class' => $this->iconClass,
            'sort_order' => $this->sortOrder,
            'is_default' => $this->isDefault,
            'is_active' => $this->isActive,
        ];
    }
}
