<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Panel\System\Menu\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Number;

/**
 * Validated request DTO for batch reordering navigation menu items (`POST /api/v1/menu/reorder`).
 */
final readonly class MenuReorderRequestDto
{
    /**
     * @param array<int, mixed> $items
     */
    public function __construct(
        public array $items = [],
        #[Number(min: 1, max: 4, skipOnEmpty: true)]
        public ?int $targetTierId = null,
    ) {
    }

    /**
     * Normalizes validated reorder item entries from `{items: [...]}` or top-level list payloads.
     *
     * @param array<int|string, mixed> $sanitizedBody
     * @return list<array{id: int, parent_id: int|null, sort_order: int, target_tier_id?: int}>
     */
    public function resolveItems(array $sanitizedBody): array
    {
        $normalized = [];
        foreach ($this->extractRawItemsList($sanitizedBody) as $entry) {
            $item = is_array($entry) ? $this->normalizeSingleEntry($entry) : null;
            if ($item !== null) {
                $normalized[] = $item;
            }
        }

        return $normalized;
    }

    /**
     * @param array<int|string, mixed> $sanitizedBody
     * @return array<int|string, mixed>
     */
    private function extractRawItemsList(array $sanitizedBody): array
    {
        if ($this->items !== []) {
            return $this->items;
        }
        if (isset($sanitizedBody['items']) && is_array($sanitizedBody['items'])) {
            return $sanitizedBody['items'];
        }

        return array_is_list($sanitizedBody) ? $sanitizedBody : [];
    }

    /**
     * @param array<int|string, mixed> $entry
     * @return array{id: int, parent_id: int|null, sort_order: int, target_tier_id?: int}|null
     */
    private function normalizeSingleEntry(array $entry): ?array
    {
        if (!isset($entry['id']) || !is_numeric($entry['id'])) {
            return null;
        }
        $rawParent = $entry['parent_id'] ?? null;
        $parentId = (is_numeric($rawParent) && (int) $rawParent > 0) ? (int) $rawParent : null;
        $rawSort = $entry['sort_order'] ?? 0;
        $row = [
            'id'         => (int) $entry['id'],
            'parent_id'  => $parentId,
            'sort_order' => is_numeric($rawSort) ? (int) $rawSort : 0,
        ];
        if (isset($entry['target_tier_id']) && is_numeric($entry['target_tier_id'])) {
            $row['target_tier_id'] = (int) $entry['target_tier_id'];
        }

        return $row;
    }
}
