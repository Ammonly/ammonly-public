<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Wishlist\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Result;
use Yiisoft\Validator\Rule\Callback;
use Yiisoft\Validator\Rule\Count;

/**
 * Validated request DTO for `POST /api/v1/cms/account/wishlist/merge`.
 *
 * Enforces an explicit upper bound of 50 guest items per merge request and verifies
 * every element is a valid positive product identifier (with optional non-negative variant).
 *
 * @package App\Modules\Cms\Ecommerce\Wishlist\Application\DTO
 */
final readonly class CmsWishlistMergeRequestDto
{
    public const int MAX_ITEMS = 50;

    /**
     * @param list<mixed> $items
     */
    public function __construct(
        #[Count(
            min: 1,
            max: self::MAX_ITEMS,
            lessThanMinMessage: 'At least one wishlist item is required.',
            greaterThanMaxMessage: 'Cannot merge more than 50 wishlist items at once.'
        )]
        #[Callback(method: 'validateItems')]
        public array $items = [],
    ) {
    }

    /**
     * Validates that each element represents a positive product_id (scalar or structured object).
     */
    public function validateItems(): Result
    {
        $result = new Result();
        foreach ($this->items as $index => $entry) {
            if ($this->parseEntry($entry) === null) {
                $result->addError('Invalid wishlist item entry.', valuePath: [(string) $index]);
                break;
            }
        }

        return $result;
    }

    /**
     * Normalizes validated entries into unique `{product_id, variant_id}` pairs.
     *
     * @return list<array{product_id: int, variant_id: int}>
     */
    public function normalizedItems(): array
    {
        $unique = [];
        foreach ($this->items as $entry) {
            $parsed = $this->parseEntry($entry);
            if ($parsed === null) {
                continue;
            }
            $key = $parsed['product_id'] . ':' . $parsed['variant_id'];
            $unique[$key] = $parsed;
            if (count($unique) >= self::MAX_ITEMS) {
                break;
            }
        }

        return array_values($unique);
    }

    /**
     * @return array{product_id: int, variant_id: int}|null
     */
    private function parseEntry(mixed $entry): ?array
    {
        $pid = null;
        $vid = 0;

        if (is_int($entry) || (is_string($entry) && ctype_digit(trim($entry)))) {
            $pid = (int) trim((string) $entry);
        } elseif (is_array($entry)) {
            $pid = $this->parseNonNegativeInt($entry['product_id'] ?? $entry['productId'] ?? null);
            $vid = $this->parseNonNegativeInt($entry['variant_id'] ?? $entry['variantId'] ?? 0);
        }

        return ($pid !== null && $pid > 0 && $vid !== null && $vid >= 0)
            ? ['product_id' => $pid, 'variant_id' => $vid]
            : null;
    }

    private function parseNonNegativeInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit(trim($value))) {
            return (int) trim($value);
        }

        return null;
    }
}
