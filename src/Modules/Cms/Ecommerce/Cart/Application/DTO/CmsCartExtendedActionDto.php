<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Cart\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

/**
 * Validated request DTO for Cart 2.0 gift-card, quick-order SKU/CSV, and Save-for-Later actions.
 */
final class CmsCartExtendedActionDto
{
    public string $giftCardCode = '';
    public string $skuLines = '';
    public int $itemId = 0;
    public int $savedId = 0;

    public function __construct(
        string $skuLines = '',
        int|string $itemId = 0,
        int|string $savedId = 0,
        string $giftCardCode = ''
    ) {
        $this->skuLines = trim($skuLines);
        $this->itemId = is_numeric($itemId) ? (int) $itemId : 0;
        $this->savedId = is_numeric($savedId) ? (int) $savedId : 0;
        $this->giftCardCode = trim($giftCardCode);
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'gift_card_code' => $this->giftCardCode = is_scalar($value) ? trim((string) $value) : '',
            'sku_lines'      => $this->skuLines = is_scalar($value) ? trim((string) $value) : '',
            'item_id'        => $this->itemId = is_numeric($value) ? (int) $value : 0,
            'saved_id'       => $this->savedId = is_numeric($value) ? (int) $value : 0,
            default          => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['gift_card_code', 'sku_lines', 'item_id', 'saved_id'], true);
    }
}
