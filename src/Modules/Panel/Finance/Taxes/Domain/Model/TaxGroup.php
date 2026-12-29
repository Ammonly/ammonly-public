<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Domain\Model;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Domain aggregate representing a Tax Group composed of multiple tax rates.
 */
final class TaxGroup
{
    /**
     * TaxGroup constructor.
     *
     * @param int|null $id Database primary key
     * @param string $groupCode Unique identifier code (e.g. USA_NY_TAX)
     * @param string $groupName Display name of tax group
     * @param string|null $description Optional description
     * @param bool $isActive Availability flag
     * @param TaxGroupItem[] $items Tax rates included in this group
     * @param int $owner User ID of the owner
     * @param string|null $createdAt Creation timestamp
     * @param string|null $updatedAt Last update timestamp
     */
    public function __construct(
        public ?int $id,
        public string $groupCode,
        public string $groupName,
        public ?string $description = null,
        public bool $isActive = true,
        public array $items = [],
        public int $owner = 1,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
    ) {
    }

    /**
     * Convert TaxGroup to associative array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'group_code' => $this->groupCode,
            'group_name' => $this->groupName,
            'description' => $this->description,
            'is_active' => $this->isActive,
            'items' => array_map(
                static fn(TaxGroupItem $item): array => $item->toArray(),
                $this->items
            ),
            'owner' => $this->owner,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
