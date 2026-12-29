<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\Finance\Taxes\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Data Transfer Object for creating or updating a TaxGroup.
 */
final readonly class TaxGroupDto
{
    /**
     * TaxGroupDto constructor.
     *
     * @param int|null $id
     * @param string $groupCode
     * @param string $groupName
     * @param string|null $description
     * @param bool $isActive
     * @param array<int, array{tax_rate_id: int, sequence_order?: int, is_compound?: bool}> $items
     */
    public function __construct(
        public ?int $id,
        public string $groupCode,
        public string $groupName,
        public ?string $description = null,
        public bool $isActive = true,
        public array $items = [],
    ) {
    }

    /**
     * Create DTO from raw array.
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?int $id = null): self
    {
        $rawItems = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
        $items = [];

        foreach ($rawItems as $idx => $item) {
            if (isset($item['tax_rate_id'])) {
                $items[] = [
                    'tax_rate_id' => (int) $item['tax_rate_id'],
                    'sequence_order' => (int) ($item['sequence_order'] ?? ($idx + 1)),
                    'is_compound' => !empty($item['is_compound']),
                ];
            }
        }

        return new self(
            id: $id ?? (isset($data['id']) ? (int) $data['id'] : null),
            groupCode: trim((string) ($data['group_code'] ?? '')),
            groupName: trim((string) ($data['group_name'] ?? '')),
            description: !empty($data['description']) ? trim((string) $data['description']) : null,
            isActive: isset($data['is_active']) ? (bool) $data['is_active'] : true,
            items: $items,
        );
    }
}
