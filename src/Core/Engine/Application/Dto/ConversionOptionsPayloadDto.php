<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Core\Engine\Application\Dto;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Hydrator\Attribute\Parameter\Data;

/**
 * Validated request options DTO for CRM conversion HTTP endpoints.
 */
final class ConversionOptionsPayloadDto
{
    public bool $recalculateCatalogPrices;
    public bool $markSourceConverted;

    public function __construct(
        #[Data('recalculate_catalog_prices')] mixed $recalculateCatalogPrices = true,
        #[Data('mark_source_converted')] mixed $markSourceConverted = true,
    ) {
        $this->recalculateCatalogPrices = self::parseBool($recalculateCatalogPrices, true);
        $this->markSourceConverted = self::parseBool($markSourceConverted, true);
    }

    public function toConversionRequest(
        string $sourceModule,
        int $sourceRecordId,
        string $targetModule
    ): ConversionRequestDto {
        return new ConversionRequestDto(
            sourceModule: strtolower(trim($sourceModule)),
            sourceRecordId: $sourceRecordId,
            targetModule: strtolower(trim($targetModule)),
            recalculateCatalogPrices: $this->recalculateCatalogPrices,
            markSourceConverted: $this->markSourceConverted,
        );
    }

    private static function parseBool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return $default;
        }

        return !in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }
}
